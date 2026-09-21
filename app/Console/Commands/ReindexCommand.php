<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Services\Ingestion\IngestionService;
use Illuminate\Console\Command;

/**
 * Переиндексация документа: пересоздать чанки и эмбеддинги новой версией
 * (после правки настроек эмбеддингов или по запросу). Файл не меняется.
 */
class ReindexCommand extends Command
{
    protected $signature = 'rag:reindex {document : id документа}';

    protected $description = 'Переиндексировать документ (новая версия фрагментов)';

    /**
     * Запускает переиндексацию и сообщает новую версию.
     */
    public function handle(IngestionService $ingestion): int
    {
        $document = Document::find($this->argument('document'));
        if (! $document) {
            $this->error('Документ не найден: '.$this->argument('document'));

            return self::FAILURE;
        }

        $reindexed = $ingestion->reindex($document);
        $this->info("Документ #{$reindexed->id} «{$reindexed->original_name}» переиндексируется (версия {$reindexed->version}).");

        return self::SUCCESS;
    }
}
