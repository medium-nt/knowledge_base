<?php

namespace Tests\Concerns;

use App\AI\AiManager;
use App\Contracts\EmbeddingDriver;
use App\Services\SettingsRepository;
use ArrayObject;

/**
 * Подмена эмбеддера в контейнере: карта «текст → вектор» для предсказуемого
 * матчинга плюс лог вызовов embed() — проверка re-embed при правках.
 */
trait StubsEmbedding
{
    /** Лог текстов, отправленных в embed(). */
    protected ArrayObject $embedLog;

    /**
     * @param  array<string, list<float>>  $vectors  текст → вектор
     */
    protected function stubEmbedder(array $vectors = []): void
    {
        $this->embedLog = new ArrayObject;

        $this->app->instance(AiManager::class, new class($this->app->make(SettingsRepository::class), $vectors, $this->embedLog) extends AiManager
        {
            /** @param  array<string, list<float>> $vectors */
            public function __construct(SettingsRepository $settings, private readonly array $vectors, private readonly ArrayObject $log)
            {
                parent::__construct($settings);
            }

            public function embedder(?string $driver = null): EmbeddingDriver
            {
                return new class($this->vectors, $this->log) implements EmbeddingDriver
                {
                    /** @param  array<string, list<float>> $vectors */
                    public function __construct(private readonly array $vectors, private readonly ArrayObject $log) {}

                    public function embed(array $texts): array
                    {
                        $this->log[] = $texts;

                        return array_map(fn (string $t) => $this->vectors[$t] ?? [0.0, 0.0, 0.0, 0.0], $texts);
                    }

                    public function dimension(): int
                    {
                        return 4;
                    }
                };
            }
        });
    }

    /**
     * Плоский список текстов, прошедших через эмбеддер.
     *
     * @return list<string>
     */
    protected function embeddedTexts(): array
    {
        return array_merge(...$this->embedLog->getArrayCopy() ?: [[]]);
    }
}
