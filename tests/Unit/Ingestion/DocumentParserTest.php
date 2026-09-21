<?php

namespace Tests\Unit\Ingestion;

use App\Services\Ingestion\DocumentParser;
use App\Services\Ingestion\IngestionException;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\TestCase;

/**
 * Извлечение текста из поддерживаемых форматов: pdf (по страницам),
 * docx (по секциям, с таблицами), txt/md, html (без script/style).
 */
final class DocumentParserTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../../fixtures';

    /**
     * txt: содержимое возвращается как есть.
     */
    public function test_parse_txt(): void
    {
        $path = self::tempFile('txt', "Первый абзац текста.\n\nВторой абзац текста.");

        $sections = (new DocumentParser)->parse($path);

        $this->assertCount(1, $sections);
        $this->assertSame("Первый абзац текста.\n\nВторой абзац текста.", $sections[0]['text']);
        $this->assertSame([], $sections[0]['meta']);
    }

    /**
     * md: markdown-разметка сохраняется (сырой текст).
     */
    public function test_parse_md_keeps_markup(): void
    {
        $path = self::tempFile('md', "# Заголовок\n\nТекст с **жирным**.");

        $sections = (new DocumentParser)->parse($path);

        $this->assertSame("# Заголовок\n\nТекст с **жирным**.", $sections[0]['text']);
    }

    /**
     * html: теги убраны, сущности декодированы, script/style вырезаны,
     * блочные теги дают разделение абзацев.
     */
    public function test_parse_html_strips_tags(): void
    {
        $html = <<<'HTML'
            <html><head><title>Регламент</title><style>body{color:red}</style></head>
            <body><h1>Регламент отпусков</h1><p>Отпуск 28 дней &mdash; по графику.</p>
            <script>alert('x')</script><div>Вторая часть регламента.</div></body></html>
            HTML;
        $path = self::tempFile('html', $html);

        $sections = (new DocumentParser)->parse($path);

        $text = $sections[0]['text'];
        $this->assertStringContainsString('Регламент отпусков', $text);
        $this->assertStringContainsString('Отпуск 28 дней — по графику.', $text);
        $this->assertStringContainsString('Вторая часть регламента.', $text);
        $this->assertStringNotContainsString('alert', $text);
        $this->assertStringNotContainsString('color:red', $text);
        $this->assertStringNotContainsString('<', $text);
    }

    /**
     * docx: текст секций и таблиц извлекается, мета содержит номер секции.
     */
    public function test_parse_docx(): void
    {
        $path = self::tempFile('docx', '');
        $word = new PhpWord;
        $section = $word->addSection();
        $section->addText('Регламент работы с обращениями клиентов.');
        $section->addText('Срок ответа — три рабочих дня.');
        $table = $section->addTable();
        $row = $table->addRow();
        $row->addCell()->addText('Приоритет');
        $row->addCell()->addText('Высокий');
        IOFactory::createWriter($word, 'Word2007')->save($path);

        $sections = (new DocumentParser)->parse($path);

        $this->assertCount(1, $sections);
        $this->assertSame(['section' => 1], $sections[0]['meta']);
        $this->assertStringContainsString('Регламент работы с обращениями клиентов.', $sections[0]['text']);
        $this->assertStringContainsString('Срок ответа — три рабочих дня.', $sections[0]['text']);
        $this->assertStringContainsString('Приоритет', $sections[0]['text']);
        $this->assertStringContainsString('Высокий', $sections[0]['text']);
    }

    /**
     * pdf: по секции на страницу с мета page.
     */
    public function test_parse_pdf_pages(): void
    {
        $sections = (new DocumentParser)->parse(self::FIXTURES.'/sample.pdf');

        $this->assertCount(2, $sections);
        $this->assertSame(['page' => 1], $sections[0]['meta']);
        $this->assertStringContainsString('Knowledge base ingestion test document.', $sections[0]['text']);
        $this->assertSame(['page' => 2], $sections[1]['meta']);
        $this->assertStringContainsString('Second page of the sample document.', $sections[1]['text']);
    }

    /**
     * pdf с битой структурой: smalot кидает и PHP-warning (Laravel поднимает
     * его в исключение), и сырые исключения — снаружи должно быть только
     * понятное IngestionException, воркер не падает.
     */
    public function test_parse_broken_pdf_wraps_into_ingestion_exception(): void
    {
        $this->expectException(IngestionException::class);
        $this->expectExceptionMessage('Не удалось разобрать PDF');

        (new DocumentParser)->parse(self::FIXTURES.'/broken_xref.pdf');
    }

    /**
     * Неподдерживаемое расширение — понятное исключение.
     */
    public function test_unsupported_extension_throws(): void
    {
        $path = self::tempFile('xlsx', 'data');

        $this->expectException(IngestionException::class);
        $this->expectExceptionMessage('не поддерживается');

        (new DocumentParser)->parse($path);
    }

    /**
     * Отсутствующий файл — понятное исключение.
     */
    public function test_missing_file_throws(): void
    {
        $this->expectException(IngestionException::class);
        $this->expectExceptionMessage('не найден');

        (new DocumentParser)->parse(self::FIXTURES.'/no-such-file.pdf');
    }

    /**
     * Временный файл с содержимым.
     */
    private static function tempFile(string $ext, string $content): string
    {
        $path = sys_get_temp_dir().'/kb-parser-test-'.uniqid().'.'.$ext;
        file_put_contents($path, $content);

        return $path;
    }
}
