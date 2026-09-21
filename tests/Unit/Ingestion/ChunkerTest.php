<?php

namespace Tests\Unit\Ingestion;

use App\Services\Ingestion\Chunker;
use PHPUnit\Framework\TestCase;

/**
 * Чанкование распарсенного документа: лимит размера, перекрытие между чанками,
 * резка абзацев по предложениям, агрегация мета (страницы/секции) в чанк.
 */
final class ChunkerTest extends TestCase
{
    /**
     * Короткий текст укладывается в один чанк без изменений (после нормализации).
     */
    public function test_short_text_single_chunk(): void
    {
        $chunks = (new Chunker(1200, 160))->chunk([
            ['text' => "Первый абзац.\n\nВторой абзац.", 'meta' => []],
        ]);

        $this->assertCount(1, $chunks);
        $this->assertSame("Первый абзац.\n\nВторой абзац.", $chunks[0]['text']);
        $this->assertSame([], $chunks[0]['meta']);
    }

    /**
     * Каждый чанк не превышает лимит, текст не теряется (склейка всех чанков
     * содержит исходные абзацы).
     */
    public function test_respects_limit_and_keeps_content(): void
    {
        $paragraphs = [];
        foreach (range(1, 12) as $i) {
            $paragraphs[] = 'Абзац номер '.$i.' с достаточно длинным содержанием, чтобы не уместиться целиком.';
        }
        $text = implode("\n\n", $paragraphs);

        $chunks = (new Chunker(300, 50))->chunk([['text' => $text, 'meta' => []]]);

        $this->assertGreaterThan(1, count($chunks));
        $glued = implode("\n\n", array_column($chunks, 'text'));
        foreach ($paragraphs as $p) {
            $this->assertStringContainsString($p, $glued);
        }
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(300, mb_strlen($chunk['text']));
        }
    }

    /**
     * Между соседними чанками есть перекрытие: следующий начинается хвостом предыдущего.
     */
    public function test_overlap_between_chunks(): void
    {
        $paragraphs = [];
        foreach (range(1, 8) as $i) {
            $paragraphs[] = 'Параграф '.$i.' содержит уникальный текст для проверки перекрытия между соседними чанками.';
        }

        $chunks = (new Chunker(200, 40))->chunk([['text' => implode("\n\n", $paragraphs), 'meta' => []]]);

        $this->assertGreaterThan(1, count($chunks));
        for ($i = 1; $i < count($chunks); $i++) {
            $prevTail = mb_substr($chunks[$i - 1]['text'], -30);
            $this->assertStringContainsString(
                trim($prevTail),
                $chunks[$i]['text'],
                "Чанк {$i} должен начинаться с перекрытия хвоста предыдущего."
            );
        }
    }

    /**
     * Абзац длиннее лимита режется по предложениям, а не посимвольно
     * (без перекрытия — границы видны напрямую).
     */
    public function test_oversized_paragraph_split_by_sentences(): void
    {
        $sentence = 'Предложение о правилах внутреннего распорядка компании в рабочее время.';
        $longParagraph = implode(' ', array_fill(0, 12, $sentence));

        $chunks = (new Chunker(150, 0))->chunk([['text' => $longParagraph, 'meta' => []]]);

        $this->assertGreaterThan(1, count($chunks));
        foreach ($chunks as $chunk) {
            foreach (explode("\n\n", $chunk['text']) as $piece) {
                $this->assertStringStartsWith('Предложение', $piece, 'Границы чанков должны попадать на границы предложений.');
            }
            $this->assertLessThanOrEqual(150, mb_strlen($chunk['text']));
        }
    }

    /**
     * Мега-слово без пробелов длиннее лимита режется жёстко по длине.
     */
    public function test_giant_word_hard_split(): void
    {
        $giant = str_repeat('а', 500);

        $chunks = (new Chunker(120, 20))->chunk([['text' => $giant, 'meta' => []]]);

        $this->assertCount(5, $chunks);
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(120, mb_strlen($chunk['text']));
        }
    }

    /**
     * Мета страниц агрегируется: чанк, собранный из двух страниц, несёт обе.
     */
    public function test_pages_meta_aggregated(): void
    {
        $pageText = implode("\n\n", array_fill(0, 4, 'Текст страницы с содержанием регламента и правилами.'));

        $chunks = (new Chunker(180, 30))->chunk([
            ['text' => $pageText, 'meta' => ['page' => 1]],
            ['text' => $pageText, 'meta' => ['page' => 2]],
        ]);

        $this->assertGreaterThan(1, count($chunks));
        $allPages = [];
        foreach ($chunks as $chunk) {
            $allPages = array_merge($allPages, $chunk['meta']['pages'] ?? []);
        }
        $this->assertContains(1, $allPages);
        $this->assertContains(2, $allPages);
    }

    /**
     * Пустые секции не дают пустых чанков.
     */
    public function test_empty_sections_give_no_chunks(): void
    {
        $this->assertSame([], (new Chunker(500, 50))->chunk([
            ['text' => "   \n\n  \t ", 'meta' => ['page' => 1]],
        ]));
    }

    /**
     * Пробелы и лишние переводы строк нормализуются до парсинга.
     */
    public function test_whitespace_normalized(): void
    {
        $chunks = (new Chunker(500, 50))->chunk([
            ['text' => "Строка  с    двойными   пробелами\r\nи Windows-переносом.", 'meta' => []],
        ]);

        $this->assertSame("Строка с двойными пробелами\nи Windows-переносом.", $chunks[0]['text']);
    }
}
