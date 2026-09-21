<?php

namespace App\Services\Ingestion;

use App\AI\AiManager;
use App\AI\Exceptions\EmbeddingException;
use App\Jobs\EmbedChunksJob;
use App\Jobs\ParseDocumentJob;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Pgvector\Vector;
use Symfony\Component\HttpFoundation\File\File;

/**
 * Оркестратор ingestion-пайплайна: загрузка файла → парсинг → чанкование →
 * эмбеддинг батчами → готовность. Замена и переиндексация идут новой версией:
 * старые чанки удаляются, документ выпадает из выдачи (status != ready) до
 * готовности новой версии — смешанных источников в чате не бывает.
 */
final class IngestionService
{
    private const DISK = 'local';

    public function __construct(
        private readonly DocumentParser $parser,
        private readonly Chunker $chunker,
        private readonly AiManager $ai,
    ) {}

    /**
     * Загрузить файл в базу знаний: копия на диск, чек-сумма, строка в
     * статусе queued, запуск пайплайна через очередь.
     */
    public function addFile(Collection $collection, string $filePath, string $originalName, ?string $mime = null): Document
    {
        $this->assertSupported($originalName, $filePath);
        $checksum = hash_file('sha256', $filePath);
        $this->assertNotDuplicate($collection, $checksum);

        $path = $this->storeFile($collection, $filePath, $originalName);

        $document = new Document;
        $document->fill([
            'collection_id' => $collection->id,
            'original_name' => $originalName,
            'mime' => $mime ?? (new File($filePath))->getMimeType(),
            'path' => $path,
            'checksum' => $checksum,
            'status' => Document::STATUS_QUEUED,
            'version' => 1,
        ])->save();

        ParseDocumentJob::dispatch($document->id, $document->version);

        return $document;
    }

    /**
     * Заменить файл документа: новая версия, старые чанки удаляются,
     * пайплайн перезапускается.
     */
    public function replaceFile(Document $document, string $filePath, ?string $originalName = null, ?string $mime = null): Document
    {
        $originalName ??= $document->original_name;
        $this->assertSupported($originalName, $filePath);
        $checksum = hash_file('sha256', $filePath);
        $this->assertNotDuplicate($document->collection, $checksum, $document->id);

        $oldPath = $document->path;
        $path = $this->storeFile($document->collection, $filePath, $originalName);

        DB::transaction(function () use ($document, $path, $checksum, $originalName, $mime, $filePath): void {
            Chunk::query()->where('document_id', $document->id)->delete();
            $document->forceFill([
                'original_name' => $originalName,
                'mime' => $mime ?? (new File($filePath))->getMimeType(),
                'path' => $path,
                'checksum' => $checksum,
                'status' => Document::STATUS_QUEUED,
                'version' => $document->version + 1,
                'error' => null,
            ])->save();
        });

        if ($oldPath !== $path) {
            Storage::disk(self::DISK)->delete($oldPath);
        }

        ParseDocumentJob::dispatch($document->id, $document->version);

        return $document->refresh();
    }

    /**
     * Переиндексировать документ без смены файла (например, после смены
     * настроек эмбеддингов): новая версия, пересоздание чанков.
     */
    public function reindex(Document $document): Document
    {
        DB::transaction(function () use ($document): void {
            Chunk::query()->where('document_id', $document->id)->delete();
            $document->forceFill([
                'status' => Document::STATUS_QUEUED,
                'version' => $document->version + 1,
                'error' => null,
            ])->save();
        });

        ParseDocumentJob::dispatch($document->id, $document->version);

        return $document->refresh();
    }

    /**
     * Удалить документ: чанки убираются из поиска сразу, строка мягко
     * удаляется (файл остаётся — восстановление и валидность старых источников).
     */
    public function deleteDocument(Document $document): void
    {
        DB::transaction(function () use ($document): void {
            Chunk::query()->where('document_id', $document->id)->delete();
            $document->delete();
        });
    }

