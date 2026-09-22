<?php

namespace App\Jobs;

use App\Services\Rag\ReindexService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Цикл переиндексации при смене эмбеддера: каждый прогон обрабатывает
 * порцию чанков (staging в meta) и перезапускает себя; прогон без
 * необработанных чанков выполняет атомарный свитч и завершает цикл.
 */
final class ReindexEmbeddingsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [15, 60, 300];

    public int $timeout = 600;

    /**
     * Обработать порцию; при остатке — перезапуск в конец очереди.
     */
    public function handle(ReindexService $reindex): void
    {
        $finished = $reindex->processBatch();

        if (! $finished) {
            self::dispatch();
        }
    }

    /**
     * Финальный сбой: статус failed с причиной, база остаётся на старом индексе.
     */
    public function failed(Throwable $e): void
    {
        app(ReindexService::class)->markFailed(mb_substr($e->getMessage(), 0, 500));
    }
}
