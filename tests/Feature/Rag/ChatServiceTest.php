<?php

namespace Tests\Feature\Rag;

use App\AI\AiManager;
use App\AI\Drivers\Fakes\FakeLlmDriver;
use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use App\AI\LlmResponse;
use App\Contracts\EmbeddingDriver;
use App\Contracts\LlmDriver;
use App\Models\ChatMessage;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Correction;
use App\Models\Document;
use App\Services\Rag\ChatService;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pgvector\Vector;
use Tests\TestCase;

/**
 * Чат-рантайм: проверенные ответы до векторного поиска → retrieval → промпт
 * → LLM → лог в chat_messages; низкая релевантность и сбои LLM.
 */
final class ChatServiceTest extends TestCase
{
    use RefreshDatabase;

    private FakeLlmDriver $llm;

    /**
     * Смэтченный проверенный ответ отдаётся без обращения к LLM.
     */
    public function test_verified_answer_served_without_llm(): void
    {
        $collection = Collection::factory()->create();
        Correction::factory()->create([
            'collection_id' => $collection->id,
            'question' => 'Как оформить отпуск?',
            'answer_html' => '<p>Заявление через СЭД за 3 дня.</p>',
            'is_active' => true,
            'question_embedding' => new Vector([1.0, 0.0, 0.0, 0.0]),
        ]);
        $this->stubAi(['как оформить отпуск' => [1.0, 0.0, 0.0, 0.0]]);

        $message = $this->service()->ask($collection, 'как оформить отпуск', sessionId: '11111111-1111-4111-8111-111111111111');

        $this->assertSame('<p>Заявление через СЭД за 3 дня.</p>', $message->answer);
        $this->assertTrue($message->is_verified);
        $this->assertNotNull($message->correction_id);
        $this->assertFalse($message->low_confidence);
        $this->assertSame([], $message->sources);
        $this->assertSame([], $this->llm->requests);
    }

    /**
     * Нет релевантных фрагментов — честная заглушка и авто-флаг низкой
     * релевантности, LLM не тратится.
     */
    public function test_no_chunks_gives_placeholder(): void
    {
        $collection = Collection::factory()->create();
        $this->stubAi(['вопрос' => [1.0, 0.0, 0.0, 0.0]]);

        $message = $this->service()->ask($collection, 'вопрос');

        $this->assertSame(ChatService::NO_ANSWER_TEXT, $message->answer);
        $this->assertTrue($message->low_confidence);
        $this->assertFalse($message->is_verified);
        $this->assertSame([], $this->llm->requests);
    }

    /**
     * Лучшая релевантность ниже порога 0.80 — та же заглушка с флагом.
     */
    public function test_below_relevance_threshold_gives_placeholder(): void
    {
        $collection = Collection::factory()->create();
        $this->chunkOf($this->readyDocument($collection), [0.0, 1.0, 0.0, 0.0]);
        $this->stubAi(['вопрос' => [0.7, 0.7, 0.0, 0.0]]); // sim ≈ 0.70

        $message = $this->service()->ask($collection, 'вопрос');

        $this->assertSame(ChatService::NO_ANSWER_TEXT, $message->answer);
        $this->assertTrue($message->low_confidence);
        $this->assertSame([], $this->llm->requests);
    }

    /**
     * Обычный путь: ответ LLM со снапшотом источников, токенами,
     * провайдером/моделью и задержкой; промпт содержит контекст.
     */
    public function test_llm_answer_with_sources_and_logging(): void
    {
        $collection = Collection::factory()->create(['system_prompt' => null]);
        $chunk = $this->chunkOf($this->readyDocument($collection, 'Регламент.docx'), [1.0, 0.0, 0.0, 0.0]);
        $this->stubAi(['как оформить отпуск' => [0.9, 0.1, 0.0, 0.0]]);

        $message = $this->service()->ask($collection, 'как оформить отпуск', sessionId: '22222222-2222-4222-8222-222222222222');

        $this->assertSame('Тестовый ответ ассистента.', $message->answer);
        $this->assertFalse($message->is_verified);
        $this->assertFalse($message->low_confidence);

        $sources = $message->sources;
        $this->assertCount(1, $sources);
        $this->assertSame($chunk->id, $sources[0]['chunk_id']);
        $this->assertSame('Регламент.docx, стр. 3', $sources[0]['label']);
        $this->assertGreaterThan(0.98, $sources[0]['score']);

        $this->assertSame(15, $message->tokens_total);
        $this->assertSame('gigachat', $message->provider);
        $this->assertSame('GigaChat', $message->model);
        $this->assertIsInt($message->latency_ms);
        $this->assertGreaterThanOrEqual(0, (float) $message->cost);

        $request = $this->llm->requests[0];
        $this->assertStringContainsString('базе знаний', $request->system);
        $messages = $request->messages;
        $last = $messages[array_key_last($messages)];
        $this->assertSame('user', $last['role']);
        $this->assertStringContainsString('Контекст из базы знаний', $last['content']);
        $this->assertStringContainsString('Регламент.docx, стр. 3', $last['content']);
        $this->assertStringContainsString('Вопрос: как оформить отпуск', $last['content']);
    }