    /**
     * Шаг парсинга (вызывается ParseDocumentJob): статус parsing → чанки
     * без эмбеддингов → статус embedding → запуск эмбеддинг-джобы.
     */
    public function processParsing(int $documentId, int $version): void
    {
        $document = Document::find($documentId);
        if (! $document || $document->version !== $version) {
            return;
        }

        $document->forceFill(['status' => Document::STATUS_PARSING, 'error' => null])->save();

        $sections = $this->parser->parse(Storage::disk(self::DISK)->path($document->path));
        $chunks = $this->chunker->chunk($sections);
        if ($chunks === []) {
            throw new IngestionException(
                'Документ не содержит извлекаемого текста (возможно, это скан без текстового слоя).'
            );
        }

        DB::transaction(function () use ($document, $chunks): void {
            Chunk::query()->where('document_id', $document->id)->delete();
            foreach ($chunks as $i => $chunk) {
                Chunk::create([
                    'document_id' => $document->id,
                    'position' => $i + 1,
                    'text' => $chunk['text'],
                    'meta' => $chunk['meta'],
                ]);
            }
        });

        $document->forceFill(['status' => Document::STATUS_EMBEDDING])->save();
        EmbedChunksJob::dispatch($document->id, $version);
    }

    /**
     * Один прогон эмбеддинга: батч необработанных чанков → векторы.
     * false — остались чанки без эмбеддингов (нужен ещё прогон).
     */
    public function embedPending(int $documentId, int $version): bool
    {
        $document = Document::find($documentId);
        if (! $document || $document->version !== $version) {
            return true;
        }

        $batch = Chunk::query()
            ->where('document_id', $document->id)
            ->whereNull('embedding')
            ->orderBy('position')
            ->limit(max(1, (int) config('rag.ingestion.embed_batch_size')))
            ->get();

        if ($batch->isNotEmpty()) {
            $vectors = $this->ai->embedder()->embed($batch->pluck('text')->all());
            if (count($vectors) !== $batch->count()) {
                throw new EmbeddingException(sprintf(
                    'Драйвер эмбеддингов вернул %d векторов вместо %d.',
                    count($vectors),
                    $batch->count()
                ));
            }
            foreach ($batch as $i => $chunk) {
                $chunk->forceFill(['embedding' => new Vector($vectors[$i])])->save();
            }
        }

        $remaining = Chunk::query()
            ->where('document_id', $document->id)
            ->whereNull('embedding')
            ->count();

        if ($remaining === 0) {
            if ($document->status === Document::STATUS_EMBEDDING) {
                $document->forceFill(['status' => Document::STATUS_READY, 'error' => null])->save();
            }

            return true;
        }

        return false;
    }

    /**
     * Зафиксировать сбой пайплайна (failed()-хук джобы): статус failed
     * ставится только совпадающей версии, чтобы сбой старой джобы не гасил новую.
     */
    public function markFailed(int $documentId, int $version, string $error): void
    {
        Document::query()
            ->where('id', $documentId)
            ->where('version', $version)
            ->update([
                'status' => Document::STATUS_FAILED,
                'error' => mb_substr($error, 0, 1000),
            ]);
    }

    /**
     * Диск хранения оригиналов.
     */
    public static function disk(): string
    {
        return self::DISK;
    }

    /**
     * Расширение имени поддерживается, файл существует.
     */
    private function assertSupported(string $originalName, string $filePath): void
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (! in_array($extension, DocumentParser::SUPPORTED_EXTENSIONS, true)) {
            throw new IngestionException(
                "Формат .{$extension} не поддерживается (доступно: ".implode(', ', DocumentParser::SUPPORTED_EXTENSIONS).').'
            );
        }
        if (! is_file($filePath)) {
            throw new IngestionException("Файл не найден: {$filePath}");
        }
    }

    /**
     * Одинаковый контент в базе — дубликат; мягко удалённый дубль вычищается
     * заранее (иначе сработает уникальный индекс collection_id+checksum).
     */
    private function assertNotDuplicate(Collection $collection, string $checksum, ?int $exceptDocumentId = null): void
    {
        $existing = Document::withTrashed()
            ->where('collection_id', $collection->id)
            ->where('checksum', $checksum)
            ->when($exceptDocumentId, fn ($query) => $query->where('id', '!=', $exceptDocumentId))
            ->first();

        if (! $existing) {
            return;
        }

        if ($existing->trashed()) {
            Chunk::query()->where('document_id', $existing->id)->delete();
            Storage::disk(self::DISK)->delete($existing->path);
            $existing->forceDelete();

            return;
        }

        throw new IngestionException(
            "«{$existing->original_name}» уже загружен в эту базу знаний (дубликат по содержимому)."
        );
    }

    /**
     * Сохранить копию файла под уникальным именем в каталог базы.
     */
    private function storeFile(Collection $collection, string $filePath, string $originalName): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $name = Str::uuid()->toString().'.'.$extension;

        return Storage::disk(self::DISK)->putFileAs("documents/{$collection->id}", new File($filePath), $name);
    }
}
