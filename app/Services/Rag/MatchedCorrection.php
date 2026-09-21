<?php

namespace App\Services\Rag;

use App\Models\Correction;

/**
 * Смэтченный проверенный ответ с оценкой похожести вопроса.
 */
final class MatchedCorrection
{
    public function __construct(
        public readonly Correction $correction,
        public readonly float $similarity,
    ) {}
}
