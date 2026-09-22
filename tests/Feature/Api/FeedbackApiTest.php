<?php

namespace Tests\Feature\Api;

use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * HTTP API фидбека: голос 👍/👎 с комментарием на полученный ответ,
 * один отзыв на ответ (upsert), атрибуция залогиненному пользователю.
 */
final class FeedbackApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    /**
     * POST feedback: 👍 сохраняется и атрибутируется залогиненному.
     */
    public function test_upvote_attributed_to_authenticated_user(): void
    {
        $message = $this->answeredMessage();

        $this->postJson("/api/collections/{$message->collection->slug}/messages/{$message->id}/feedback", ['vote' => 1])
            ->assertCreated()
            ->assertJsonPath('data.vote', 1)
            ->assertJsonPath('data.triage_status', Feedback::STATUS_NEW);

        $this->assertDatabaseHas('feedback', [
            'chat_message_id' => $message->id,
            'user_id' => auth()->id(),
            'vote' => 1,
            'triage_status' => Feedback::STATUS_NEW,
        ]);
        $this->assertDatabaseMissing('users', ['email' => User::GUEST_EMAIL]);
    }

    /**
     * Повторный голос обновляет ту же строку (unique), а не плодит отзывы.
     */
    public function test_revote_updates_same_row(): void
    {
        $message = $this->answeredMessage();
        $url = "/api/collections/{$message->collection->slug}/messages/{$message->id}/feedback";

        $this->postJson($url, ['vote' => -1, 'comment' => 'Неточно']);
        $this->postJson($url, ['vote' => -1, 'comment' => 'Неточно: не та статья']);

        $this->assertDatabaseCount('feedback', 1);
        $this->assertDatabaseHas('feedback', [
            'chat_message_id' => $message->id,
            'comment' => 'Неточно: не та статья',
        ]);
    }

    /**
     * Отклонённый куратором отзыв после нового голоса возвращается в триаж.
     */
    public function test_revote_after_dismiss_reopens_triage(): void
    {
        $message = $this->answeredMessage();
        Feedback::factory()->create([
            'chat_message_id' => $message->id,
            'vote' => -1,
            'triage_status' => Feedback::STATUS_DISMISSED,
        ]);

        $this->postJson("/api/collections/{$message->collection->slug}/messages/{$message->id}/feedback", ['vote' => -1])
            ->assertCreated();

        $this->assertDatabaseHas('feedback', ['chat_message_id' => $message->id, 'triage_status' => Feedback::STATUS_NEW]);
    }

    /**
     * Валидация: только ±1, комментарий до 2000 символов.
     */
    public function test_validation_errors(): void
    {
        $message = $this->answeredMessage();
        $url = "/api/collections/{$message->collection->slug}/messages/{$message->id}/feedback";

        $this->postJson($url, ['vote' => 0])->assertUnprocessable();
        $this->postJson($url, ['vote' => 2])->assertUnprocessable();
        $this->postJson($url)->assertUnprocessable();
        $this->postJson($url, ['vote' => -1, 'comment' => str_repeat('а', 2001)])->assertUnprocessable();

        $this->assertDatabaseCount('feedback', 0);
    }

    /**
     * 404: чужая база, несуществующий ответ, реплика без ответа (ошибка LLM).
     */
    public function test_not_found_cases(): void
    {
        $message = $this->answeredMessage();

        $this->postJson('/api/collections/nope/messages/1/feedback', ['vote' => 1])
            ->assertNotFound()->assertJsonPath('message', 'База знаний не найдена.');

        $this->postJson("/api/collections/{$message->collection->slug}/messages/999999/feedback", ['vote' => 1])
            ->assertNotFound()->assertJsonPath('message', 'Ответ не найден.');

        $errored = ChatMessage::factory()->for($message->collection)->create(['answer' => null, 'error' => 'ИИ недоступен']);
        $this->postJson("/api/collections/{$message->collection->slug}/messages/{$errored->id}/feedback", ['vote' => 1])
            ->assertNotFound();

        $foreign = ChatMessage::factory()->create(['answer' => 'другой базы']);
        $this->postJson("/api/collections/{$message->collection->slug}/messages/{$foreign->id}/feedback", ['vote' => 1])
            ->assertNotFound();
    }

    /**
     * Ответ базы с ответом (не ошибка).
     */
    private function answeredMessage(): ChatMessage
    {
        $collection = Collection::factory()->create();

        return ChatMessage::factory()->for($collection)->create(['answer' => 'Ответ ассистента.']);
    }
}
