<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\FeedbackRequest;
use App\Http\Resources\FeedbackResource;
use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * API фидбека: голос 👍/👎 с комментарием на ответ ассистента.
 * Один отзыв на ответ (unique): повторный голос обновляет существующий
 * и возвращает его в триаж.
 */
final class FeedbackApiController extends Controller
{
    /**
     * Оставить/обновить отзыв на ответ (slug или id базы в пути).
     */
    public function store(FeedbackRequest $request, string $collection, string $message): JsonResponse
    {
        $collectionModel = Collection::findByIdentifier($collection)
            ?? abort(404, 'База знаний не найдена.');

        $chatMessage = ChatMessage::query()
            ->where('collection_id', $collectionModel->id)
            ->where('id', $message)
            ->whereNotNull('answer')
            ->first()
            ?? abort(404, 'Ответ не найден.');

        $feedback = Feedback::query()->firstOrNew(['chat_message_id' => $chatMessage->id]);
        if (! $feedback->exists) {
            $feedback->user_id = ($request->user() ?? User::guest())->id;
        }
        $feedback->vote = $request->vote();
        $feedback->comment = $request->comment();
        $feedback->triage_status = Feedback::STATUS_NEW;
        $feedback->save();

        return (new FeedbackResource($feedback->refresh()))
            ->toResponse($request)
            ->setStatusCode(JsonResponse::HTTP_CREATED);
    }
}
