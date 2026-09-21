<?php

namespace Tests\Unit\AI;

use App\AI\Drivers\AnthropicDriver;
use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Тесты Anthropic-драйвера: транспорт через Http-fake, заголовки Messages API,
 * склейка text-блоков, дефолт max_tokens, маппинг usage, ошибки.
 */
final class AnthropicDriverTest extends TestCase
{
    /**
     * Успешный chat: несколько text-блоков склеиваются через "\n",
     * usage маппится (input/output_tokens, totalTokens — сумма),
     * заголовки x-api-key и anthropic-version на месте.
     */
    public function test_chat_joins_text_blocks_and_maps_usage(): void
    {
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'content' => [
                    ['type' => 'text', 'text' => 'Первая часть'],
                    ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'search'],
                    ['type' => 'text', 'text' => 'Вторая часть'],
                ],
                'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
            ]),
        ]);

        $driver = new AnthropicDriver([
            'driver' => 'anthropic',
            'api_key' => 'sk-ant-test',
            'model' => 'claude-sonnet-4-5',
        ]);

        $response = $driver->chat(new LlmRequest(
            system: 'Системный промпт',
            messages: [['role' => 'user', 'content' => 'Вопрос']],
        ));

        self::assertSame("Первая часть\nВторая часть", $response->content);
        self::assertSame(100, $response->promptTokens);
        self::assertSame(50, $response->completionTokens);
        self::assertSame(150, $response->totalTokens);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('x-api-key', 'sk-ant-test')
                && $request->hasHeader('anthropic-version', (string) config('rag.anthropic.version'))
                && $request->hasHeader('Content-Type', 'application/json')
                && $request['model'] === 'claude-sonnet-4-5'
                && $request['system'] === 'Системный промпт'
                && $request['messages'] === [['role' => 'user', 'content' => 'Вопрос']]
                && $request['temperature'] === 0.1;
        });
    }

    /**
     * При maxTokens = null в тело уходит обязательный max_tokens = 1024.
     */
    public function test_chat_uses_default_max_tokens(): void
    {
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'content' => [['type' => 'text', 'text' => 'Ответ']],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ]),
        ]);

        $driver = new AnthropicDriver([
            'driver' => 'anthropic',
            'api_key' => 'sk-ant-test',
            'model' => 'claude-sonnet-4-5',
        ]);

        $driver->chat(new LlmRequest(
            system: 'Система',
            messages: [['role' => 'user', 'content' => 'Вопрос']],
            temperature: 0.1,
            maxTokens: null,
        ));

        Http::assertSent(fn ($request) => $request['max_tokens'] === 1024);
    }

    /**
     * Явно заданный maxTokens уходит в тело как есть.
     */
    public function test_chat_sends_explicit_max_tokens(): void
    {
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([
                'content' => [['type' => 'text', 'text' => 'Ответ']],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ]),
        ]);

        $driver = new AnthropicDriver([
            'driver' => 'anthropic',
            'api_key' => 'sk-ant-test',
            'model' => 'claude-sonnet-4-5',
        ]);

        $driver->chat(new LlmRequest(
            system: 'Система',
            messages: [['role' => 'user', 'content' => 'Вопрос']],
            temperature: 0.1,
            maxTokens: 777,
        ));

        Http::assertSent(fn ($request) => $request['max_tokens'] === 777);
    }

    /**
     * Не-2xx ответ API → LlmException со статусом и фрагментом тела.
     */
    public function test_chat_non_200_throws_llm_exception(): void
    {
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response(
                ['error' => ['message' => 'invalid x-api-key']],
                401,
            ),
        ]);

        $driver = new AnthropicDriver([
            'driver' => 'anthropic',
            'api_key' => 'sk-ant-test',
            'model' => 'claude-sonnet-4-5',
        ]);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('invalid x-api-key');

        $driver->chat(new LlmRequest('Система', [['role' => 'user', 'content' => 'Вопрос']]));
    }
}
