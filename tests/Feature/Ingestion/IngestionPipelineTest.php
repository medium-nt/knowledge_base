<?php

namespace Tests\Feature\Ingestion;

use App\AI\AiManager;
use App\AI\Drivers\Fakes\FakeEmbeddingDriver;
use App\Contracts\EmbeddingDriver;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use App\Services\Ingestion\IngestionException;
use App\Services\Ingestion\IngestionService;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Pgvector\Vector;
use Tests\TestCase;

/**
 * Сквозной ingestion-пайплайн на sync-очереди с фейковым эмбеддером:
 * queued → parsing → chunks → embedding → ready, батчи, версии, сбои.
 */
final class IngestionPipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->fakeEmbedder();
    }

    /**
     * txt проходит пайплайн до ready: все чанки эмбедджены, позиции последовательны.
     */
    public function test_txt_full_pipeline_to_ready(): void
    {
        $paragraphs = [];
        foreach (range(1, 16) as $i) {
            $paragraphs[] = "Пункт {$i} регламента: порядок работы с внутренними документами организации, "
                .'порядок согласования новых редакций и сроки хранения оригиналов в архиве компании.';
        }
        $document = $this->ingest(self::txtFile(implode("\n\n", $paragraphs)), 'reglament.txt');

        $this->assertSame(Document::STATUS_READY, $document->status);

        $chunks = $document->chunks()->orderBy('position')->get();
        $this->assertGreaterThan(1, $chunks->count());
        $this->assertSame(range(1, $chunks->count()), $chunks->pluck('position')->all());
        foreach ($chunks as $chunk) {
            $this->assertNotNull($chunk->embedding);
            $this->assertInstanceOf(Vector::class, $chunk->embedding);
        }
    }

    /**
     * pdf-фикстура: обе короткие страницы собираются в один чанк,
     * мета агрегирует страницы [1, 2] для ссылки на источник.
     */
    public function test_pdf_pipeline_carries_page_meta(): void
    {
        $document = $this->ingest(__DIR__.'/../../fixtures/sample.pdf', 'sample.pdf');

        $this->assertSame(Document::STATUS_READY, $document->status);
        $chunks = $document->chunks()->orderBy('position')->get();
        $this->assertCount(1, $chunks);
        $this->assertSame([1, 2], $chunks->first()->meta['pages']);
        $this->assertStringContainsString('Knowledge base', $chunks->first()->text);
        $this->assertStringContainsString('Second page', $chunks->first()->text);
    }

    /**
     * Батчи: по одному чанку за прогон — джоба перезапускает себя до готовности.
     */
    public function test_embedding_resumes_in_batches(): void
    {
        config(['rag.ingestion.embed_batch_size' => 1]);

        $paragraphs = [];
        foreach (range(1, 12) as $i) {
            $paragraphs[] = "Раздел {$i}: инструкция по эксплуатации оборудования и технике безопасности.";
        }
        $document = $this->ingest(self::txtFile(implode("\n\n", $paragraphs)), 'instr.txt');

        $this->assertSame(Document::STATUS_READY, $document->status);
        $this->assertSame(0, $document->chunks()->whereNull('embedding')->count());
    }

    /**
     * Пустой после парсинга документ (скан без текста) — статус failed с ошибкой.
     */
    public function test_unparsable_document_fails(): void
    {
        try {
            $this->ingest(self::txtFile("   \n\n   "), 'empty.txt');
            $this->fail('Ожидалось исключение пайплайна.');
        } catch (IngestionException $e) {
            $this->assertStringContainsString('не содержит извлекаемого текста', $e->getMessage());
        }

        $document = Document::query()->first();
        $this->assertNotNull($document);
        $this->assertSame(Document::STATUS_FAILED, $document->status);
        $this->assertStringContainsString('не содержит извлекаемого текста', (string) $document->error);
    }

    /**
     * Version-guard: устаревший прогон не переводит статус и не трогает чанки.
     */
    public function test_stale_version_run_is_ignored(): void
    {
        $document = Document::factory()->create([
            'collection_id' => Collection::factory()->create()->id,
            'status' => Document::STATUS_EMBEDDING,
            'version' => 3,
        ]);
        $chunk = Chunk::create(['document_id' => $document->id, 'position' => 1, 'text' => 'фрагмент', 'meta' => []]);

        $done = $this->service()->embedPending($document->id, 2);

        $this->assertTrue($done);
        $this->assertSame(Document::STATUS_EMBEDDING, $document->refresh()->status);
        $this->assertNull($chunk->refresh()->embedding);
    }

    /**
     * Финальный прогон переводит embedding → ready.
     */
    public function test_last_batch_marks_ready(): void
    {
        $document = Document::factory()->create([
            'collection_id' => Collection::factory()->create()->id,
            'status' => Document::STATUS_EMBEDDING,
            'version' => 1,
        ]);
        Chunk::create([
            'document_id' => $document->id,
            'position' => 1,
            'text' => 'фрагмент',
            'meta' => [],
            'embedding' => new Vector((new FakeEmbeddingDriver)->embed(['фрагмент'])[0]),
        ]);

        $done = $this->service()->embedPending($document->id, 1);

        $this->assertTrue($done);
        $this->assertSame(Document::STATUS_READY, $document->refresh()->status);
    }

    /**
     * Замена во время готовности: чанки пересоздаются, версия растёт, ready снова.
     */
    public function test_replace_rebuilds_chunks(): void
    {
        $paragraphs = [];
        foreach (range(1, 8) as $i) {
            $paragraphs[] = "Старый пункт {$i}: положения о внутреннем распорядке организации.";
        }
        $document = $this->ingest(self::txtFile(implode("\n\n", $paragraphs)), 'doc.txt');
        $oldChunkIds = $document->chunks()->pluck('id')->all();

        $newParagraphs = [];
        foreach (range(1, 10) as $i) {
            $newParagraphs[] = "Новый пункт {$i}: обновлённые положения о внутреннем распорядке организации.";
        }
        $replaced = $this->service()->replaceFile($document, self::txtFile(implode("\n\n", $newParagraphs)));

        $this->assertSame(2, $replaced->version);
        $this->assertSame(Document::STATUS_READY, $replaced->refresh()->status);
        $newChunkIds = $replaced->chunks()->pluck('id')->all();
        $this->assertEmpty(array_intersect($oldChunkIds, $newChunkIds));
        $this->assertStringContainsString('Новый пункт 1', $replaced->chunks()->orderBy('position')->first()->text);
    }

    /**
     * Подменить активный эмбеддер фейком (без сети).
     */
    private function fakeEmbedder(): void
    {
        $this->app->instance(AiManager::class, new class($this->app->make(SettingsRepository::class)) extends AiManager
        {
            public function embedder(?string $driver = null): EmbeddingDriver
            {
                return new FakeEmbeddingDriver;
            }
        });
    }

    /**
     * Сервис из контейнера.
     */
    private function service(): IngestionService
    {
        return $this->app->make(IngestionService::class);
    }

    /**
     * Загрузить файл в новую базу и вернуть свежий документ из БД
     * (пайплайн на sync-очереди меняет статусы другим инстансом модели).
     */
    private function ingest(string $source, string $name): Document
    {
        $collection = Collection::factory()->create();

        return $this->service()->addFile($collection, $source, $name)->refresh();
    }

    /**
     * Временный txt-файл.
     */
    private static function txtFile(string $content): string
    {
        $path = sys_get_temp_dir().'/kb-pipeline-test-'.uniqid().'.txt';
        file_put_contents($path, $content);

        return $path;
    }
}
