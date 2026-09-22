<?php

namespace Tests\Feature\Rag;

use App\AI\AiManager;
use App\Contracts\EmbeddingDriver;
use App\Jobs\ReindexEmbeddingsJob;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use App\Services\Rag\ReindexService;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Pgvector\Vector;
use Tests\TestCase;

/**
 * Переиндексация при смене эмбеддера: новые векторы пишутся в staging
 * (meta.embedding_new), живой индекс (chunks.embedding) не меняется до
 * финального атомарного переключения: один прогон + settings + meta-cleanup.
 */
final class ReindexServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('rag.ingestion.embed_batch_size', 1);
    }

    /**
     * Первый прогон: чанк получает staged-вектор, живой индекс не тронут,
     * статус running, счётчик растёт.
     */
    public function test_batch_stages_vector_without_touching_live_index(): void
    {
        [$service, $chunk] = $this->boot();
        $oldEmbedding = (string) $chunk->embedding;

        $service->start(['driver' => 'stub', 'model' => 'stub-2']);
        $finished = $service->processBatch();

        $this->assertFalse($finished, 'Остался второй чанк — прогон не финальный');
        $chunk->refresh();
        $this->assertSame($oldEmbedding, (string) $chunk->embedding, 'Живой индекс должен остаться старым до финала');
        $this->assertNotNull(($chunk->meta ?? [])['embedding_new'] ?? null, 'Staged-вектор должен появиться в meta');

        $state = $this->app->make(SettingsRepository::class)->get('ai.reindex');
        $this->assertSame('running', $state['status']);
        $this->assertSame(1, $state['done']);
    }

    /**
     * Полный цикл: вторая порция staging, финальный прогон атомарно
     * переключает векторы и активный конфиг, meta чист, статус done.
     */
    public function test_full_cycle_switches_index_and_config_atomically(): void
    {
        [$service, $chunk] = $this->boot();
        $service->start(['driver' => 'stub', 'model' => 'stub-2']);
        $service->processBatch(); // чанк 1 (батч = 1)
        $finished = $service->processBatch(); // чанк 2
        $this->assertFalse($finished, 'После второго чанка нужен ещё финальный прогон');

        $finished = $service->processBatch(); // порций нет → финал
        $this->assertTrue($finished);

        $chunk->refresh();
        $expected = new Vector([0.9, 0.9, 0.9, 0.9]);
        $this->assertEquals($expected, $chunk->embedding, 'Живой вектор сменился на новый');
        $this->assertArrayNotHasKey('embedding_new', (array) $chunk->meta, 'Staging-ключ убран');

        $settings = $this->app->make(SettingsRepository::class);
        $this->assertSame('stub-2', $settings->get('ai.embedding')['model'], 'Активный эмбеддер переключён');
        $this->assertSame('done', $settings->get('ai.reindex')['status']);
        $this->assertSame(2, $settings->get('ai.reindex')['done']);
        $this->assertNotNull($settings->get('ai.reindex')['finished_at']);
    }

    /**
     * Счётчик объёма работ: только чанки с живым эмбеддингом
     * (boot создал 2 живых, добавляем один без индекса).
     */
    public function test_start_counts_only_embedded_chunks(): void
    {
        [$service] = $this->boot();
        Chunk::factory()->for($this->document())->create(['embedding' => null]);

        $state = $service->start(['driver' => 'stub', 'model' => 'stub-2']);

        $this->assertSame(2, $state['total']);
    }

    /**
     * Сбой: статус failed с сообщением для страницы настроек.
     */
    public function test_failure_marks_state_failed(): void
    {
        [$service] = $this->boot();
        $service->start(['driver' => 'stub', 'model' => 'stub-2']);

        $service->markFailed('boom');

        $state = $this->app->make(SettingsRepository::class)->get('ai.reindex');
        $this->assertSame('failed', $state['status']);
        $this->assertSame('boom', $state['message']);
    }

    /**
     * Прогон без запущенной переиндексации: true без сайд-эффектов —
     * защита от повторных джоб после сбоя или завершения.
     */
    public function test_process_batch_when_idle_returns_true_without_side_effects(): void
    {
        $chunk = Chunk::factory()->for($this->document())->create([
            'embedding' => new Vector([0.1, 0.1, 0.1, 0.1]),
        ]);
        $service = $this->app->make(ReindexService::class);

        $finished = $service->processBatch();

        $this->assertTrue($finished);
        $this->assertNull($this->app->make(SettingsRepository::class)->get('ai.reindex'), 'Статус не должен появиться');
        $chunk->refresh();
        $this->assertArrayNotHasKey('embedding_new', (array) $chunk->meta, 'Staging-вектор не должен появиться');
    }

    /**
     * Джоб при статусе idle ничего не делает и не ставит повтор.
     */
    public function test_job_when_idle_finishes_without_requeue(): void
    {
        Queue::fake();
        $service = $this->app->make(ReindexService::class);

        (new ReindexEmbeddingsJob)->handle($service);

        Queue::assertNothingPushed();
        $this->assertSame('idle', $service->state()['status']);
    }

    /**
     * Джоб с остатком чанков перезапускает себя в конец очереди.
     */
    public function test_job_requeues_itself_while_chunks_remain(): void
    {
        Queue::fake();
        [$service] = $this->boot();
        $service->start(['driver' => 'stub', 'model' => 'stub-2']);

        (new ReindexEmbeddingsJob)->handle($service);

        Queue::assertPushed(ReindexEmbeddingsJob::class);
    }

    /**
     * Финальный сбой джоба: статус failed с причиной, finished_at проставлен.
     */
    public function test_job_failed_marks_reindex_failed(): void
    {
        [$service] = $this->boot();

        (new ReindexEmbeddingsJob)->failed(new \RuntimeException('boom'));

        $state = $service->state();
        $this->assertSame('failed', $state['status']);
        $this->assertSame('boom', $state['message']);
        $this->assertNotNull($state['finished_at']);
    }

    /**
     * Раскладка: документ с двумя чанками (старые векторы), AiManager
     * подменён на stub-эмбеддер [0.9, 0.9, 0.9, 0.9].
     *
     * @return array{0: ReindexService, 1: Chunk}
     */
    private function boot(): array
    {
        $document = $this->document();
        $chunks = Chunk::factory()->for($document)->count(2)->create([
            'embedding' => new Vector([0.1, 0.1, 0.1, 0.1]),
        ]);

        $this->app->singleton(AiManager::class, function () {
            return new class($this->app->make(SettingsRepository::class)) extends AiManager
            {
                public function makeEmbedder(array $config): EmbeddingDriver
                {
                    return new class implements EmbeddingDriver
                    {
                        public function embed(array $texts): array
                        {
                            return array_map(fn (): array => [0.9, 0.9, 0.9, 0.9], $texts);
                        }

                        public function dimension(): int
                        {
                            return 4;
                        }
                    };
                }
            };
        });

        return [$this->app->make(ReindexService::class), $chunks[0]];
    }

    /**
     * Документ с готовым статусом для реалистичной раскладки.
     */
    private function document(): Document
    {
        $collection = Collection::factory()->create();

        return Document::factory()->for($collection)->create(['status' => Document::STATUS_READY]);
    }
}
