<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AskRequest;
use App\Http\Requests\HistoryRequest;
use App\Http\Resources\ChatMessageResource;
use App\Models\ChatMessage;
use App\Models\Collection;
use App\Services\Rag\ChatService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Чат-эндпоинты API: вопрос базе знаний, история сессии и список диалогов.
 */
final class ChatApiController extends Controller
{
    /** Диалогов в сайдбаре, не больше. */
    private const SESSIONS_LIMIT = 20;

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
     * Список диалогов базы для сайдбара: свежие сверху, название — первый
     * вопрос сессии. Сессии без единого полученного ответа не показываются.
     */
    public function sessions(string $collection): JsonResponse
    {
        $collectionModel = $this->resolveCollection($collection);

        $sessions = ChatMessage::query()
            ->where('collection_id', $collectionModel->id)
            ->whereNotNull('answer')
            ->groupBy('session_id')
            ->orderByDesc('max_created')
            ->limit(self::SESSIONS_LIMIT)
            ->selectRaw('session_id, min(id) as min_id, max(created_at) as max_created, count(*) as messages_count')
            ->get();

        $titles = ChatMessage::query()
            ->whereIn('id', $sessions->pluck('min_id'))
            ->pluck('question', 'id');

        return response()->json([
            'data' => $sessions->map(fn ($s) => [
                'session_id' => $s->session_id,
                'title' => mb_substr((string) $titles[$s->min_id], 0, 80),
                'messages_count' => (int) $s->messages_count,
                'last_at' => $s->max_created ? Carbon::parse($s->max_created)->toIso8601String() : null,
            ]),
        ]);
    }

    /**
     * Удалить диалог: все реплики сессии в рамках базы уходят вместе
     * с фидбеком на них (FK cascade). Сессии в других базах не затрагиваются.
     */
    public function destroySession(string $collection, string $session): Response
    {
        $collectionModel = $this->resolveCollection($collection);

        $deleted = ChatMessage::query()
            ->where('collection_id', $collectionModel->id)
            ->where('session_id', $session)
            ->delete();

        abort_if($deleted === 0, 404, 'Диалог не найден.');

        return response()->noContent();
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
