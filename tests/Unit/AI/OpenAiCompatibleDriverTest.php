<?php

namespace Tests\Unit\AI;

use App\AI\Drivers\OpenAiCompatibleDriver;
use App\AI\Exceptions\EmbeddingException;
use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Тесты OpenAI-совместимого драйвера: транспорт через Http-fake,
 * структура запросов, сортировка векторов по index, ошибки, dimension().
 */
final class OpenAiCompatibleDriverTest extends TestCase
{
    private const BASE_URL = 'https://api.example.com/v1';

    /**
     * Конфиг подключения драйвера с переопределениями.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function config(array $overrides = []): array
    {
        return array_merge([
            'driver' => 'openai-compatible',
            'api_key' => 'test-api-key',
            'base_url' => self::BASE_URL,
            'model' => 'gpt-4o-mini',
        ], $overrides);
    }

    /**
     * Успешный chat: URL содержит base_url, заголовок Authorization: Bearer,
     * system первым сообщением, max_tokens отсутствует при null.
     */
    public function test_chat_success_sends_expected_payload(): void
    {
        Http::fake([
            self::BASE_URL.'/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['role' => 'assistant', 'content' => 'Ответ по документу']],
                ],
                'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120],
            ]),
        ]);

        $driver = new OpenAiCompatibleDriver($this->config());

        $response = $driver->chat(new LlmRequest(
            system: 'Ты ассистент базы знаний.',
            messages: [['role' => 'user', 'content' => 'Вопрос']],
        ));

        self::assertSame('Ответ по документу', $response->content);
        self::assertSame(100, $response->promptTokens);
        self::assertSame(20, $response->completionTokens);
        self::assertSame(120, $response->totalTokens);

        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), self::BASE_URL.'/chat/completions')
                && $request->hasHeader('Authorization', 'Bearer test-api-key')
                && $request['model'] === 'gpt-4o-mini'
                && $request['temperature'] === 0.1
                && $request['messages'] === [
                    ['role' => 'system', 'content' => 'Ты ассистент базы знаний.'],
                    ['role' => 'user', 'content' => 'Вопрос'],
                ]
                && ! array_key_exists('max_tokens', $request->data());
        });
    }

    /**
     * При заданном maxTokens параметр max_tokens уходит в теле запроса.
     */
    public function test_chat_sends_max_tokens_when_set(): void
    {
        Http::fake([
            self::BASE_URL.'/chat/completions' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Короткий ответ']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2, 'total_tokens' => 12],
            ]),
        ]);

        $driver = new OpenAiCompatibleDriver($this->config());

        $response = $driver->chat(new LlmRequest(
            system: 'Система',
            messages: [['role' => 'user', 'content' => 'Вопрос']],
            temperature: 0.1,
            maxTokens: 512,
        ));

        self::assertSame('Короткий ответ', $response->content);
        Http::assertSent(fn ($request) => $request['max_tokens'] === 512);
    }

    /**
     * Не-2xx ответ API → LlmException со статусом и фрагментом тела.
     */
    public function test_chat_non_200_throws_llm_exception(): void
    {
        Http::fake([
            self::BASE_URL.'/chat/completions' => Http::response(
                ['error' => ['message' => 'quota exceeded']],
                429,
            ),
        ]);

        $driver = new OpenAiCompatibleDriver($this->config());

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('quota exceeded');

        $driver->chat(new LlmRequest('Система', [['role' => 'user', 'content' => 'Вопрос']]));
    }

    /**
     * Успешный embed: векторы возвращаются в порядке входа,
     * даже если API прислал data в перемешанном порядке index.
     */
    public function test_embed_returns_vectors_in_input_order(): void
    {
        Http::fake([
            self::BASE_URL.'/embeddings' => Http::response([
                'data' => [
                    ['index' => 2, 'embedding' => [0.3, 0.33, 0.333]],
                    ['index' => 0, 'embedding' => [0.1, 0.11, 0.111]],
                    ['index' => 1, 'embedding' => [0.2, 0.22, 0.222]],
                ],
                'usage' => ['prompt_tokens' => 9, 'total_tokens' => 9],
            ]),
        ]);

        $driver = new OpenAiCompatibleDriver($this->config(['model' => 'text-embedding-3-small']));

        $vectors = $driver->embed(['текст-0', 'текст-1', 'текст-2']);

        self::assertSame([
            [0.1, 0.11, 0.111],
            [0.2, 0.22, 0.222],
            [0.3, 0.33, 0.333],
        ], $vectors);

        Http::assertSent(function ($request) {
            return str_starts_with($request->url(), self::BASE_URL.'/embeddings')
                && $request->hasHeader('Authorization', 'Bearer test-api-key')
                && $request['model'] === 'text-embedding-3-small'
                && $request['input'] === ['текст-0', 'текст-1', 'текст-2'];
        });
    }

    /**
     * Пустой data в ответе embeddings → EmbeddingException.
     */
    public function test_embed_empty_data_throws_embedding_exception(): void
    {
        Http::fake([
            self::BASE_URL.'/embeddings' => Http::response(['data' => []]),
        ]);

        $driver = new OpenAiCompatibleDriver($this->config());

        $this->expectException(EmbeddingException::class);

        $driver->embed(['текст']);
    }

    /**
     * dimension() берётся из конфига без обращения к API.
     */
    public function test_dimension_from_config(): void
    {
        Http::fake();

        $driver = new OpenAiCompatibleDriver($this->config(['dimension' => 1536]));

        self::assertSame(1536, $driver->dimension());
        Http::assertNothingSent();
    }

    /**
     * Без 'dimension' в конфиге размерность берётся из последнего embed().
     */
    public function test_dimension_from_last_embed(): void
    {
        Http::fake([
            self::BASE_URL.'/embeddings' => Http::response([
                'data' => [['index' => 0, 'embedding' => [0.1, 0.2, 0.3, 0.4]]],
            ]),
        ]);

        $driver = new OpenAiCompatibleDriver($this->config());

        $driver->embed(['текст']);

        self::assertSame(4, $driver->dimension());
    }

    /**
     * Ни 'dimension' в конфиге, ни выполненного embed() → EmbeddingException.
     */
    public function test_dimension_unknown_throws_embedding_exception(): void
    {
        Http::fake();

        $driver = new OpenAiCompatibleDriver($this->config());

        $this->expectException(EmbeddingException::class);
        $this->expectExceptionMessage('укажите dimension в конфиге драйвера');

        $driver->dimension();
    }
}
