<?php

namespace App\Services\Ingestion;

/**
 * Чанкование распарсенного документа: сборка фрагментов не длиннее лимита
 * символов из целых абзацев (некуда — предложений), с перекрытием между
 * соседними чанками и агрегацией мета (страницы/секции) для источников.
 *
 * Чанк = единица эмбеддинга: лимит задаётся под активную модель эмбеддингов
 * (GigaChat Embeddings держит ~514 токенов ≈ 1400 символов, поэтому дефолт
 * rag.chunk.max_chars = 1200, а не «800 токенов» из общего RAG-практикума).
 */
final class Chunker
{
    public function __construct(
        private readonly int $maxChars,
        private readonly int $overlapChars,
    ) {}

    /**
     * Секции парсера → чанки для эмбеддинга.
     *
     * @param  list<array{text: string, meta: array}>  $sections
     * @return list<array{text: string, meta: array}> meta: {pages?: list<int>, sections?: list<int>}
     */
    public function chunk(array $sections): array
    {
        $max = max(1, $this->maxChars);
        $units = [];
        foreach ($sections as $section) {
            $text = $this->normalize((string) $section['text']);
            if ($text === '') {
                continue;
            }
            foreach ($this->splitToUnits($text, $max) as $unitText) {
                if ($unitText === '') {
                    continue;
                }
                $units[] = ['text' => $unitText, 'meta' => $section['meta'] ?? []];
            }
        }

        $chunks = [];
        $buffer = [];
        $bufferLen = 0;
        foreach ($units as $unit) {
            $unitLen = mb_strlen($unit['text']);
            if ($buffer !== [] && $bufferLen + 2 + $unitLen > $max) {
                $chunks[] = $this->buildChunk($buffer);
                // Перекрытие оставляет место хотя бы для одного следующего юнита.
                $allowed = max(0, $max - $unitLen - 2);
                $overlap = $this->overlapTail($buffer, min($this->overlapChars, $allowed), $max);
                $buffer = $overlap === '' ? [] : [['text' => $overlap, 'meta' => end($buffer)['meta']]];
                $bufferLen = mb_strlen($overlap);
            }
            $buffer[] = $unit;
            $bufferLen += ($bufferLen > 0 ? 2 : 0) + $unitLen;
        }
        if ($buffer !== []) {
            $chunks[] = $this->buildChunk($buffer);
        }

        return $chunks;
    }

    /**
     * Нормализация пробельных символов: \r, табы, серии пробелов и переводов строк.
     */
    private function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('~[ \t\x{00A0}]+~u', ' ', $text);
        $text = preg_replace('~\n{3,}~', "\n\n", $text);

        return trim((string) $text);
    }

    /**
     * Текст → юниты чанкования: целые абзацы; абзац длиннее лимита —
     * целые предложения; предложение длиннее лимита — жёсткая резка.
     *
     * @return list<string>
     */
    private function splitToUnits(string $text, int $max): array
    {
        $units = [];
        foreach (preg_split('~\n{2,}~', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            if (mb_strlen($paragraph) <= $max) {
                $units[] = $paragraph;

                continue;
            }
            foreach ($this->splitSentences($paragraph) as $sentence) {
                if (mb_strlen($sentence) <= $max) {
                    $units[] = $sentence;

                    continue;
                }
                foreach (mb_str_split($sentence, $max) as $piece) {
                    $units[] = $piece;
                }
            }
        }

        return $units;
    }

    /**
     * Разбивка абзаца на предложения по завершающей пунктуации.
     *
     * @return list<string>
     */
    private function splitSentences(string $paragraph): array
    {
        $parts = preg_split('~(?<=[.!?…])\s+~u', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(trim(...), $parts);
    }

    /**
     * Итоговый чанк из буфера юнитов: текст + агрегированная мета.
     *
     * @param  list<array{text: string, meta: array}>  $buffer
     * @return array{text: string, meta: array}
     */
    private function buildChunk(array $buffer): array
    {
        $pages = [];
        $sectionIdx = [];
        foreach ($buffer as $unit) {
            $page = $unit['meta']['page'] ?? null;
            if (is_int($page)) {
                $pages[$page] = $page;
            }
            $section = $unit['meta']['section'] ?? null;
            if (is_int($section)) {
                $sectionIdx[$section] = $section;
            }
        }

        $meta = [];
        if ($pages !== []) {
            ksort($pages);
            $meta['pages'] = array_values($pages);
        }
        if ($sectionIdx !== []) {
            ksort($sectionIdx);
            $meta['sections'] = array_values($sectionIdx);
        }

        return ['text' => implode("\n\n", array_column($buffer, 'text')), 'meta' => $meta];
    }

    /**
     * Хвост чанка для перекрытия со следующим: целые юниты суммарной длиной
     * до overlap; одиночный длинный юнит отдаётся хвостом строки.
     *
     * @param  list<array{text: string, meta: array}>  $buffer
     */
    private function overlapTail(array $buffer, int $overlap, int $max): string
    {
        $overlap = min(max(0, $overlap), $max - 1);
        if ($overlap === 0) {
            return '';
        }

        $tail = '';
        for ($i = count($buffer) - 1; $i >= 0; $i--) {
            $candidate = $tail === '' ? $buffer[$i]['text'] : $buffer[$i]['text']."\n\n".$tail;
            if (mb_strlen($candidate) > $overlap) {
                return $tail === '' ? $this->tailCut($candidate, $overlap) : $tail;
            }
            $tail = $candidate;
        }

        return $tail;
    }

    /**
     * Последние $length символов, обрезанные по границе слова.
     */
    private function tailCut(string $text, int $length): string
    {
        $tail = mb_substr($text, -$length);
        $space = mb_strpos($tail, ' ');
        if ($space !== false && $space < $length - 1) {
            $tail = mb_substr($tail, $space + 1);
        }

        return trim($tail);
    }
}
