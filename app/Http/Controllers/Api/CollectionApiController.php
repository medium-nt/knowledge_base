<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CollectionResource;
use App\Models\Collection;
use App\Models\Document;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Список и карточка баз знаний для сайдбара UI.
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
        $model = Collection::findByIdentifier($collection)
            ?? abort(404, 'База знаний не найдена.');

        $model->loadCount($this->documentCounts());

        return new CollectionResource($model);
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
