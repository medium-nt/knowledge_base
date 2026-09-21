<?php

namespace App\Jobs;

use App\Services\Ingestion\IngestionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Парсинг и чанкование документа (шаг 1 пайплайна). Version-guard: джоба
 * устаревшей версии (документ уже заменён) молча выходит. Сбой после
 * исчерпания попыток фиксирует статус failed через markFailed.
 */
final class ParseDocumentJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public int $timeout = 300;

    public function __construct(
        public readonly int $documentId,
        public readonly int $version,
    ) {}

    /**
     * Выполнить шаг парсинга.
     */
    public function handle(IngestionService $ingestion): void
    {
        $ingestion->processParsing($this->documentId, $this->version);
    }

    /**
     * Финальный сбой: статус failed (только для своей версии документа).
     */
    public function failed(Throwable $e): void
    {
        app(IngestionService::class)->markFailed($this->documentId, $this->version, $e->getMessage());
    }
}
