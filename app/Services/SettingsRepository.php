<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Настройки приложения в БД (key → json) с кэшем. Здесь живут ИИ-подключения
 * (ai.llm, ai.embedding), чтобы провайдера меняли из админки без правки .env.
 */
class SettingsRepository
{
    private const CACHE_PREFIX = 'rag.settings.';

    /**
     * Значение настройки по ключу; дефолт, если не задана.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return Cache::rememberForever(self::CACHE_PREFIX.$key, function () use ($key, $default) {
            $row = Setting::query()->where('key', $key)->first();

            return $row?->value ?? $default;
        });
    }

    /**
     * Upsert настройки и сброс кэша ключа.
     */
    public function set(string $key, mixed $value): void
    {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );

        $this->flush($key);
    }

    /**
     * Удаление настройки и сброс кэша ключа.
     */
    public function forget(string $key): void
    {
        Setting::query()->where('key', $key)->delete();

        $this->flush($key);
    }

    /**
     * Сброс кэша одного ключа.
     */
    private function flush(string $key): void
    {
        Cache::forget(self::CACHE_PREFIX.$key);
    }
}
