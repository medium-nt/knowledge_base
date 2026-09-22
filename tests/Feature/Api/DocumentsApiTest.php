<?php

namespace Tests\Feature\Api;

use App\Jobs\ParseDocumentJob;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ActsAs;
use Tests\TestCase;

/**
 * API документов базы: список со статусами индексации и загрузка файлов.
 */
final class DocumentsApiTest extends TestCase
{
    use ActsAs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsCurator();
        Storage::fake('local');
        Queue::fake();
    }

    /**
     * Список документов со статусами и числом фрагментов.
     */
    public function test_index_lists_documents_with_statuses(): void
    {
        $collection = Collection::factory()->create();
        $ready = Document::factory()->for($collection)->create(['status' => Document::STATUS_READY]);
        Chunk::factory()->count(2)->for($ready)->create();
        Document::factory()->for($collection)->create([
            'status' => Document::STATUS_EMBEDDING,
            'original_name' => 'draft.docx',
        ]);
        Document::factory()->create(); // другая база — не попадает в выдачу

        $response = $this->getJson("/api/collections/{$collection->slug}/documents");

        $response->assertOk()->assertJsonCount(2, 'data');
        $first = collect($response->json('data'))->firstWhere('original_name', $ready->original_name);
        $this->assertSame(Document::STATUS_READY, $first['status']);
        $this->assertSame(2, $first['chunks_count']);
        $second = collect($response->json('data'))->firstWhere('original_name', 'draft.docx');
        $this->assertSame(Document::STATUS_EMBEDDING, $second['status']);
        $this->assertSame(0, $second['chunks_count']);
    }

    /**
     * Загрузка файла создаёт документ в queued и ставит пайплайн в очередь.
     */
    public function test_upload_queues_document(): void
    {
        $collection = Collection::factory()->create();
        $file = UploadedFile::fake()->createWithContent('instrukcija.txt', 'Порядок согласования отпусков.');

        $response = $this->postJson("/api/collections/{$collection->slug}/documents", [
            'file' => $file,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', Document::STATUS_QUEUED)
            ->assertJsonPath('data.original_name', 'instrukcija.txt');
        $document = Document::query()->where('collection_id', $collection->id)->first();
        $this->assertNotNull($document);
        Queue::assertPushed(ParseDocumentJob::class);
        Storage::disk('local')->assertExists($document->path);
    }

    /**
     * Замена документа из UI: новая версия, старые чанки уходят,
     * пайплайн перезапускается, имя меняется на новый файл.
     */
    public function test_replace_endpoint_bumps_version_and_clears_chunks(): void
    {
        $collection = Collection::factory()->create();
        $document = Document::factory()->for($collection)->create([
            'status' => Document::STATUS_READY,
            'version' => 1,
            'original_name' => 'old.txt',
        ]);
        Chunk::factory()->count(2)->for($document)->create();
        $file = UploadedFile::fake()->createWithContent('new.txt', 'Новая редакция регламента.');

        $this->postJson("/api/collections/{$collection->slug}/documents/{$document->id}/replace", [
            'file' => $file,
        ])
            ->assertOk()
            ->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.status', Document::STATUS_QUEUED)
            ->assertJsonPath('data.original_name', 'new.txt');

        $this->assertSame(0, $document->chunks()->count(), 'Старые чанки должны быть удалены до нового прогона');
        Queue::assertPushed(ParseDocumentJob::class);
    }

    /**
     * Замена: 404 для документа другой базы и несуществующего.
     */
    public function test_replace_rejects_foreign_document(): void
    {
        $collection = Collection::factory()->create();
        $foreign = Document::factory()->create(['original_name' => 'чужой.txt']);
        $file = UploadedFile::fake()->createWithContent('new.txt', 'контент');

        $this->postJson("/api/collections/{$collection->slug}/documents/{$foreign->id}/replace", [
            'file' => $file,
        ])->assertNotFound();

        $this->postJson("/api/collections/{$collection->slug}/documents/999999/replace", [
            'file' => $file,
        ])->assertNotFound();
    }

    /**
     * Неподдерживаемое расширение отклоняется валидацией.
     */
    public function test_upload_rejects_unsupported_extension(): void
    {
        $collection = Collection::factory()->create();
        $file = UploadedFile::fake()->create('virus.exe', 100);

        $response = $this->postJson("/api/collections/{$collection->slug}/documents", [
            'file' => $file,
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(0, Document::query()->where('collection_id', $collection->id)->count());
    }

    /**
     * Повторная загрузка того же содержимого — 409 без второго документа.
     */
    public function test_upload_duplicate_conflicts(): void
    {
        $collection = Collection::factory()->create();
        $content = 'Один и тот же текст документа.';

        $this->postJson("/api/collections/{$collection->slug}/documents", [
            'file' => UploadedFile::fake()->createWithContent('a.txt', $content),
        ])->assertCreated();

        $response = $this->postJson("/api/collections/{$collection->slug}/documents", [
            'file' => UploadedFile::fake()->createWithContent('b.txt', $content),
        ]);

        $response->assertConflict();
        $this->assertSame(1, Document::query()->where('collection_id', $collection->id)->count());
    }

    /**
     * Несуществующая база — 404.
     */
    public function test_unknown_collection_not_found(): void
    {
        $file = UploadedFile::fake()->createWithContent('x.txt', 'текст');

        $this->getJson('/api/collections/no-such/documents')->assertNotFound();
        $this->postJson('/api/collections/no-such/documents', ['file' => $file])->assertNotFound();
    }

    /**
     * Удаление документа убирает его фрагменты (эмбеддинги) из поиска.
     */
    public function test_delete_removes_document_and_chunks(): void
    {
        $collection = Collection::factory()->create();
        $document = Document::factory()->for($collection)->create(['status' => Document::STATUS_READY]);
        Chunk::factory()->count(2)->for($document)->create();

        $response = $this->deleteJson("/api/collections/{$collection->slug}/documents/{$document->id}");

        $response->assertNoContent();
        $this->assertSoftDeleted('documents', ['id' => $document->id]);
        $this->assertSame(0, Chunk::query()->where('document_id', $document->id)->count());
    }

    /**
     * Документ из другой базы удалить через эту базу нельзя.
     */
    public function test_delete_document_of_other_collection_not_found(): void
    {
        $collection = Collection::factory()->create();
        $document = Document::factory()->create(); // другая база

        $this->deleteJson("/api/collections/{$collection->slug}/documents/{$document->id}")
            ->assertNotFound();
        $this->assertDatabaseHas('documents', ['id' => $document->id]);
    }
}
