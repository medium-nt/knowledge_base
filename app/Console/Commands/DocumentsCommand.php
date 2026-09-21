<?php

namespace App\Console\Commands;

use App\Models\Collection;
use App\Models\Document;
use Illuminate\Console\Command;

/**
 * Список документов баз знаний со статусами индексации — кураторский
 * контроль пайплайна из CLI (основа таблицы документов в админке).
 */
class DocumentsCommand extends Command
{
    protected $signature = 'rag:documents {collection? : slug или id базы знаний}';

    protected $description = 'Показать документы и статусы индексации';

    /**
     * Таблица документов опционально по одной базе.
     */
    public function handle(): int
    {
        $identifier = $this->argument('collection');
        if ($identifier !== null && ! Collection::findByIdentifier((string) $identifier)) {
            $this->error('База знаний не найдена: '.$identifier);

            return self::FAILURE;
        }

        $documents = Document::query()
            ->with('collection')
            ->withCount('chunks')
            ->when($identifier !== null, fn ($query) => $query->where(
                'collection_id',
                Collection::findByIdentifier((string) $identifier)?->id
            ))
            ->orderBy('id')
            ->get();

        if ($documents->isEmpty()) {
            $this->info('Документов нет.');

            return self::SUCCESS;
        }

        $this->table(
            ['Id', 'База', 'Файл', 'Статус', 'Версия', 'Фрагментов', 'Ошибка'],
            $documents->map(fn (Document $document) => [
                $document->id,
                $document->collection?->name ?? '—',
                $document->original_name,
                $document->status,
                $document->version,
                $document->chunks_count,
                mb_substr((string) $document->error, 0, 60) ?: '—',
            ])->all()
        );

        return self::SUCCESS;
    }
}
