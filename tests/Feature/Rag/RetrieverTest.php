<?php

namespace Tests\Feature\Rag;

use App\AI\AiManager;
use App\Contracts\EmbeddingDriver;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use App\Services\Rag\Retriever;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pgvector\Vector;
use Tests\TestCase;

/**
 * Векторный поиск по базе: ранжирование по косинусной близости, отсечение
 * неготовых/чужих/пустых фрагментов, ссылка на источник. На sqlite поиск
 * идёт через PHP-ветку Retriever (прод-путь pgvector проверен живым прогоном
 * на Postgres в рамках этапа).
 */
final class RetrieverTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Самый близкий фрагмент первый; неготовые документы, чужие базы и
     * фрагменты без эмбеддинга в выдачу не попадают.
     */
    public function test_search_ranks_and_filters(): void
    {
        $collection = Collection::factory()->create();
        $ready = $this->readyDocument($collection, 'Регламент отпусков.docx');

        $vacation = $this->chunk($ready, 1, 'Порядок оформления отпусков и сроки согласования.', ['pages' => [3, 4]], [1.0, 0.0, 0.0, 0.0]);
        $trip = $this->chunk($ready, 2, 'Порядок оформления командировок и авансовых отчётов.', [], [0.0, 1.0, 0.0, 0.0]);

        // Отсекаются: неготовый документ, чужая база, чанк без эмбеддинга.
        $this->chunk($this->readyDocument($collection, 'Черновик.docx', Document::STATUS_EMBEDDING), 1, 'Черновик про отпуска.', [], [0.95, 0.05, 0.0, 0.0]);
        $this->chunk($this->readyDocument(Collection::factory()->create(), 'Чужая база.docx'), 1, 'Отпуска в другой базе.', [], [1.0, 0.0, 0.0, 0.0]);
        $this->chunk($ready, 3, 'Фрагмент без эмбеддинга.', [], null);

        // Вопрос ближе к чанку про отпуска: вектор [0.9, 0.1, 0, 0].
        $this->stubEmbedder(['как оформить отпуск' => [0.9, 0.1, 0.0, 0.0]]);

        $results = $this->retriever()->search($collection, 'как оформить отпуск');

        $this->assertCount(2, $results);
        $this->assertSame($vacation->id, $results[0]->chunkId);
        $this->assertSame($trip->id, $results[1]->chunkId);
        $this->assertGreaterThan($results[1]->similarity, $results[0]->similarity);
        $this->assertEqualsWithDelta(0.9939, $results[0]->similarity, 0.001);
    }

    /**
     * Ссылка на источник: документ + диапазон страниц.
     */
    public function test_source_label_with_pages(): void
    {
        $collection = Collection::factory()->create();
        $document = $this->readyDocument($collection, 'Регламент отпусков.docx');
        $vacation = $this->chunk($document, 1, 'Порядок оформления отпусков.', ['pages' => [3, 4]], [1.0, 0.0, 0.0, 0.0]);
        $this->stubEmbedder(['отпуск' => [1.0, 0.0, 0.0, 0.0]]);

        $results = $this->retriever()->search($collection, 'отпуск');

        $this->assertSame('Регламент отпусков.docx, стр. 3–4', $results[0]->sourceLabel());
        $this->assertSame($document->id, $results[0]->documentId);
        $this->assertSame('Порядок оформления отпусков.', $results[0]->text);
        $this->assertEqualsWithDelta(1.0, $results[0]->similarity, 0.0001);
    }

    /**
     * top=N ограничивает выдачу.
     */
    public function test_top_limits_results(): void
    {
        $collection = Collection::factory()->create();
        $document = $this->readyDocument($collection, 'doc.txt');
        $this->chunk($document, 1, 'Первый.', [], [1.0, 0.0, 0.0, 0.0]);
        $this->chunk($document, 2, 'Второй.', [], [0.8, 0.6, 0.0, 0.0]);
        $this->chunk($document, 3, 'Третий.', [], [0.6, 0.8, 0.0, 0.0]);
        $this->stubEmbedder(['вопрос' => [1.0, 0.0, 0.0, 0.0]]);

        $this->assertCount(2, $this->retriever()->search($collection, 'вопрос', 2));
    }

    /**
     * Готовый документ базы.
     */
    private function readyDocument(Collection $collection, string $name, string $status = Document::STATUS_READY): Document
    {
        return Document::factory()->create([
            'collection_id' => $collection->id,
            'original_name' => $name,
            'status' => $status,
        ]);
    }

    /**
     * Фрагмент с вектором и мета.
     *
     * @param  array{pages?: list<int>, sections?: list<int>}  $meta
     * @param  list<float>|null  $vector
     */
    private function chunk(Document $document, int $position, string $text, array $meta, ?array $vector): Chunk
    {
        return Chunk::create([
            'document_id' => $document->id,
            'position' => $position,
            'text' => $text,
            'meta' => $meta,
            'embedding' => $vector === null ? null : new Vector($vector),
        ]);
    }

    /**
     * Эмбеддер с предзаданными векторами для вопросов (детерминированный).
     *
     * @param  array<string, list<float>>  $vectors
     */
    private function stubEmbedder(array $vectors): void
    {
        $this->app->instance(AiManager::class, new class($this->app->make(SettingsRepository::class), $vectors) extends AiManager
        {
            /** @param  array<string, list<float>>  $vectors */
            public function __construct(private readonly SettingsRepository $settings, private readonly array $vectors)
            {
                parent::__construct($this->settings);
            }

            public function embedder(?string $driver = null): EmbeddingDriver
            {
                return new class($this->vectors) implements EmbeddingDriver
                {
                    /** @param  array<string, list<float>>  $vectors */
                    public function __construct(private readonly array $vectors) {}

                    public function embed(array $texts): array
                    {
                        return array_map(fn (string $text): array => $this->vectors[$text] ?? array_fill(0, 4, 0.1), $texts);
                    }

                    public function dimension(): int
                    {
                        return 4;
                    }
                };
            }
        });
    }

    /**
     * Ретривер из контейнера.
     */
    private function retriever(): Retriever
    {
        return $this->app->make(Retriever::class);
    }
}
