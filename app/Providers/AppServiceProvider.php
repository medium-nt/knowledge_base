<?php

namespace App\Providers;

use App\AI\AiManager;
use App\Services\Ingestion\Chunker;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Pgvector\Laravel\Schema;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Синглтоны: AiManager кэширует инстансы драйверов в памяти,
        // SettingsRepository кэширует значения настроек.
        $this->app->singleton(AiManager::class);
        $this->app->singleton(SettingsRepository::class);

        // Размеры чанков фиксируются в синглтон, чтобы Chunker оставался
        // чистым юнит-классом без обращения к config().
        $this->app->singleton(Chunker::class, function () {
            return new Chunker(
                (int) config('rag.chunk.max_chars'),
                (int) config('rag.chunk.overlap_chars'),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Макросы vector()/halfvec() для Blueprint. Провайдер пакета отключён
        // (dont-discover), чтобы его миграция CREATE EXTENSION не падала на sqlite в тестах:
        // расширение создаёт наш гвардированный 2026_09_21_100001.
        Schema::register();

        // @role('admin', 'curator') в Blade — показ ссылок и панелей по роли.
        Blade::if('role', function (string ...$roles): bool {
            $user = auth()->user();

            return $user !== null && in_array($user->role, $roles, true);
        });
    }
}
