<?php

namespace Tests\Feature\Console;

use App\AI\AiManager;
use App\AI\Drivers\Fakes\FakeEmbeddingDriver;
use App\Contracts\EmbeddingDriver;
use App\Models\Collection;
use App\Models\Document;
use App\Services\Ingestion\IngestionService;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * CLI ingestion: rag:ingest (--sync), rag:reindex, rag:documents —
 * сквозные прогоны с фейковым эмбеддером.
 */
final class IngestCommandsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->fakeEmbedder();
    }

    /**
     * rag:ingest --sync: файл проходит пайплайн, документ ready.
     */
    public function test_ingest_sync_processes_document(): void
    {
        $collection = Collection::factory()->create(['slug' => 'reglamenty']);
        $source = self::txtFile('reglament', "Регламент базы знаний.\n\nПервый раздел с положениями.");

        $this->artisan('rag:ingest', ['collection' => 'reglamenty', 'file' => [$source], '--sync' => true])
            ->assertSuccessful();

        $document = Document::query()->firstOrFail();
        $this->assertSame(Document::STATUS_READY, $document->status);
        $this->assertSame(basename($source), $document->original_name);
        $this->assertGreaterThan(0, $document->chunks()->count());
    }

    /**
     * Дубликат контента — код 1, сообщение об ошибке, второй документ не создаётся.
     */
    public function test_ingest_rejects_duplicate(): void
    {
        $collection = Collection::factory()->create();
        $source = self::txtFile('dup', 'Содержание единственного документа.');

        $this->artisan('rag:ingest', ['collection' => $collection->slug, 'file' => [$source], '--sync' => true])
            ->assertSuccessful();
        $this->artisan('rag:ingest', ['collection' => $collection->slug, 'file' => [$source], '--sync' => true])
            ->assertFailed()
            ->expectsOutputToContain('уже загружен');

        $this->assertSame(1, Document::query()->count());
    }

    /**
     * Неизвестная база — код 1.
     */
    public function test_ingest_unknown_collection_fails(): void
    {
        $source = self::txtFile('x', 'Содержание.');

        $this->artisan('rag:ingest', ['collection' => 'no-such', 'file' => [$source]])
            ->assertFailed()
            ->expectsOutputToContain('База знаний не найдена');
    }

    /**
     * rag:reindex: версия растёт, документ снова ready.
     */
    public function test_reindex_rebuilds_document(): void
    {
        $collection = Collection::factory()->create();
        $document = $this->ingest($collection, 'Положение об отпусках, продолжение положения.');

        $this->artisan('rag:reindex', ['document' => $document->id])->assertSuccessful();

        $document->refresh();
        $this->assertSame(2, $document->version);
        $this->assertSame(Document::STATUS_READY, $document->status);
        $this->assertGreaterThan(0, $document->chunks()->count());
    }

    /**
     * rag:reindex несуществующего id — код 1.
     */
    public function test_reindex_unknown_document_fails(): void
    {
        $this->artisan('rag:reindex', ['document' => 999])
            ->assertFailed()
            ->expectsOutputToContain('Документ не найден');
    }

    /**
     * rag:documents: таблица содержит имя файла и статус.
     */
    public function test_documents_lists_statuses(): void
    {
        $collection = Collection::factory()->create();
        $this->ingest($collection, 'Регламент командировок, порядок оформления.');

        $this->artisan('rag:documents', ['collection' => $collection->slug])
            ->assertSuccessful()
            ->expectsOutputToContain('ready');
    }

    /**
     * Загрузить файл через сервис (sync-очередь в тестах прогоняет пайплайн).
     */
    private function ingest(Collection $collection, string $content): Document
    {
        $source = self::txtFile('doc', $content);

        return $this->app->make(IngestionService::class)
            ->addFile($collection, $source, basename($source))
            ->refresh();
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
     * Временный txt-файл с заданным префиксом имени.
     */
    private static function txtFile(string $namePrefix, string $content): string
    {
        $path = sys_get_temp_dir().'/kb-'.$namePrefix.'-'.uniqid().'.txt';
        file_put_contents($path, $content);

        return $path;
    }
}
