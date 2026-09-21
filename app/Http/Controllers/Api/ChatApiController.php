<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AskRequest;
use App\Http\Requests\HistoryRequest;
use App\Http\Resources\ChatMessageResource;
use App\Models\ChatMessage;
use App\Models\Collection;
use App\Services\Rag\ChatService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Чат-эндпоинты API: вопрос базе знаний и история сессии диалога.
 */
final class ChatApiController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    /**
     * Задать вопрос базе знаний (slug или id в пути).
     */
    public function ask(AskRequest $request, string $collection): ChatMessageResource
    {
        $collectionModel = $this->resolveCollection($collection);

        $message = $this->chat->ask(
            $collectionModel,
            (string) $request->validated('question'),
            $request->validated('session_id'),
            $request->user(),
        );

        return new ChatMessageResource($message);
    }

    /**
     * История сессии диалога по базе (для рестора чата в UI).
     */
    public function history(HistoryRequest $request, string $collection): AnonymousResourceCollection
    {
        $collectionModel = $this->resolveCollection($collection);

        $messages = ChatMessage::query()
            ->where('collection_id', $collectionModel->id)
            ->where('session_id', $request->validated('session_id'))
            ->orderBy('id')
            ->limit(200)
            ->get();

        return ChatMessageResource::collection($messages);
    }

    /**
     * База по slug или id, иначе 404.
     */
    private function resolveCollection(string $identifier): Collection
    {
        return Collection::findByIdentifier($identifier)
            ?? abort(404, 'База знаний не найдена.');
    }
}
