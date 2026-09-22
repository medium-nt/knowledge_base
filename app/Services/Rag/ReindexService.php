<?php

namespace App\Services\Rag;

use App\AI\AiManager;
use App\Models\Chunk;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Pgvector\Vector;

/**
 * Переиндексация при смене эмбеддера без остановки чата.
 *
 * Новые векторы пишутся в staging (chunks.meta.embedding_new) — колонка
 * embedding не меняется, поиск продолжает работать по старому индексу.
 * Когда всё посчитано, один финальный прогон атомарно (в транзакции)
 * переносит векторы, включает новый конфиг и чистит staging.
 */
final class ReindexService
{
    public const STATE_KEY = 'ai.reindex';

    public function __construct(
        private readonly AiManager $ai,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * Текущее состояние: {status: idle|running|done|failed, total, done,
     * message?, started_at?, finished_at?, embedding?}.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        $state = $this->settings->get(self::STATE_KEY);

        return is_array($state) && $state !== [] ? $state : ['status' => 'idle'];
    }

    /**
     * Идёт ли переиндексация прямо сейчас (блокирует смену и загрузки).
     */
    public function isRunning(): bool
    {
        return ($this->state()['status'] ?? null) === 'running';
    }

    /**
     * Зафиксировать старт: объём работ (чанки с живым индексом) и
     * pending-конфиг нового эмбеддера.
     *
     * @param  array<string, mixed>  $embeddingConfig
     * @return array<string, mixed> стартовое состояние
     */
    public function start(array $embeddingConfig): array
    {
        $state = [
            'status' => 'running',
            'total' => Chunk::query()->whereNotNull('embedding')->count(),
            'done' => 0,
            'started_at' => now()->toIso8601String(),
            'embedding' => $embeddingConfig,
        ];
        $this->settings->set(self::STATE_KEY, $state);

        return $state;
    }

    /**
     * Обработать одну порцию чанков. Возвращает true, когда работа
     * завершена (порций больше нет — выполнен финальный свитч).
     */
    public function processBatch(): bool
    {
        $state = $this->state();
        if (($state['status'] ?? null) !== 'running') {
            return true;
        }

        $batch = $this->pendingBatch();
        if ($batch->isEmpty()) {
            $this->finish();

            return true;
        }

        $embedder = $this->ai->makeEmbedder((array) $state['embedding']);
        $vectors = $embedder->embed($batch->pluck('text')->all());

        if (count($vectors) !== $batch->count()) {
            throw new \RuntimeException(sprintf(
                'Драйвер эмбеддингов вернул %d векторов вместо %d.',
                count($vectors),
                $batch->count(),
            ));
        }

        foreach ($batch as $i => $chunk) {
            $meta = (array) $chunk->meta;
            $meta['embedding_new'] = $vectors[$i];
            $chunk->meta = $meta;
            $chunk->save();
        }

        $state['done'] = (int) $state['done'] + $batch->count();
        $this->settings->set(self::STATE_KEY, $state);

        return false;
    }

    /**
     * Атомарный финал (одна транзакция): перенос staged-векторов в живой
     * индекс, переключение активного эмбеддера, отметка done, чистка meta.
     */
    private function finish(): void
    {
        $state = $this->state();

        DB::transaction(function () use ($state): void {
            if (DB::connection()->getDriverName() === 'pgsql') {
                // Один UPDATE — живой индекс меняется разом для всех строк.
                DB::update(
                    "UPDATE chunks SET embedding = (meta->>'embedding_new')::vector,
                        meta = meta - 'embedding_new'
                     WHERE meta->>'embedding_new' IS NOT NULL",
                );
            } else {
                // Тестовый sqlite: тем же инвариантом, построчно.
                Chunk::query()
                    ->get()
                    ->each(function (Chunk $chunk): void {
                        $meta = (array) $chunk->meta;
                        if (($meta['embedding_new'] ?? null) === null) {
                            return;
                        }
                        $chunk->embedding = new Vector($meta['embedding_new']);
                        unset($meta['embedding_new']);
                        $chunk->meta = $meta;
                        $chunk->save();
                    });
            }

            $this->settings->set('ai.embedding', (array) $state['embedding']);
            $state['status'] = 'done';
            $state['finished_at'] = now()->toIso8601String();
            $this->settings->set(self::STATE_KEY, $state);
        });

        $this->ai->forgetCache();
    }

    /**
     * Сбой переиндексации: статус failed с причиной (старый индекс жив).
     */
    public function markFailed(string $message): void
    {
        $state = $this->state();
        $state['status'] = 'failed';
        $state['message'] = $message;
        $state['finished_at'] = now()->toIso8601String();
        $this->settings->set(self::STATE_KEY, $state);
    }

    /**
     * Порция необработанных чанков (без staged-вектора), старыми вперёд.
     */
    private function pendingBatch()
    {
        $batchSize = max(1, (int) config('rag.ingestion.embed_batch_size'));

        return Chunk::query()
            ->whereNotNull('embedding')
            ->whereNull('meta->embedding_new')
            ->orderBy('id')
            ->limit($batchSize)
            ->get();
    }
}
