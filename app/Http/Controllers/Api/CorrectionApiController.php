<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CorrectionStoreRequest;
use App\Http\Requests\CorrectionUpdateRequest;
use App\Http\Resources\CorrectionResource;
use App\Models\Collection;
use App\Models\Correction;
use App\Models\Feedback;
use App\Models\User;
use App\Services\Rag\CorrectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * API управления проверенными ответами: куратор создаёт, правит, включает и
 * удаляет их; созданный из триажа ответ закрывает исходный фидбек (resolved).
 */
final class CorrectionApiController extends Controller
{
    public function __construct(private readonly CorrectionService $corrections) {}

    /**
     * Список проверенных ответов базы.
     */
    public function index(string $collection): AnonymousResourceCollection
    {
        $collectionModel = $this->resolveCollection($collection);

        return CorrectionResource::collection(
            Correction::query()
                ->where('collection_id', $collectionModel->id)
                ->orderByDesc('id')
                ->limit(200)
                ->get(),
        );
    }

    /**
     * Создать проверенный ответ с эмбеддингом вопроса; опционально закрыть
     * item триажа (feedback_id) как resolved.
     */
    public function store(CorrectionStoreRequest $request, string $collection): JsonResponse
    {
        $collectionModel = $this->resolveCollection($collection);

        $correction = $this->corrections->create(
            $collectionModel,
            $request->user() ?? User::guest(),
            (string) $request->validated('question'),
            (string) $request->validated('answer_html'),
            [],
            $request->validated('aliases') ?? [],
        );

        if ($feedbackId = $request->validated('feedback_id')) {
            $this->resolveFeedback((int) $feedbackId, $collectionModel, $request->user());
        }

        return (new CorrectionResource($correction))
            ->toResponse($request)
            ->setStatusCode(JsonResponse::HTTP_CREATED);
    }

    /**
     * Правка ответа: смена вопроса пересчитывает эмбеддинг.
     */
    public function update(CorrectionUpdateRequest $request, string $collection, string $correction): CorrectionResource
    {
        $collectionModel = $this->resolveCollection($collection);
        $model = $this->findCorrection($collectionModel, $correction);

        $updated = $this->corrections->update($model, $request->validated());

        return new CorrectionResource($updated);
    }

    /**
     * Удалить проверенный ответ: старые реплики теряют ссылку (nullOnDelete),
     * ответ у них остаётся в истории как текст.
     */
    public function destroy(string $collection, string $correction): Response
    {
        $collectionModel = $this->resolveCollection($collection);
        $model = $this->findCorrection($collectionModel, $correction);

        $model->delete();

        return response()->noContent();
    }

    /**
     * Закрыть фидбек триажа: ответ создан, проблема решена.
     */
    private function resolveFeedback(int $feedbackId, Collection $collection, ?User $curator): void
    {
        Feedback::query()
            ->where('id', $feedbackId)
            ->whereHas('chatMessage', fn ($query) => $query->where('collection_id', $collection->id))
            ->first()
            ?->forceFill([
                'triage_status' => Feedback::STATUS_RESOLVED,
                'triaged_by' => $curator?->id,
                'triaged_at' => now(),
            ])->save();
    }

    /**
     * Ответ в рамках базы, иначе 404.
     */
    private function findCorrection(Collection $collection, string $id): Correction
    {
        return Correction::query()
            ->where('collection_id', $collection->id)
            ->where('id', $id)
            ->first()
            ?? abort(404, 'Проверенный ответ не найден.');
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
