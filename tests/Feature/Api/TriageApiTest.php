<?php

namespace Tests\Feature\Api;

use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\Feedback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAs;
use Tests\TestCase;

/**
 * HTTP API триажа куратора: очередь «👎 с комментарием + авто-флаги низкой
 * релевантности» с вопросом, ответом и источниками; отклонение шумных items.
 */
final class TriageApiTest extends TestCase
{
    use ActsAs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsCurator();
    }

    /**
     * GET triage: авто-флаги low_confidence материализуются в очередь по одному
     * разу — повторный вызов не плодит строки.
     */
    public function test_auto_flags_materialize_once(): void
    {
        $collection = Collection::factory()->create();
        $flagged = ChatMessage::factory()->for($collection)->count(2)->create([
            'low_confidence' => true,
            'sources' => [['label' => 'Отпуск.pdf · стр. 3', 'score' => 0.7]],
        ]);
        ChatMessage::factory()->for($collection)->create(['low_confidence' => false]);

        $first = $this->getJson("/api/collections/{$collection->slug}/triage");
        $first->assertOk()->assertJsonCount(2, 'data');

        $this->getJson("/api/collections/{$collection->slug}/triage")->assertOk();

        $this->assertDatabaseCount('feedback', 2);
        $this->assertDatabaseHas('feedback', ['chat_message_id' => $flagged[0]->id, 'vote' => 0, 'triage_status' => Feedback::STATUS_NEW]);

        $item = $first->json('data.0');
        $this->assertSame(0, $item['vote']);
        $this->assertSame($flagged[1]->question, $item['message']['question']);
        $this->assertSame($flagged[1]->answer, $item['message']['answer']);
        $this->assertSame('Отпуск.pdf · стр. 3', $item['message']['sources'][0]['label']);
        $this->assertTrue($item['message']['low_confidence']);
    }

    /**
     * Очередь: 👎 с комментарием входит, 👍 не входит, авто-флаги входят.
     */
    public function test_queue_filters_votes(): void
    {
        $collection = Collection::factory()->create();
        $down = ChatMessage::factory()->for($collection)->create();
        Feedback::factory()->for($down->user)->create([
            'chat_message_id' => $down->id,
            'vote' => -1,
            'comment' => 'Отвечено не по делу',
        ]);
        $up = ChatMessage::factory()->for($collection)->create();
        Feedback::factory()->for($up->user)->create(['chat_message_id' => $up->id, 'vote' => 1]);

        $response = $this->getJson("/api/collections/{$collection->slug}/triage");

        $response->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(-1, $response->json('data.0.vote'));
        $this->assertSame('Отвечено не по делу', $response->json('data.0.comment'));
    }

    /**
     * Скоуп по базе: авто-флаг соседней базы не попадает в очередь.
     */
    public function test_scoped_to_collection(): void
    {
        $collection = Collection::factory()->create();
        ChatMessage::factory()->create(['low_confidence' => true]); // другая база

        $this->getJson("/api/collections/{$collection->slug}/triage")
            ->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * Отклонённые куратором не показываются.
     */
    public function test_dismissed_excluded(): void
    {
        $collection = Collection::factory()->create();
        $message = ChatMessage::factory()->for($collection)->create();
        Feedback::factory()->for($message->user)->create([
            'chat_message_id' => $message->id,
            'vote' => -1,
            'triage_status' => Feedback::STATUS_DISMISSED,
        ]);

        $this->getJson("/api/collections/{$collection->slug}/triage")
            ->assertOk()->assertJsonCount(0, 'data');
    }

    /**
     * PATCH dismiss: статус + кто/когда триажил.
     */
    public function test_dismiss_endpoint(): void
    {
        $message = ChatMessage::factory()->for(Collection::factory()->create())->create();
        $feedback = Feedback::factory()->for($message->user)->create([
            'chat_message_id' => $message->id,
            'vote' => -1,
        ]);

        $this->patchJson("/api/feedback/{$feedback->id}/dismiss")
            ->assertNoContent();

        $feedback->refresh();
        $this->assertSame(Feedback::STATUS_DISMISSED, $feedback->triage_status);
        $this->assertNotNull($feedback->triaged_at);
    }
}