    /**
     * История сессии (пары вопрос-ответ из chat_messages) попадает в запрос
     * LLM ролями user/assistant.
     */
    public function test_session_history_passed_to_llm(): void
    {
        $collection = Collection::factory()->create();
        $this->chunkOf($this->readyDocument($collection), [1.0, 0.0, 0.0, 0.0]);
        $sessionId = '33333333-3333-4333-8333-333333333333';
        ChatMessage::create(['session_id' => $sessionId, 'collection_id' => $collection->id, 'question' => 'первый вопрос', 'answer' => 'первый ответ']);
        ChatMessage::create(['session_id' => $sessionId, 'collection_id' => $collection->id, 'question' => 'второй вопрос', 'answer' => 'второй ответ']);
        $this->stubAi(['третий вопрос' => [1.0, 0.0, 0.0, 0.0]]);

        $this->service()->ask($collection, 'третий вопрос', sessionId: $sessionId);

        $messages = $this->llm->requests[0]->messages;
        $this->assertSame('первый вопрос', $messages[0]['content']);
        $this->assertSame('assistant', $messages[1]['role']);
        $this->assertSame('первый ответ', $messages[1]['content']);
        $this->assertSame('второй вопрос', $messages[2]['content']);
        $this->assertStringContainsString('Вопрос: третий вопрос', end($messages)['content']);
    }

    /**
     * Сбой LLM логируется в chat_messages с ошибкой и пробрасывается дальше.
     */
    public function test_llm_failure_logged_and_thrown(): void
    {
        $collection = Collection::factory()->create();
        $this->chunkOf($this->readyDocument($collection), [1.0, 0.0, 0.0, 0.0]);
        $this->stubAi(['вопрос' => [1.0, 0.0, 0.0, 0.0]], failing: true);

        $this->expectException(LlmException::class);

        try {
            $this->service()->ask($collection, 'вопрос');
        } finally {
            $logged = ChatMessage::query()->whereNotNull('error')->first();
            $this->assertNotNull($logged, 'Сбой LLM должен логироваться в chat_messages');
            $this->assertNull($logged->answer);
            $this->assertStringContainsString('LLM недоступен', (string) $logged->error);
        }
    }

    /**
     * Вопрос обрезается до лимита из конфига.
     */
    public function test_question_trimmed_to_limit(): void
    {
        $collection = Collection::factory()->create();
        $this->stubAi(['вопрос' => [1.0, 0.0, 0.0, 0.0]]);

        $message = $this->service()->ask($collection, str_repeat('а', 2500).' вопрос');

        $this->assertSame(2000, mb_strlen($message->question));
    }

    /**
     * Приветствие перехватывается без обращения к RAG и LLM: LLM-стаб
     * бросает исключение при вызове — тест зелёный, только если его не звали.
     */
    public function test_greeting_intercepted_without_llm(): void
    {
        $collection = Collection::factory()->create(['name' => 'Регламенты']);
        $this->stubAi(['привет' => [1.0, 0.0, 0.0, 0.0]], failing: true);

        $message = $this->service()->ask($collection, 'Привет!');

        $this->assertStringContainsString('Здравствуйте', $message->answer);
        $this->assertStringContainsString('Регламенты', $message->answer);
        $this->assertSame([], $message->sources);
        $this->assertFalse((bool) $message->low_confidence);
        $this->assertNull($message->error);
    }

    /**
     * Приветствие с содержательным вопросом идёт обычным RAG-путём.
     */
    public function test_greeting_with_question_goes_to_rag(): void
    {
        $collection = Collection::factory()->create();
        $this->stubAi(['Привет! Как оформить отпуск?' => [1.0, 0.0, 0.0, 0.0]]);
        $document = $this->readyDocument($collection);
        $this->chunkOf($document, [1.0, 0.0, 0.0, 0.0]);

        $message = $this->service()->ask($collection, 'Привет! Как оформить отпуск?');

        $this->assertSame('Тестовый ответ ассистента.', $message->answer);
    }

    /**
     * Готовый документ базы.
     */
    private function readyDocument(Collection $collection, string $name = 'Документ.docx'): Document
    {
        return Document::factory()->create([
            'collection_id' => $collection->id,
            'original_name' => $name,
            'status' => Document::STATUS_READY,
        ]);
    }

    /**
     * Фрагмент про отпуск с вектором.
     */
    private function chunkOf(Document $document, array $vector): Chunk
    {
        return Chunk::create([
            'document_id' => $document->id,
            'position' => 1,
            'text' => 'Порядок оформления отпусков и сроки согласования.',
            'meta' => ['pages' => [3]],
            'embedding' => new Vector($vector),
        ]);
    }

    /**
     * Сервис из контейнера.
     */
    private function service(): ChatService
    {
        return $this->app->make(ChatService::class);
    }

    /**
     * Подменить ИИ-менеджер: фейковый LLM (или падающий) и эмбеддер с
     * предзаданными векторами вопросов.
     *
     * @param  array<string, list<float>>  $vectors
     */
    private function stubAi(array $vectors, bool $failing = false): void
    {
        $this->llm = new FakeLlmDriver([], 'Тестовый ответ ассистента.');
        $failingLlm = new class implements LlmDriver
        {
            public function chat(LlmRequest $request): LlmResponse
            {
                throw new LlmException('LLM недоступен (тест).');
            }
        };
        $llm = $failing ? $failingLlm : $this->llm;

        $this->app->instance(AiManager::class, new class($this->app->make(SettingsRepository::class), $llm, $vectors) extends AiManager
        {
            /** @param  array<string, list<float>>  $vectors */
            public function __construct(private readonly SettingsRepository $settings, private readonly LlmDriver $llm, private readonly array $vectors)
            {
                parent::__construct($this->settings);
            }

            public function llm(?string $driver = null): LlmDriver
            {
                return $this->llm;
            }

            public function embedder(?string $driver = null): EmbeddingDriver
            {
                return new class($this->vectors) implements EmbeddingDriver
                {
                    /** @param  array<string, list<float>>  $vectors */
                    public function __construct(private readonly array $vectors) {}

                    public function embed(array $texts): array
                    {
                        return array_map(fn (string $text): array => $this->vectors[$text] ?? array_fill(0, 4, 0.1), $texts);
                    }

                    public function dimension(): int
                    {
                        return 4;
                    }
                };
            }
        });
    }
}
