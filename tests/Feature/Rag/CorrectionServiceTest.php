<?php

namespace Tests\Feature\Rag;

use App\AI\AiManager;
use App\Contracts\EmbeddingDriver;
use App\Models\Collection;
use App\Models\Correction;
use App\Models\User;
use App\Services\Rag\CorrectionMatcher;
use App\Services\Rag\CorrectionService;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pgvector\Vector;
use Tests\TestCase;

/**
 * Создание проверенных ответов: эмбеддинг канонического вопроса вычисляется
 * при создании (иначе матч CorrectionMatcher мёртв), пересчёт при правке.
 */
final class CorrectionServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Созданный куратором ответ получает эмбеддинг и сразу матчится.
     */
    public function test_create_embeds_question_and_matches(): void
    {
        $collection = Collection::factory()->create();
        $author = User::factory()->create();
        $this->stubEmbedder(['Как оформить отпуск?' => [1.0, 0.0, 0.0, 0.0]]);

        $correction = $this->service()->create(
            $collection,
            $author,
            'Как оформить отпуск?',
            '<p>Заявление в СЭД за 3 дня.</p>'
        );

        $this->assertInstanceOf(Vector::class, $correction->question_embedding);
        $this->assertSame([1.0, 0.0, 0.0, 0.0], $correction->question_embedding->toArray());
        $this->assertTrue((bool) $correction->is_active);
        $this->assertSame($author->id, $correction->created_by);

        $this->stubEmbedder([
            'Как оформить отпуск?' => [1.0, 0.0, 0.0, 0.0],
            'как мне уйти в отпуск' => [0.95, 0.05, 0.0, 0.0],
        ]);
        $match = $this->app->make(CorrectionMatcher::class)->match($collection, 'как мне уйти в отпуск');
        $this->assertNotNull($match, 'Созданный через сервис ответ должен матчится');
        $this->assertSame($correction->id, $match->correction->id);
    }

    /**
     * Правка вопроса пересчитывает эмбеддинг.
     */
    public function test_reembed_recalculates_vector(): void
    {
        $collection = Collection::factory()->create();
        $correction = Correction::factory()->create([
            'collection_id' => $collection->id,
            'question' => 'старый вопрос',
            'question_embedding' => new Vector([0.0, 1.0, 0.0, 0.0]),
        ]);
        $correction->update(['question' => 'новый вопрос']);
        $this->stubEmbedder(['новый вопрос' => [1.0, 0.0, 0.0, 0.0]]);

        $correction = $this->service()->reembed($correction->fresh());

        // числовое равенство: после roundtrip через БД тип int/float не фиксируется
        $this->assertEquals([1.0, 0.0, 0.0, 0.0], $correction->question_embedding->toArray());
    }

    /**
     * Сервис из контейнера.
     */
    private function service(): CorrectionService
    {
        return $this->app->make(CorrectionService::class);
    }

    /**
     * Эмбеддер с предзаданными векторами.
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
