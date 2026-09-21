<?php

namespace App\Services\Rag;

use App\AI\AiManager;
use App\Models\Chunk;
use App\Models\Collection;
use App\Models\Document;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Pgvector\Vector;

/**
 * Векторный поиск по базе знаний: эмбеддинг вопроса → топ-N релевантных
 * фрагментов готовых документов. На pgsql — косинусное расстояние pgvector
 * в SQL (HNSW-индекс); на других драйверах — PHP-косинус (тесты sqlite,
 * дев без Postgres). Решение о пороге релевантности — за вызывающим.
 */
final class Retriever
{
    public function __construct(private readonly AiManager $ai) {}

    /**
     * Топ-N фрагментов базы по похожести на вопрос, по убыванию релевантности.
     *
     * @param  int  $top  размер выдачи (промпт-бюджет: топ-8 из ТЗ)
     * @return list<RetrievedChunk>
     */
    public function search(Collection $collection, string $question, int $top = 8): array
    {
        $vector = new Vector($this->ai->embedder()->embed([$question])[0]);

        return DB::connection()->getDriverName() === 'pgsql'
            ? $this->searchInPgvector($collection, $vector, $top)
            : $this->searchInMemory($collection, $vector, $top);
    }

    /**
     * Быстрый путь: сортировка и лимит в SQL, индекс HNSW.
     *
     * @return list<RetrievedChunk>
     */
    private function searchInPgvector(Collection $collection, Vector $vector, int $top): array
    {
        $rows = Chunk::query()
            ->select('chunks.*')
            ->selectRaw('documents.original_name as document_name, (chunks.embedding <=> ?) as distance', [$vector])
            ->join('documents', 'documents.id', '=', 'chunks.document_id')
            ->where('documents.collection_id', $collection->id)
            ->where('documents.status', Document::STATUS_READY)
            ->whereNull('documents.deleted_at')
            ->whereNotNull('chunks.embedding')
            ->when($top > 0, fn (Builder $query) => $query->limit($top))
            ->orderByRaw('(chunks.embedding <=> ?) asc', [$vector])
            ->get();

        return $this->toResults($rows->map(fn (Chunk $row) => [$row, 1 - (float) $row->distance]));
    }

    /**
     * Резервный путь без pgvector: косинус в PHP на всех строках базы.
     *
     * @return list<RetrievedChunk>
     */
    private function searchInMemory(Collection $collection, Vector $vector, int $top): array
    {
        $rows = Chunk::query()
            ->select('chunks.*', 'documents.original_name as document_name')
            ->join('documents', 'documents.id', '=', 'chunks.document_id')
            ->where('documents.collection_id', $collection->id)
            ->where('documents.status', Document::STATUS_READY)
            ->whereNull('documents.deleted_at')
            ->whereNotNull('chunks.embedding')
            ->get()
            ->map(fn (Chunk $row) => [$row, 1 - $this->cosineDistance($row->embedding, $vector)])
            ->sortByDesc(fn (array $pair) => $pair[1])
            ->values();

        return $this->toResults($top > 0 ? $rows->take($top) : $rows);
    }

    /**
     * Косинусное расстояние двух векторов: 1 − cosine similarity.
     */
    private function cosineDistance(Vector $a, Vector $b): float
    {
        $x = $a->toArray();
        $y = $b->toArray();
        $dot = 0.0;
        $nx = 0.0;
        $ny = 0.0;
        $n = min(count($x), count($y));
        for ($i = 0; $i < $n; $i++) {
            $dot += $x[$i] * $y[$i];
            $nx += $x[$i] * $x[$i];
            $ny += $y[$i] * $y[$i];
        }

        $denominator = sqrt($nx) * sqrt($ny);

        return $denominator > 0 ? 1 - ($dot / $denominator) : 1.0;
    }

    /**
     * Строки выдачи → DTO.
     *
     * @param  iterable<array{0: Chunk, 1: float}>  $pairs  [строка, similarity]
     * @return list<RetrievedChunk>
     */
    private function toResults(iterable $pairs): array
    {
        $results = [];
        foreach ($pairs as [$row, $similarity]) {
            $results[] = new RetrievedChunk(
                chunkId: $row->id,
                documentId: $row->document_id,
                documentName: (string) $row->document_name,
                position: $row->position,
                text: $row->text,
                meta: (array) $row->meta,
                similarity: (float) $similarity,
            );
        }

        return $results;
    }
}
