<?php

namespace Tests\Unit\AI;

use App\AI\AiManager;
use App\AI\Drivers\Fakes\FakeEmbeddingDriver;
use App\AI\Drivers\Fakes\FakeLlmDriver;
use App\Contracts\EmbeddingDriver;
use App\Contracts\LlmDriver;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Фабрика драйверов: резолв по settings поверх config, кэш инстансов, ошибки.
 */
final class AiManagerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'rag.drivers.llm' => ['fake' => FakeLlmDriver::class],
            'rag.drivers.embedding' => ['fake' => FakeEmbeddingDriver::class],
            'rag.defaults.llm' => ['driver' => 'fake'],
            'rag.defaults.embedding' => ['driver' => 'fake'],
        ]);
    }

    /**
     * Без settings активен дефолтный драйвер из конфига.
     */
    public function test_resolves_default_driver(): void
    {
        $manager = app(AiManager::class);

        $this->assertInstanceOf(LlmDriver::class, $manager->llm());
        $this->assertInstanceOf(EmbeddingDriver::class, $manager->embedder());
    }

    /**
     * Настройки ai.llm перекрывают дефолт: переключение драйвера без правки конфига.
     */
    public function test_settings_override_defaults(): void
    {
        app(SettingsRepository::class)->set('ai.llm', ['driver' => 'fake', 'model' => 'test-model']);

        $manager = app(AiManager::class);

        $this->assertSame('test-model', $manager->configFor('llm')['model']);
    }

    /**
     * configFor мержит defaults и settings: недостающие ключи берутся из дефолтов.
     */
    public function test_config_merges_defaults_and_settings(): void
    {
        config(['rag.defaults.llm' => ['driver' => 'fake', 'api_key' => 'default-key']]);

        app(SettingsRepository::class)->set('ai.llm', ['driver' => 'fake', 'api_key' => 'override-key']);

        $config = app(AiManager::class)->configFor('llm');

        $this->assertSame('override-key', $config['api_key']);
    }

    /**
     * Инстанс драйвера кэшируется в памяти: тот же объект до forgetCache.
     */
    public function test_instance_cached_until_forget(): void
    {
        $manager = app(AiManager::class);

        $first = $manager->llm();
        $second = $manager->llm();
        $this->assertSame($first, $second);

        $manager->forgetCache();
        $this->assertNotSame($first, $manager->llm());
    }

    /**
     * Неизвестный драйвер — понятное исключение.
     */
    public function test_unknown_driver_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(AiManager::class)->llm('nope');
    }

    /**
     * Отсутствие активного драйвера — понятное исключение.
     */
    public function test_missing_driver_throws(): void
    {
        config(['rag.defaults.llm' => []]);

        $this->expectException(\InvalidArgumentException::class);

        app(AiManager::class)->llm();
    }

    /**
     * Канал embedding не отдаёт LLM-only драйвер и наоборот.
     */
    public function test_kind_mismatch_throws(): void
    {
        config(['rag.drivers.embedding' => ['llm-only' => FakeLlmDriver::class]]);

        $this->expectException(\InvalidArgumentException::class);

        app(AiManager::class)->embedder('llm-only');
    }
}
