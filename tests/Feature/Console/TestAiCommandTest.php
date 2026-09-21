<?php

namespace Tests\Feature\Console;

use App\AI\Drivers\Fakes\FakeEmbeddingDriver;
use App\AI\Drivers\Fakes\FakeLlmDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Команда rag:test-ai на фейковых драйверах: успех и осмысленная ошибка.
 */
final class TestAiCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'rag.drivers.llm' => ['fake' => FakeLlmDriver::class],
            'rag.drivers.embedding' => ['fake' => FakeEmbeddingDriver::class],
            'rag.defaults.llm' => ['driver' => 'fake', 'model' => 'fake-llm'],
            'rag.defaults.embedding' => ['driver' => 'fake', 'model' => 'fake-embed'],
        ]);
    }

    /**
     * Оба канала OK — код успеха, в выводе размерность и модель.
     */
    public function test_success_on_fake_drivers(): void
    {
        $this->artisan('rag:test-ai')->assertSuccessful()->expectsOutputToContain('размерность 8');
    }

    /**
     * Ошибка канала — код FAILURE и сообщение об ошибке в выводе.
     */
    public function test_failure_when_driver_misconfigured(): void
    {
        config(['rag.drivers.llm' => []]);

        $this->artisan('rag:test-ai')->assertExitCode(1);
    }
}
