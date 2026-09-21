<?php

namespace App\Jobs;

use App\Services\Ingestion\IngestionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Эмбеддинг батча чанков (шаг 2 пайплайна). Прогон обрабатывает
 * rag.ingestion.embed_batch_size чанков и перезапускает себя, пока
 * остаются необработанные; по завершении переводит документ в ready.
 */
final class EmbedChunksJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var array<int, int> */
    public array $backoff = [15, 60, 300];

    public int $timeout = 300;

    public function __construct(
        public readonly int $documentId,
        public readonly int $version,
    ) {}

    /**
     * Эмбеддить один батч; при остатке — перезапуск в конец очереди.
     */
    public function handle(IngestionService $ingestion): void
    {
        $done = $ingestion->embedPending($this->documentId, $this->version);

        if (! $done) {
            self::dispatch($this->documentId, $this->version);
        }
    }

    /**
     * Финальный сбой: статус failed (только для своей версии документа).
     */
    public function failed(Throwable $e): void
    {
        app(IngestionService::class)->markFailed($this->documentId, $this->version, $e->getMessage());
    }
}
