<?php

namespace App\Services\Rag;

use Pgvector\Vector;

/**
 * Векторная математика для резервного (не-pgvector) пути поиска:
 * косинусное расстояние в PHP. Прод-путь считает pgvector в SQL.
 */
final class VectorMath
{
    /**
     * Косинусное расстояние: 1 − cosine similarity (0 — идентичны, 1 — ортогональны).
     * Нулевой вектор не имеет направления — считаем максимально далёким.
     */
    public static function cosineDistance(Vector $a, Vector $b): float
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
}
