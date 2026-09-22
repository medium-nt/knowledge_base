<?php

namespace Tests\Feature\Api;

use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\Correction;
use App\Models\Feedback;
use App\Services\Rag\CorrectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAs;
use Tests\Concerns\StubsEmbedding;
use Tests\TestCase;

/**
 * HTTP API проверенных ответов: CRUD куратором, эмбеддинг канонического
 * вопроса (re-embed при правке), связка с триажем (feedback → resolved).
 */
final class CorrectionsApiTest extends TestCase
{
    use ActsAs, RefreshDatabase, StubsEmbedding;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsCurator();
    }

    /**
     * GET: список проверенных ответов базы.
     */
    public function test_index(): void
    {
        $collection = Collection::factory()->create();
        $this->stubEmbedder();
        $this->service()->create($collection, ChatMessage::factory()->create()->user, 'Как оформить отпуск?', '<p>За 14 дней</p>');

        $this->getJson("/api/collections/{$collection->slug}/corrections")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.question', 'Как оформить отпуск?')
            ->assertJsonPath('data.0.answer_html', '<p>За 14 дней</p>')
            ->assertJsonPath('data.0.is_active', true);
    }

    /**
     * POST: создаёт ответ с эмбеддингом вопроса и закрывает связанный фидбек.
     */
    public function test_store_embeds_and_resolves_feedback(): void
    {
        $this->stubEmbedder(['Как оформить отпуск?' => [1.0, 0.0, 0.0, 0.0]]);
        $collection = Collection::factory()->create();
        $message = ChatMessage::factory()->for($collection)->create();
        $feedback = Feedback::factory()->for($message->user)->create([
            'chat_message_id' => $message->id,
            'vote' => -1,
            'comment' => 'Отвечено неверно',
        ]);

        $this->postJson("/api/collections/{$collection->slug}/corrections", [
            'question' => 'Как оформить отпуск?',
            'answer_html' => '<p>Заявка за 14 дней до начала.</p>',
            'aliases' => ['заявление на отпуск', 'отпускные документы'],
            'feedback_id' => $feedback->id,
        ])->assertCreated()->assertJsonPath('data.question', 'Как оформить отпуск?');

        $correction = Correction::query()->first();
        $this->assertNotNull($correction->question_embedding);
        $this->assertSame(['заявление на отпуск', 'отпускные документы'], $correction->aliases);
        $this->assertSame(['Как оформить отпуск?'], $this->embeddedTexts());
        $this->assertDatabaseHas('feedback', [
            'id' => $feedback->id,
            'triage_status' => Feedback::STATUS_RESOLVED,
        ]);
        $this->assertDatabaseHas('corrections', ['is_active' => true, 'created_by' => $correction->created_by]);
    }

    /**
     * POST: валидация — вопрос и ответ обязательны.
     */
    public function test_store_validation(): void
    {
        $collection = Collection::factory()->create();

        $this->postJson("/api/collections/{$collection->slug}/corrections", ['question' => '', 'answer_html' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['question', 'answer_html']);
    }

    /**
     * PATCH: смена вопроса пересчитывает эмбеддинг, смена ответа — нет.
     */
    public function test_update_reembeds_only_on_question_change(): void
    {
        $this->stubEmbedder(['старый вопрос' => [1.0, 0.0, 0.0, 0.0], 'новый вопрос' => [0.0, 1.0, 0.0, 0.0]]);
        $collection = Collection::factory()->create();
        $correction = $this->app->make(CorrectionService::class)->create(
            $collection, ChatMessage::factory()->create()->user, 'старый вопрос', 'старый ответ',
        );
        $this->embedLog->exchangeArray([]); // лог чист после создания

        $this->patchJson("/api/collections/{$collection->slug}/corrections/{$correction->id}", [
            'answer_html' => 'новый ответ',
        ])->assertOk();

        $this->assertSame([], $this->embeddedTexts(), 'Правка ответа не должна трогать эмбеддинг');
        $correction->refresh();
        $this->assertSame('новый ответ', $correction->answer_html);
        $this->assertSame('старый вопрос', $correction->question);

        $this->patchJson("/api/collections/{$collection->slug}/corrections/{$correction->id}", [
            'question' => 'новый вопрос',
        ])->assertOk();

        $this->assertSame(['новый вопрос'], $this->embeddedTexts(), 'Смена вопроса обязана re-embed');
        $this->assertSame('новый вопрос', $correction->refresh()->question);
    }

    /**
     * PATCH: переключение активности (выключенный ответ не матчится).
     */
    public function test_update_toggles_active(): void
    {
        $this->stubEmbedder();
        $collection = Collection::factory()->create();
        $correction = $this->app->make(CorrectionService::class)->create(
            $collection, ChatMessage::factory()->create()->user, 'вопрос', 'ответ',
        );

        $this->patchJson("/api/collections/{$collection->slug}/corrections/{$correction->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse($correction->refresh()->is_active);
    }

    /**
     * DELETE: ответ удаляется, старые реплики теряют ссылку (nullOnDelete).
     */
    public function test_destroy_detaches_messages(): void
    {
        $this->stubEmbedder();
        $collection = Collection::factory()->create();
        $correction = $this->app->make(CorrectionService::class)->create(
            $collection, ChatMessage::factory()->create()->user, 'вопрос', 'ответ',
        );
        $message = ChatMessage::factory()->for($collection)->create([
            'is_verified' => true,
            'correction_id' => $correction->id,
        ]);

        $this->deleteJson("/api/collections/{$collection->slug}/corrections/{$correction->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('corrections', ['id' => $correction->id]);
        $this->assertDatabaseHas('chat_messages', ['id' => $message->id, 'correction_id' => null]);
    }

    /**
     * 404: чужая база и чужой ответ.
     */
    public function test_not_found_cases(): void
    {
        $this->stubEmbedder();
        $collection = Collection::factory()->create();
        $other = Collection::factory()->create();
        $correction = $this->app->make(CorrectionService::class)->create(
            $other, ChatMessage::factory()->create()->user, 'вопрос', 'ответ',
        );

        $this->getJson('/api/collections/nope/corrections')->assertNotFound();
        $this->patchJson("/api/collections/{$collection->slug}/corrections/{$correction->id}", ['question' => 'x'])
            ->assertNotFound();
        $this->deleteJson("/api/collections/{$collection->slug}/corrections/{$correction->id}")
            ->assertNotFound();
    }

    /**
     * Сервис из контейнера.
     */
    private function service(): CorrectionService
    {
        return $this->app->make(CorrectionService::class);
    }
}
