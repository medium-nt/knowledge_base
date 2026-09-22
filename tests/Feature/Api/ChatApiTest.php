<?php

namespace Tests\Feature\Api;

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
use App\Models\Document;
use App\Models\Feedback;
use App\Services\SettingsRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pgvector\Vector;
use Tests\Concerns\ActsAs;
use Tests\TestCase;

/**
 * HTTP API чата: вопрос базе, валидация, история сессии, список диалогов,
 * списки баз, ошибки (404/422/502) — JSON-контракт для UI.
 */
final class ChatApiTest extends TestCase
{
    use ActsAs, RefreshDatabase;

    private FakeLlmDriver $llm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsUser();
    }

    /**
     * POST ask: ответ с источниками, сессия создаётся и возвращается.
     */
    public function test_ask_returns_answer_with_sources(): void
    {
        $collection = $this->collectionWithVacationChunk();
        $this->stubAi(['как оформить отпуск' => [0.9, 0.1, 0.0, 0.0]]);

        $response = $this->postJson("/api/collections/{$collection->slug}/ask", [
            'question' => 'как оформить отпуск',
        ]);

        $response   // 201: реплика диалога создаётся
            ->assertCreated()
            ->assertJsonPath('data.answer', 'Тестовый ответ ассистента.')
            ->assertJsonPath('data.is_verified', false)
            ->assertJsonPath('data.low_confidence', false)
            ->assertJsonStructure([
                'data' => ['id', 'session_id', 'question', 'answer', 'sources', 'is_verified', 'low_confidence', 'created_at'],
            ]);

        $this->assertNotEmpty($response->json('data.session_id'));
        $this->assertNotEmpty($response->json('data.sources.0.label'));
    }

    /**
     * Два вопроса в одной сессии; GET messages возвращает обе реплики по порядку.
     */
    public function test_session_history_endpoint(): void
    {
        $collection = $this->collectionWithVacationChunk();
        $this->stubAi([
            'первый вопрос' => [1.0, 0.0, 0.0, 0.0],
            'второй вопрос' => [1.0, 0.0, 0.0, 0.0],
        ]);

        $first = $this->postJson("/api/collections/{$collection->slug}/ask", [
            'question' => 'первый вопрос',
        ])->assertCreated();
        $sessionId = $first->json('data.session_id');

        $this->postJson("/api/collections/{$collection->slug}/ask", [
            'question' => 'второй вопрос',
            'session_id' => $sessionId,
        ])->assertCreated();

        $this->getJson("/api/collections/{$collection->slug}/messages?session_id={$sessionId}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.question', 'первый вопрос')
            ->assertJsonPath('data.1.question', 'второй вопрос');
    }

    /**
     * Слишком длинный вопрос — 422 с русским сообщением.
     */
    public function test_question_over_limit_rejected(): void
    {
        $collection = Collection::factory()->create();

        $this->postJson("/api/collections/{$collection->slug}/ask", [
            'question' => str_repeat('а', 2001),
        ])->assertStatus(422)->assertJsonValidationErrors('question');
    }

    /**
     * Неизвестная база — 404 JSON.
     */
    public function test_unknown_collection_404(): void
    {
        $this->postJson('/api/collections/no-such/ask', ['question' => 'вопрос'])
            ->assertStatus(404)
            ->assertJsonPath('message', 'База знаний не найдена.');
    }

    /**
     * GET /api/collections: сайдбар со счётчиками документов.
     */
    public function test_collections_index(): void
    {
        $collection = $this->collectionWithVacationChunk();

        $this->getJson('/api/collections')
            ->assertOk()
            ->assertJsonPath('data.0.slug', $collection->slug)
            ->assertJsonPath('data.0.documents_count', 1)
            ->assertJsonPath('data.0.ready_documents_count', 1);
    }

    /**
     * GET sessions: список диалогов базы — по убыванию свежести, названием
     * служит первый вопрос; сессии только с ошибками LLM не показываются.
     */
    public function test_sessions_list_for_sidebar(): void
    {
        $collection = Collection::factory()->create();
        $old = Carbon::now()->subHour();
        ChatMessage::factory()->for($collection)->create([
            'session_id' => '11111111-1111-1111-1111-111111111111',
            'question' => 'Как оформить отпуск?',
            'created_at' => $old,
        ]);
        ChatMessage::factory()->for($collection)->create([
            'session_id' => '11111111-1111-1111-1111-111111111111',
            'question' => 'А командировка?',
            'created_at' => $old->copy()->addMinute(),
        ]);
        ChatMessage::factory()->for($collection)->create([
            'session_id' => '22222222-2222-2222-2222-222222222222',
            'question' => 'Про отчёты по ТС',
        ]);
        ChatMessage::factory()->for($collection)->create([
            'session_id' => '33333333-3333-3333-3333-333333333333',
            'answer' => null,
            'error' => 'ИИ-провайдер недоступен',
        ]);
        ChatMessage::factory()->create(); // другая база — не попадает

        $response = $this->getJson("/api/collections/{$collection->slug}/sessions");

        $response->assertOk()->assertJsonCount(2, 'data');
        $first = $response->json('data.0');
        $this->assertSame('22222222-2222-2222-2222-222222222222', $first['session_id']);
        $this->assertSame('Про отчёты по ТС', $first['title']);
        $this->assertSame(1, $first['messages_count']);
        $second = $response->json('data.1');
        $this->assertSame('Как оформить отпуск?', $second['title']);
        $this->assertSame(2, $second['messages_count']);
    }

    /**
     * DELETE sessions/{id}: реплики сессии удаляются (вместе с отзывами),
     * соседние сессии и та же сессия в другой базе не трогаются.
     */
    public function test_destroy_session_deletes_only_its_messages(): void
    {
        $collection = Collection::factory()->create();
        $sessionId = '11111111-1111-1111-1111-111111111111';
        $message = ChatMessage::factory()->for($collection)->create(['session_id' => $sessionId]);
        ChatMessage::factory()->for($collection)->create([
            'session_id' => $sessionId,
            'answer' => null,
            'error' => 'ИИ-провайдер недоступен',
        ]);
        ChatMessage::factory()->for($collection)->create([
            'session_id' => '22222222-2222-2222-2222-222222222222',
        ]);
        ChatMessage::factory()->create(['session_id' => $sessionId]); // та же сессия в другой базе
        Feedback::factory()->for($message->user)->create(['chat_message_id' => $message->id]);

        $this->deleteJson("/api/collections/{$collection->slug}/sessions/{$sessionId}")
            ->assertNoContent();

        $this->assertDatabaseMissing('chat_messages', ['id' => $message->id]);
        $this->assertDatabaseCount('chat_messages', 2); // соседняя сессия + другая база
        $this->assertDatabaseMissing('feedback', ['chat_message_id' => $message->id]);
    }

    /**
     * DELETE sessions/{id}: 404 для неизвестной сессии и чужой базы.
     */
    public function test_destroy_session_returns_404_for_unknown(): void
    {
        $collection = Collection::factory()->create();

        $this->deleteJson("/api/collections/{$collection->slug}/sessions/00000000-0000-0000-0000-000000000000")
            ->assertNotFound()
            ->assertJsonPath('message', 'Диалог не найден.');

        $this->deleteJson('/api/collections/nope/sessions/00000000-0000-0000-0000-000000000000')
            ->assertNotFound()
            ->assertJsonPath('message', 'База знаний не найдена.');
    }

    /**
     * Сбой LLM — 502 с понятным сообщением, реплика залогирована.
     */
    public function test_llm_failure_returns_502(): void
    {
        $collection = $this->collectionWithVacationChunk();
        $this->stubAi(['вопрос' => [1.0, 0.0, 0.0, 0.0]], failing: true);

        $this->postJson("/api/collections/{$collection->slug}/ask", ['question' => 'вопрос'])
            ->assertStatus(502)
            ->assertJsonPath('message', 'ИИ-провайдер недоступен: LLM недоступен (тест).');
    }

    /**
     * База с готовым документом-фрагментом про отпуск.
     */
    private function collectionWithVacationChunk(): Collection
    {
        $collection = Collection::factory()->create();
        $document = Document::factory()->create([
            'collection_id' => $collection->id,
            'original_name' => 'Регламент.docx',
            'status' => Document::STATUS_READY,
        ]);
        Chunk::create([
            'document_id' => $document->id,
            'position' => 1,
            'text' => 'Порядок оформления отпусков и сроки согласования.',
            'meta' => ['pages' => [3]],
            'embedding' => new Vector([1.0, 0.0, 0.0, 0.0]),
        ]);

        return $collection;
    }

    /**
     * Подменить ИИ-менеджер: фейковый/падающий LLM и стаб-эмбеддер.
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
