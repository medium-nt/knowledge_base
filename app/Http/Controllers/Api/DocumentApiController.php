<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DocumentUploadRequest;
use App\Http\Resources\DocumentResource;
use App\Models\Collection;
use App\Services\Ingestion\IngestionService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Документы базы знаний: список со статусами индексации и загрузка файлов.
 */
final class DocumentApiController extends Controller
{
    public function __construct(
        private readonly IngestionService $ingestion,
    ) {}

    /**
     * Документы базы со счётчиком фрагментов, новые сверху.
     */
    public function index(string $collection): AnonymousResourceCollection
    {
        $model = Collection::findByIdentifier($collection)
            ?? abort(404, 'База знаний не найдена.');

        return DocumentResource::collection(
            $model->documents()->withCount('chunks')->orderByDesc('id')->get()
        );
    }

    /**
     * Загрузить файл в базу: документ в статусе queued, пайплайн — в очередь.
     */
    public function store(DocumentUploadRequest $request, string $collection): DocumentResource
    {
        $model = Collection::findByIdentifier($collection)
            ?? abort(404, 'База знаний не найдена.');

        $file = $request->file('file');
        $document = $this->ingestion->addFile(
            $model,
            $file->getRealPath(),
            $file->getClientOriginalName(),
            $file->getMimeType(),
        );

        return new DocumentResource($document);
    }
}
