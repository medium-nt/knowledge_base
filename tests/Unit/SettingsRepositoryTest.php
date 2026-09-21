<?php

namespace Tests\Unit;

use App\Models\Setting;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Настройки в БД: get/set/forget, json-значения, кэш сбрасывается при записи.
 */
final class SettingsRepositoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Незаданный ключ возвращает дефолт.
     */
    public function test_get_returns_default(): void
    {
        $repo = app(SettingsRepository::class);

        $this->assertNull($repo->get('missing'));
        $this->assertSame('fallback', $repo->get('missing', 'fallback'));
    }

    /**
     * set → get туда-обратно, значения любой json-структуры.
     */
    public function test_set_get_round_trip(): void
    {
        $repo = app(SettingsRepository::class);

        $repo->set('ai.llm', ['driver' => 'gigachat', 'model' => 'GigaChat']);
        $repo->set('number', 42);

        $this->assertSame(['driver' => 'gigachat', 'model' => 'GigaChat'], $repo->get('ai.llm'));
        $this->assertSame(42, $repo->get('number'));
    }

    /**
     * Повторный set по тому же ключу — upsert, не дубль строк.
     */
    public function test_set_is_upsert(): void
    {
        $repo = app(SettingsRepository::class);

        $repo->set('ai.llm', ['driver' => 'gigachat']);
        $repo->set('ai.llm', ['driver' => 'openai-compatible']);

        $this->assertSame(['driver' => 'openai-compatible'], $repo->get('ai.llm'));
        $this->assertSame(1, Setting::query()->where('key', 'ai.llm')->count());
    }

    /**
     * Кэш чтения сбрасывается записью: новое значение видно сразу.
     */
    public function test_cache_flushed_on_set(): void
    {
        $repo = app(SettingsRepository::class);

        $repo->set('key', 'v1');
        $this->assertSame('v1', $repo->get('key'));

        $repo->set('key', 'v2');
        $this->assertSame('v2', $repo->get('key'));
    }

    /**
     * forget удаляет настройку и кэш.
     */
    public function test_forget_removes_key(): void
    {
        $repo = app(SettingsRepository::class);

        $repo->set('key', 'value');
        $repo->forget('key');

        $this->assertNull($repo->get('key'));
    }
}
