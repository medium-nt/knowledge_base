<?php

namespace App\Services\Rag;

use App\AI\AiManager;
use App\Models\Collection;
use App\Models\Correction;
use Illuminate\Support\Facades\DB;
use Pgvector\Vector;

/**
 * Матч «проверенных ответов» (слой самоисправления): вопрос эмбеддится и
 * сравнивается с каноническими вопросами активных Correction базы; совпадение
 * выше порога (0.92 из ТЗ) отдаётся ДО векторного поиска по документам.
 * На pgsql — расстояние pgvector в SQL, иначе PHP-косинус (тесты sqlite).
 */
final class CorrectionMatcher
{
    public function __construct(private readonly AiManager $ai) {}

    /**
     * Самый близкий активный проверенный ответ базы, если похожесть ≥ порога.
     */
    public function match(Collection $collection, string $question): ?MatchedCorrection
    {
        $vector = new Vector($this->ai->embedder()->embed([$question])[0]);
        $threshold = (float) config('rag.correction_threshold', 0.92);

        $row = DB::connection()->getDriverName() === 'pgsql'
            ? $this->matchInPgvector($collection, $vector)
            : $this->matchInMemory($collection, $vector);

        return $row !== null && (1 - $row[1]) >= $threshold
            ? new MatchedCorrection($row[0], 1 - $row[1])
            : null;
    }

    /**
     * Быстрый путь pgvector: ближайший по косинусному расстоянию в SQL.
     *
     * @return array{0: Correction, 1: float}|null [модель, расстояние]
     */
    private function matchInPgvector(Collection $collection, Vector $vector): ?array
    {
        $row = Correction::query()
            ->select('corrections.*')
            ->selectRaw('(question_embedding <=> ?) as distance', [$vector])
            ->where('collection_id', $collection->id)
            ->where('is_active', true)
            ->whereNotNull('question_embedding')
            ->orderByRaw('(question_embedding <=> ?) asc', [$vector])
            ->first();

        return $row === null ? null : [$row, (float) $row->distance];
    }

    /**
     * Резервный путь без pgvector: косинус в PHP.
     *
     * @return array{0: Correction, 1: float}|null [модель, расстояние]
     */
    private function matchInMemory(Collection $collection, Vector $vector): ?array
    {
        $best = Correction::query()
            ->where('collection_id', $collection->id)
            ->where('is_active', true)
            ->whereNotNull('question_embedding')
            ->get()
            ->map(fn (Correction $correction) => [$correction, VectorMath::cosineDistance($correction->question_embedding, $vector)])
            ->sortBy(fn (array $pair) => $pair[1])
            ->first();

        return $best === null ? null : [$best[0], $best[1]];
    }
}
