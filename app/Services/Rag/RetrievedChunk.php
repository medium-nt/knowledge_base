<?php

namespace App\Services\Rag;

/**
 * Найденный векторным поиском фрагмент с оценкой релевантности
 * и готовой ссылкой на источник для UI (документ + страница/раздел).
 */
final class RetrievedChunk
{
    /**
     * @param  array{pages?: list<int>, sections?: list<int>}  $meta
     */
    public function __construct(
        public readonly int $chunkId,
        public readonly int $documentId,
        public readonly string $documentName,
        public readonly int $position,
        public readonly string $text,
        public readonly array $meta,
        public readonly float $similarity,
    ) {}

    /**
     * Человекочитаемая ссылка на источник: «Регламент.docx, стр. 3–4».
     */
    public function sourceLabel(): string
    {
        $label = $this->documentName;

        $pages = $this->meta['pages'] ?? [];
        if ($pages !== []) {
            $label .= ', стр. '.min($pages).(count($pages) > 1 ? '–'.max($pages) : '');
        }

        $sections = $this->meta['sections'] ?? [];
        if ($sections !== []) {
            $label .= ', раздел '.min($sections).(count($sections) > 1 ? '–'.max($sections) : '');
        }

        return $label;
    }
}
