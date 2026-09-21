<?php

namespace App\AI;

use App\Contracts\EmbeddingDriver;
use App\Contracts\LlmDriver;
use App\Services\SettingsRepository;
use InvalidArgumentException;

/**
 * Фабрика ИИ-драйверов. Активная конфигурация берётся из settings (ai.llm / ai.embedding,
 * меняется из админки) поверх дефолтов config/rag.php. Инстансы драйверов кэшируются
 * в памяти до forgetCache() — вызывается при смене настроек.
 */
class AiManager
{
    /** @var array<string, object> кэш инстансов по ключу "<kind>.<driver>" */
    private array $resolved = [];

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * Активный (или явно указанный) драйвер генерации.
     */
    public function llm(?string $driver = null): LlmDriver
    {
        $instance = $this->resolve('llm', $driver);

        if (! $instance instanceof LlmDriver) {
            throw new InvalidArgumentException("Драйвер [{$driver}] не является LLM-драйвером.");
        }

        return $instance;
    }

    /**
     * Активный (или явно указанный) драйвер эмбеддингов.
     */
    public function embedder(?string $driver = null): EmbeddingDriver
    {
        $instance = $this->resolve('embedding', $driver);

        if (! $instance instanceof EmbeddingDriver) {
            throw new InvalidArgumentException("Драйвер [{$driver}] не поддерживает эмбеддинги.");
        }

        return $instance;
    }

    /**
     * Итоговая конфигурация канала (llm|embedding): settings поверх дефолтов конфига.
     * Ключи: driver, api_key, base_url, model (+ специфичные для драйвера).
     */
    public function configFor(string $kind): array
    {
        if (! in_array($kind, ['llm', 'embedding'], true)) {
            throw new InvalidArgumentException("Неизвестный канал [{$kind}].");
        }

        $defaults = (array) config("rag.defaults.{$kind}", []);
        $overrides = (array) $this->settings->get("ai.{$kind}", []);

        $merged = array_merge($defaults, $overrides);

        $driver = $merged['driver'] ?? null;
        if (is_string($driver) && $driver !== '') {
            $merged['driver'] = $driver;
        }

        return $merged;
    }

    /**
     * Сброс кэша инстансов — вызывать после смены настроек ИИ.
     */
    public function forgetCache(): void
    {
        $this->resolved = [];
    }

    /**
     * Резолв инстанса драйвера по kind + имени с кэшем в памяти.
     *
     * @param  "llm"|"embedding"  $kind
     */
    private function resolve(string $kind, ?string $driver): object
    {
        $config = $this->configFor($kind);
        $name = $driver ?? ($config['driver'] ?? null);

        if (! is_string($name) || $name === '') {
            throw new InvalidArgumentException("Активный драйвер для [{$kind}] не задан (settings ai.{$kind}.driver или config rag.defaults.{$kind}.driver).");
        }

        $class = (array) config("rag.drivers.{$kind}", []);
        $driverClass = $class[$name] ?? null;

        if (! is_string($driverClass) || ! class_exists($driverClass)) {
            throw new InvalidArgumentException("Неизвестный драйвер [{$name}] для канала [{$kind}].");
        }

        $cacheKey = $kind.'.'.$name;
        if (! isset($this->resolved[$cacheKey])) {
            $driverConfig = $name === ($config['driver'] ?? null) ? $config : array_merge($config, ['driver' => $name]);
            $this->resolved[$cacheKey] = app()->make($driverClass, ['config' => $driverConfig]);
        }

        return $this->resolved[$cacheKey];
    }
}
