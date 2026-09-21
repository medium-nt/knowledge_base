<?php

namespace App\Services\Ingestion;

use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;

/**
 * Извлечение текста из загруженных документов: pdf (по страницам),
 * docx (по секциям, включая таблицы), txt/md (как есть), html (без
 * script/style, с декодированием сущностей и разделением блоков).
 *
 * @psalm-type ParserSection = array{text: string, meta: array}
 */
final class DocumentParser
{
    /** Поддерживаемые расширения файлов загрузки. */
    public const SUPPORTED_EXTENSIONS = ['pdf', 'docx', 'md', 'txt', 'html', 'htm'];

    /**
     * Файл → секции текста с мета (страница/секция) для чанкера.
     *
     * @return list<ParserSection>
     */
    public function parse(string $absolutePath): array
    {
        if (! is_file($absolutePath)) {
            throw new IngestionException("Файл не найден: {$absolutePath}");
        }

        $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));

        return match ($extension) {
            'pdf' => $this->parsePdf($absolutePath),
            'docx' => $this->parseDocx($absolutePath),
            'md', 'txt' => [['text' => (string) file_get_contents($absolutePath), 'meta' => []]],
            'html', 'htm' => $this->parseHtml($absolutePath),
            default => throw new IngestionException(
                "Формат .{$extension} не поддерживается (доступно: ".implode(', ', self::SUPPORTED_EXTENSIONS).').'
            ),
        };
    }

    /**
     * PDF: страница = секция (мета page для ссылки на источник).
     *
     * smalot/pdfparser на PDF с битым xref (смещения в никуда) кидает
     * PHP-warning «Undefined array key», восстанавливая текст по объектам;
     * Laravel превращает warning в исключение, поэтому на время парсинга
     * подавляем warnings — реальный отказ парсинга всё равно бросится.
     *
     * @return list<ParserSection>
     */
    private function parsePdf(string $path): array
    {
        $sections = [];
        $level = error_reporting(E_ERROR | E_PARSE);
        try {
            $pages = (new PdfParser)->parseFile($path)->getPages();
            foreach ($pages as $i => $page) {
                $text = $page->getText();
                if (trim($text) !== '') {
                    $sections[] = ['text' => $text, 'meta' => ['page' => $i + 1]];
                }
            }
        } catch (Throwable $e) {
            throw new IngestionException('Не удалось разобрать PDF: '.mb_substr($e->getMessage(), 0, 200));
        } finally {
            error_reporting($level);
        }

        return $sections;
    }

    /**
     * DOCX: секция = секция (мета section), таблицы обходятся по ячейкам.
     *
     * @return list<ParserSection>
     */
    private function parseDocx(string $path): array
    {
        $sections = [];
        foreach (IOFactory::load($path, 'Word2007')->getSections() as $i => $section) {
            $text = $this->textFromElements($section->getElements());
            if (trim($text) !== '') {
                $sections[] = ['text' => $text, 'meta' => ['section' => $i + 1]];
            }
        }

        return $sections;
    }

    /**
     * Рекурсивный обход элементов phpword: текстовые элементы, прогоны и таблицы.
     *
     * @param  list<object>  $elements
     */
    private function textFromElements(array $elements): string
    {
        $parts = [];
        foreach ($elements as $element) {
            if ($element instanceof TextRun) {
                $parts[] = $this->textFromElements($element->getElements());
            } elseif ($element instanceof Table) {
                foreach ($element->getRows() as $row) {
                    foreach ($row->getCells() as $cell) {
                        $parts[] = $this->textFromElements($cell->getElements());
                    }
                }
            } elseif (method_exists($element, 'getText')) {
                $parts[] = (string) $element->getText();
            }
        }

        return implode("\n\n", array_filter(array_map(trim(...), $parts), static fn (string $p): bool => $p !== ''));
    }

    /**
     * HTML: вырезаем script/style, блочные теги дают абзацный разделитель,
     * остальное — strip_tags + декодирование сущностей.
     *
     * @return list<ParserSection>
     */
    private function parseHtml(string $path): array
    {
        $html = (string) file_get_contents($path);
        $html = (string) preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $html);
        $html = (string) preg_replace('~<(br|/p|/div|/h[1-6]|/li|/tr)\b[^>]*>~i', "\n\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return [['text' => $text, 'meta' => []]];
    }
}
