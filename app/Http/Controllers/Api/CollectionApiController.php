<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CollectionStoreRequest;
use App\Http\Requests\CollectionUpdateRequest;
use App\Http\Resources\CollectionResource;
use App\Models\Collection;
use App\Models\Document;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Базы знаний: список и карточка для сайдбара UI, создание, переименование
 * и удаление (куратор/админ).
 */
final class CollectionApiController extends Controller
{
    /**
     * Все базы со счётчиками документов.
     */
    public function index(): AnonymousResourceCollection
    {
        return CollectionResource::collection(
            Collection::query()
                ->withCount($this->documentCounts())
                ->orderBy('name')
                ->get()
        );
    }

    /**
     * Одна база по slug или id.
     */
    public function show(string $collection): CollectionResource
    {
        $model = $this->resolveCollection($collection);

        $model->loadCount($this->documentCounts());

        return new CollectionResource($model);
    }

    /**
     * Создать базу: slug — транслит имени с суффиксом при коллизии.
     */
    public function store(CollectionStoreRequest $request): JsonResponse
    {
        $collection = Collection::query()->create([
            ...$request->validated(),
            'slug' => Collection::generateSlug((string) $request->validated('name')),
        ]);
        $collection->loadCount($this->documentCounts());

        return (new CollectionResource($collection))
            ->toResponse($request)
            ->setStatusCode(JsonResponse::HTTP_CREATED);
    }

    /**
     * Переименовать базу: имя/описание/промпт меняются, slug стабилен.
     */
    public function update(CollectionUpdateRequest $request, string $collection): CollectionResource
    {
        $model = $this->resolveCollection($collection);

        $model->fill($request->validated())->save();
        $model->refresh()->loadCount($this->documentCounts());

        return new CollectionResource($model);
    }

    /**
     * Удалить базу: документы, фрагменты и проверенные ответы уходят
     * каскадом, диалоги остаются без привязки к базе (FK nullOnDelete).
     */
    public function destroy(string $collection): Response
    {
        $model = $this->resolveCollection($collection);
        $model->delete();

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

    /**
     * Счётчики документов: всего и готовых к поиску.
     *
     * @return array<string, mixed>
     */
    private function documentCounts(): array
    {
        return [
            'documents',
            'documents as ready_documents_count' => fn ($query) => $query->where('status', Document::STATUS_READY),
        ];
    }
}
