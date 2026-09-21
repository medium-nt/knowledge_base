<?php

namespace App\Console\Commands;

use App\Models\Collection;
use App\Services\Ingestion\IngestionException;
use App\Services\Ingestion\IngestionService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Загрузка документов в базу знаний из CLI: сохранить файлы, запустить
 * пайплайн индексации (по умолчанию через очередь; --sync — в текущем
 * процессе, удобно без воркера). Основа будущей загрузки из админки.
 */
class IngestCommand extends Command
{
    protected $signature = 'rag:ingest
        {collection : slug или id базы знаний}
        {file* : пути к файлам (pdf, docx, md, txt, html)}
        {--sync : выполнить пайплайн синхронно, без очереди}';

    protected $description = 'Загрузить документы в базу знаний и запустить индексацию';

    /**
     * Загружает файлы по очереди, ошибки одного не останавливают остальные.
     */
    public function handle(IngestionService $ingestion): int
    {
        if ($this->option('sync')) {
            config(['queue.default' => 'sync']);
        }

        $collection = Collection::findByIdentifier((string) $this->argument('collection'));
        if (! $collection) {
            $this->error('База знаний не найдена: '.$this->argument('collection'));

            return self::FAILURE;
        }

        $rows = [];
        $failed = 0;
        foreach ((array) $this->argument('file') as $file) {
            $path = realpath($file) ?: $file;
            $name = basename($file);

            try {
                $document = $ingestion->addFile($collection, $path, $name)->refresh();
                $rows[] = [$name, $document->id, $document->status];
            } catch (IngestionException $e) {
                $failed++;
                $rows[] = [$name, '—', $e->getMessage()];
            } catch (Throwable $e) {
                $failed++;
                $rows[] = [$name, '—', mb_substr($e->getMessage(), 0, 120)];
            }
        }

        $this->table(['Файл', 'Документ', 'Статус'], $rows);

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
