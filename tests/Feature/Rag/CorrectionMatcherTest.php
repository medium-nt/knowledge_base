<?php

namespace Tests\Feature\Rag;

use App\AI\AiManager;
use App\Contracts\EmbeddingDriver;
use App\Models\Collection;
use App\Models\Correction;
use App\Services\Rag\CorrectionMatcher;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pgvector\Vector;
use Tests\TestCase;

/**
 * Матч «проверенных ответов»: самый близкий активный ответ базы выдаётся при
 * похожести ≥ порога (0.92 из ТЗ); неактивные, чужие и безэмбеддинговые не матчатся.
 */
final class CorrectionMatcherTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Похожий вопрос (sim ≈ 0.99) матчится до векторного поиска.
     */
    public function test_matches_similar_question(): void
    {
        $collection = Collection::factory()->create();
        $correction = Correction::factory()->create([
            'collection_id' => $collection->id,
            'question' => 'Как оформить отпуск?',
            'is_active' => true,
            'question_embedding' => new Vector([1.0, 0.0, 0.0, 0.0]),
        ]);
        $this->stubEmbedder(['как мне уйти в отпуск' => [0.95, 0.05, 0.0, 0.0]]);

        $match = $this->matcher()->match($collection, 'как мне уйти в отпуск');

        $this->assertNotNull($match);
        $this->assertSame($correction->id, $match->correction->id);
        $this->assertEqualsWithDelta(0.9986, $match->similarity, 0.001);
    }

    /**
     * Непохожий вопрос (sim ≈ 0.71 < 0.92) не матчится.
     */
    public function test_does_not_match_below_threshold(): void
    {
        $collection = Collection::factory()->create();
        Correction::factory()->create([
            'collection_id' => $collection->id,
            'is_active' => true,
            'question_embedding' => new Vector([1.0, 0.0, 0.0, 0.0]),
        ]);
        $this->stubEmbedder(['вопрос' => [0.7, 0.7, 0.0, 0.0]]);

        $this->assertNull($this->matcher()->match($collection, 'вопрос'));
    }

    /**
     * Неактивные ответы и ответы другой базы не участвуют в матче.
     */
    public function test_inactive_and_foreign_ignored(): void
    {
        $collection = Collection::factory()->create();
        Correction::factory()->create([
            'collection_id' => $collection->id,
            'is_active' => false,
            'question_embedding' => new Vector([1.0, 0.0, 0.0, 0.0]),
        ]);
        Correction::factory()->create([
            'collection_id' => Collection::factory()->create()->id,
            'is_active' => true,
            'question_embedding' => new Vector([1.0, 0.0, 0.0, 0.0]),
        ]);
        $this->stubEmbedder(['вопрос' => [1.0, 0.0, 0.0, 0.0]]);

        $this->assertNull($this->matcher()->match($collection, 'вопрос'));
    }

    /**
     * Из двух кандидатов берётся самый близкий.
     */
    public function test_best_match_wins(): void
    {
        $collection = Collection::factory()->create();
        $far = Correction::factory()->create([
            'collection_id' => $collection->id,
            'question' => 'дальний',
            'is_active' => true,
            'question_embedding' => new Vector([0.0, 1.0, 0.0, 0.0]),
        ]);
        $near = Correction::factory()->create([
            'collection_id' => $collection->id,
            'question' => 'ближний',
            'is_active' => true,
            'question_embedding' => new Vector([1.0, 0.0, 0.0, 0.0]),
        ]);
        $this->stubEmbedder(['вопрос' => [0.9, 0.1, 0.0, 0.0]]);

        $match = $this->matcher()->match($collection, 'вопрос');

        $this->assertSame($near->id, $match->correction->id);
        $this->assertNotSame($far->id, $match->correction->id);
    }

    /**
     * Мэтчер из контейнера.
     */
    private function matcher(): CorrectionMatcher
    {
        return $this->app->make(CorrectionMatcher::class);
    }

    /**
     * Эмбеддер с предзаданными векторами для вопросов.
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
}
