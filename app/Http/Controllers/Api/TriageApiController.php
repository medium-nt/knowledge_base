<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * API триажа куратора: очередь проблемных ответов (👎 с комментарием и
 * авто-флаги низкой релевантности) и отклонение шумных items.
 */
final class TriageApiController extends Controller
{
    /** Позиций в очереди триажа, не больше. */
    private const TRIAGE_LIMIT = 50;

    /**
     * Очередь триажа базы: новые 👎 и авто-флаги low_confidence с вопросом,
     * ответом и снимком источников. Авто-флаги материализуются лениво —
     * при первом открытии очереди (идемпотентно, unique chat_message_id).
     */
    public function index(string $collection): JsonResponse
    {
        $collectionModel = Collection::findByIdentifier($collection)
            ?? abort(404, 'База знаний не найдена.');

        $this->materializeAutoFlags($collectionModel);

        $items = Feedback::query()
            ->with('chatMessage')
            ->where('triage_status', Feedback::STATUS_NEW)
            ->whereIn('vote', [Feedback::VOTE_DOWN, Feedback::VOTE_AUTO])
            ->whereHas('chatMessage', fn ($query) => $query->where('collection_id', $collectionModel->id))
            ->orderByDesc('id')
            ->limit(self::TRIAGE_LIMIT)
            ->get();

        return response()->json(['data' => $items->map(fn (Feedback $feedback) => [
            'id' => $feedback->id,
            'vote' => (int) $feedback->vote,
            'comment' => $feedback->comment,
            'created_at' => $feedback->created_at?->toIso8601String(),
            'message' => [
                'id' => $feedback->chatMessage->id,
                'question' => $feedback->chatMessage->question,
                'answer' => $feedback->chatMessage->answer,
                'sources' => $feedback->chatMessage->sources ?? [],
                'is_verified' => (bool) $feedback->chatMessage->is_verified,
                'low_confidence' => (bool) $feedback->chatMessage->low_confidence,
                'created_at' => $feedback->chatMessage->created_at?->toIso8601String(),
            ],
        ])]);
    }

    /**
     * Отклонить item триажа (шум): фиксирует, кто и когда триажил.
     */
    public function dismiss(Request $request, Feedback $feedback): Response
    {
        $feedback->forceFill([
            'triage_status' => Feedback::STATUS_DISMISSED,
            'triaged_by' => $request->user()?->id,
            'triaged_at' => now(),
        ])->save();

        return response()->noContent();
    }

    /**
     * Авто-флаги low_confidence без отзыва → системные строки feedback
     * (vote 0), чтобы вся очередь триажа жила в одной таблице.
     */
    private function materializeAutoFlags(Collection $collection): void
    {
        ChatMessage::query()
            ->where('collection_id', $collection->id)
            ->where('low_confidence', true)
            ->whereDoesntHave('feedback')
            ->get()
            ->each(fn (ChatMessage $message) => Feedback::query()->firstOrCreate(
                ['chat_message_id' => $message->id],
                [
                    'user_id' => User::guest()->id,
                    'vote' => Feedback::VOTE_AUTO,
                    'triage_status' => Feedback::STATUS_NEW,
                ],
            ));
    }
}
