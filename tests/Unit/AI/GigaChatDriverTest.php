<?php

namespace Tests\Unit\AI;

use App\AI\Drivers\GigaChatDriver;
use App\AI\Exceptions\EmbeddingException;
use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Unit-тесты драйвера GigaChat: OAuth с кэшем токена, chat(), embed()
 * (батч = отдельный запрос на текст), обрезка входа, обработка ошибок.
 * Транспорт замокан Http::fake(), БД не используется.
 */
final class GigaChatDriverTest extends TestCase
{
    private const AUTH_URL = 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth';

    private const CHAT_URL = 'https://gigachat.devices.sberbank.ru/api/v1/chat/completions';

    private const EMBED_URL = 'https://gigachat.devices.sberbank.ru/api/v1/embeddings';

    /** Успешный ответ Chat Completions (OpenAI/GigaChat-формат). */
    private const CHAT_RESPONSE = [
        'choices' => [
            ['message' => ['role' => 'assistant', 'content' => 'Ответ по ОСАГО']],
        ],
        'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120],
    ];

    /** Регулярка UUID v4 (Str::uuid). */
    private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * OAuth: успех → токен получен и используется в chat().
     * Проверяются заголовки auth-запроса (Bearer auth_key, RqUID-UUID) и scope в теле.
     */
    public function test_oauth_success_token_used_in_chat(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response(['access_token' => 'test-token', 'expires_at' => 9999999999]),
            self::CHAT_URL => Http::response(self::CHAT_RESPONSE),
        ]);

        $response = $this->llmDriver()->chat($this->chatRequest());

        $this->assertSame('Ответ по ОСАГО', $response->content);
        $this->assertSame(100, $response->promptTokens);
        $this->assertSame(20, $response->completionTokens);
        $this->assertSame(120, $response->totalTokens);

        Http::assertSent(function (Request $request) {
            return $request->url() === self::AUTH_URL
                && $request->hasHeader('Authorization', 'Bearer test-auth-key')
                && preg_match(self::UUID_V4, implode(' ', (array) $request->header('RqUID'))) === 1
                && $request->hasHeader('Accept', 'application/json')
                && $request['scope'] === 'GIGACHAT_API_PERS';
        });

        Http::assertSent(function (Request $request) {
            return $request->url() === self::CHAT_URL
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && $request['model'] === 'GigaChat';
        });
    }

    /** OAuth: не-200 → LlmException. */
    public function test_oauth_non_200_throws_llm_exception(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response('unauthorized', 401),
        ]);

        $this->expectException(LlmException::class);

        $this->llmDriver()->chat($this->chatRequest());
    }

    /** OAuth: ответ без access_token → LlmException. */
    public function test_oauth_without_access_token_throws_llm_exception(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response(['error' => 'no token']),
        ]);

        $this->expectException(LlmException::class);

        $this->llmDriver()->chat($this->chatRequest());
    }

    /** Кэш токена: два подряд chat() → auth-эндпоинт вызван ровно один раз (1 auth + 2 chat). */
    public function test_token_is_requested_once_for_two_chats(): void
    {
        $authCalls = 0;

        Http::fake(function (Request $request) use (&$authCalls) {
            if ($request->url() === self::AUTH_URL) {
                $authCalls++;

                return Http::response(['access_token' => 'test-token']);
            }

            return Http::response(self::CHAT_RESPONSE);
        });

        $driver = $this->llmDriver();
        $driver->chat($this->chatRequest());
        $driver->chat($this->chatRequest());

        $this->assertSame(1, $authCalls);
        Http::assertSentCount(3);
    }

    /** chat(): system первым, история+вопрос последним user-сообщением, temperature из запроса. */
    public function test_chat_sends_correct_body(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response(['access_token' => 'test-token']),
            self::CHAT_URL => Http::response(self::CHAT_RESPONSE),
        ]);

        $this->llmDriver()->chat($this->chatRequest());

        Http::assertSent(function (Request $request) {
            if ($request->url() !== self::CHAT_URL) {
                return false;
            }

            $messages = $request['messages'];
            $last = end($messages);

            return $request['model'] === 'GigaChat'
                && $request['temperature'] === 0.1
                && $messages[0]['role'] === 'system'
                && $messages[0]['content'] === 'Ты консультант по ОСАГО'
                && $messages[1] === ['role' => 'user', 'content' => 'Предыдущий вопрос']
                && $last === ['role' => 'user', 'content' => 'Что такое КБМ?'];
        });
    }

    /** chat(): пустой content в ответе → LlmException. */
    public function test_chat_empty_content_throws_llm_exception(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response(['access_token' => 'test-token']),
            self::CHAT_URL => Http::response(['choices' => [['message' => ['content' => '']]]]),
        ]);

        $this->expectException(LlmException::class);

        $this->llmDriver()->chat($this->chatRequest());
    }

    /** embed(): батч из 2 текстов → 2 запроса к /embeddings, векторы в порядке входа. */
    public function test_embed_batch_makes_one_request_per_text_in_order(): void
    {
        $sentInputs = [];

        Http::fake(function (Request $request) use (&$sentInputs) {
            if ($request->url() === self::AUTH_URL) {
                return Http::response(['access_token' => 'test-token']);
            }

            $text = $request['input'][0];
            $sentInputs[] = $text;

            return Http::response(['data' => [['embedding' => [mb_strlen($text), 0.5]]]]);
        });

        $result = $this->embeddingDriver()->embed(['раз', 'два два']);

        $this->assertSame(['раз', 'два два'], $sentInputs);
        $this->assertSame([3, 0.5], $result[0]);
        $this->assertSame([7, 0.5], $result[1]);
        Http::assertSentCount(3);
    }

    /** embed(): не-200 → EmbeddingException. */
    public function test_embed_non_200_throws_embedding_exception(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response(['access_token' => 'test-token']),
            self::EMBED_URL => Http::response('server error', 500),
        ]);

        $this->expectException(EmbeddingException::class);

        $this->embeddingDriver()->embed(['текст']);
    }

    /** embed(): текст длиннее rag.embedding.max_chars обрезается в теле запроса. */
    public function test_embed_truncates_text_by_max_chars(): void
    {
        Http::fake([
            self::AUTH_URL => Http::response(['access_token' => 'test-token']),
            self::EMBED_URL => Http::response(['data' => [['embedding' => [0.1, 0.2]]]]),
        ]);

        $this->embeddingDriver()->embed([str_repeat('х', 2000)]);

        Http::assertSent(function (Request $request) {
            return $request->url() === self::EMBED_URL
                && $request['model'] === 'Embeddings'
                && mb_strlen($request['input'][0]) === (int) config('rag.embedding.max_chars');
        });
    }

    /** dimension(): из конфига канала, без него — 1024 (размерность модели Embeddings). */
    public function test_dimension_from_config_or_default(): void
    {
        $this->assertSame(1024, (new GigaChatDriver(['api_key' => 'test-auth-key']))->dimension());
        $this->assertSame(768, (new GigaChatDriver(['api_key' => 'test-auth-key', 'dimension' => 768]))->dimension());
    }

    /**
     * Драйвер llm-канала с тестовым конфигом.
     */
    private function llmDriver(): GigaChatDriver
    {
        return new GigaChatDriver(['api_key' => 'test-auth-key', 'model' => 'GigaChat']);
    }

    /**
     * Драйвер embedding-канала с тестовым конфигом.
     */
    private function embeddingDriver(): GigaChatDriver
    {
        return new GigaChatDriver(['api_key' => 'test-auth-key', 'model' => 'Embeddings']);
    }

    /**
     * Типовой LlmRequest: системный промпт + история из одного сообщения + вопрос.
     */
    private function chatRequest(): LlmRequest
    {
        return LlmRequest::make(
            'Ты консультант по ОСАГО',
            [['role' => 'user', 'content' => 'Предыдущий вопрос']],
            'Что такое КБМ?',
        );
    }
}
