<?php

namespace Tests\Feature\Ingestion;

use App\Jobs\ParseDocumentJob;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use App\Services\Ingestion\IngestionException;
use App\Services\Ingestion\IngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Сервисные операции ingestion: загрузка файла, дубликаты, замена,
 * переиндексация, удаление. Пайплайн перехватывается Queue::fake.
 */
final class IngestionServiceTest extends TestCase
{
    use RefreshDatabase;

    private Collection $collection;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->collection = Collection::factory()->create();
    }

    /**
     * Загрузка: файл сохранён, документ queued, чек-сумма верна, джоба диспатчится.
     */
    public function test_add_file_stores_document_and_dispatches(): void
    {
        Queue::fake();
        $source = self::txtFile("Правила базы знаний.\n\nПервый регламент.");

        $document = $this->service()->addFile($this->collection, $source, 'reglament.txt');

        $this->assertSame(Document::STATUS_QUEUED, $document->status);
        $this->assertSame(1, $document->version);
        $this->assertSame(hash_file('sha256', $source), $document->checksum);
        Storage::disk('local')->assertExists($document->path);
        Queue::assertPushed(ParseDocumentJob::class, fn (ParseDocumentJob $job) => $job->documentId === $document->id && $job->version === 1);
    }

    /**
     * Тот же контент в той же базе — дубликат отклоняется.
     */
    public function test_duplicate_content_rejected(): void
    {
        Queue::fake();
        $source = self::txtFile('Уникальное содержание регламента.');

        $this->service()->addFile($this->collection, $source, 'a.txt');

        $this->expectException(IngestionException::class);
        $this->expectExceptionMessage('уже загружен');

        $this->service()->addFile($this->collection, $source, 'b-копия.txt');
    }

    /**
     * Один файл допустим в разных базах знаний.
     */
    public function test_same_file_allowed_in_other_collection(): void
    {
        Queue::fake();
        $source = self::txtFile('Общий документ для двух баз.');

        $this->service()->addFile($this->collection, $source, 'doc.txt');
        $this->service()->addFile(Collection::factory()->create(), $source, 'doc.txt');

        $this->assertSame(2, Document::query()->count());
    }

    /**
     * Мягко удалённый дубликат вычищается, повторная загрузка проходит.
     */
    public function test_trashed_duplicate_purged_on_reupload(): void
    {
        Queue::fake();
        $source = self::txtFile('Документ, который удалили и загрузили снова.');
        $document = $this->service()->addFile($this->collection, $source, 'doc.txt');
        $this->service()->deleteDocument($document);

        $fresh = $this->service()->addFile($this->collection, $source, 'doc.txt');

        $this->assertSame(1, Document::query()->count());
        $this->assertSame(Document::STATUS_QUEUED, $fresh->status);
    }

    /**
     * Удаление: чанки убраны, документ мягко удалён, файл остаётся.
     */
    public function test_delete_removes_chunks_and_soft_deletes(): void
    {
        Queue::fake();
        $document = $this->service()->addFile($this->collection, self::txtFile('Содержание.'), 'doc.txt');
        Chunk::create(['document_id' => $document->id, 'position' => 1, 'text' => 'фрагмент', 'meta' => []]);

        $this->service()->deleteDocument($document);

        $this->assertSoftDeleted($document);
        $this->assertSame(0, Chunk::query()->count());
        Storage::disk('local')->assertExists($document->path);
    }

    /**
     * Замена файла: версия растёт, чанки снесены, старый файл удалён, новый сохранён.
     */
    public function test_replace_file_bumps_version(): void
    {
        Queue::fake();
        $old = self::txtFile('Старая редакция документа.');
        $document = $this->service()->addFile($this->collection, $old, 'doc.txt');
        $oldPath = $document->path;
        Chunk::create(['document_id' => $document->id, 'position' => 1, 'text' => 'старый фрагмент', 'meta' => []]);

        $new = self::txtFile('Новая редакция документа с изменённым содержанием.');
        $replaced = $this->service()->replaceFile($document, $new);

        $this->assertSame(2, $replaced->version);
        $this->assertSame(Document::STATUS_QUEUED, $replaced->status);
        $this->assertSame(hash_file('sha256', $new), $replaced->checksum);
        $this->assertSame(0, Chunk::query()->count());
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($replaced->path);
        Queue::assertPushed(ParseDocumentJob::class, fn (ParseDocumentJob $job) => $job->documentId === $document->id && $job->version === 2);
    }

    /**
     * Переиндексация без смены файла: версия растёт, чанки снесены, джоба перезапущена.
     */
    public function test_reindex_bumps_version(): void
    {
        Queue::fake();
        $document = Document::factory()->create([
            'collection_id' => $this->collection->id,
            'status' => Document::STATUS_READY,
            'version' => 1,
        ]);
        Chunk::create(['document_id' => $document->id, 'position' => 1, 'text' => 'фрагмент', 'meta' => []]);

        $reindexed = $this->service()->reindex($document);

        $this->assertSame(2, $reindexed->version);
        $this->assertSame(Document::STATUS_QUEUED, $reindexed->status);
        $this->assertSame(0, Chunk::query()->count());
        Queue::assertPushed(ParseDocumentJob::class, fn (ParseDocumentJob $job) => $job->documentId === $document->id && $job->version === 2);
    }

    /**
     * Неподдерживаемое расширение отклоняется до создания записи.
     */
    public function test_unsupported_extension_rejected(): void
    {
        Queue::fake();
        $source = self::txtFile('данные');

        $this->expectException(IngestionException::class);
        $this->expectExceptionMessage('не поддерживается');

        $this->service()->addFile($this->collection, $source, 'archive.zip');
        $this->assertSame(0, Document::query()->count());
    }

    /**
     * Сервис из контейнера.
     */
    private function service(): IngestionService
    {
        return $this->app->make(IngestionService::class);
    }

    /**
     * Временный txt-файл.
     */
    private static function txtFile(string $content): string
    {
        $path = sys_get_temp_dir().'/kb-service-test-'.uniqid().'.txt';
        file_put_contents($path, $content);

        return $path;
    }
}
