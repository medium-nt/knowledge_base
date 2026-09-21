<?php

namespace App\AI\Drivers;

use App\AI\Exceptions\EmbeddingException;
use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use App\AI\LlmResponse;
use App\Contracts\EmbeddingDriver;
use App\Contracts\LlmDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Драйвер GigaChat (Сбер): генерация через Chat Completions + эмбеддинги через
 * Embeddings API. Порт из 05kbm/osago-chat-ai (functions.php: getGigaChatToken,
 * askGigaChat, getEmbedding) на Laravel Http-клиент.
 *
 * Отличия от оригинала: OAuth-токен кэшируется (в 05kbm брали на каждый запрос),
 * верификация TLS управляется конфигом (там VERIFYPEER был жёстко выключен).
 */
final class GigaChatDriver implements EmbeddingDriver, LlmDriver
{
    /** Ключ кэша OAuth-токена (общий для llm- и embedding-каналов). */
    private const TOKEN_CACHE_KEY = 'rag.gigachat.token';

    /**
     * @param  array<string, mixed>  $config  конфиг канала из AiManager:
     *                                        api_key (auth_key из ЛК Сбера, base64),
     *                                        model ('GigaChat' для chat / 'Embeddings' для embeddings),
     *                                        dimension (опционально, только для embedding-канала)
     */
    public function __construct(private readonly array $config) {}

    /**
     * Генерация ответа: POST /chat/completions (порт askGigaChat из 05kbm).
     * Системный промпт идёт первым сообщением, история + вопрос — из LlmRequest.
     *
     * @throws LlmException при ошибке авторизации, транспорта или пустом ответе API
     */
    public function chat(LlmRequest $request): LlmResponse
    {
        $messages = [['role' => 'system', 'content' => $request->system]];

        foreach ($request->messages as $message) {
            $messages[] = [
                'role' => $message['role'],
                'content' => $message['content'],
            ];
        }

        $response = Http::withOptions(['verify' => $this->verifyOption()])
            ->timeout((int) config('rag.chat.timeout'))
            ->withToken($this->token())
            ->asJson()
            ->post($this->apiUrl('/chat/completions'), [
                'model' => $this->config['model'] ?? 'GigaChat',
                'messages' => $messages,
                'temperature' => $request->temperature,
            ]);

        if (! $response->successful()) {
            throw new LlmException("Ошибка GigaChat Chat (HTTP {$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $content = is_array($data) ? ($data['choices'][0]['message']['content'] ?? null) : null;

        if (! is_string($content) || $content === '') {
            throw new LlmException('Нет ответа от Chat API: '.$response->body());
        }

        return LlmResponse::fromUsage($content, is_array($data) ? ($data['usage'] ?? null) : null);
    }

    /**
     * Эмбеддинг батча текстов: GigaChat принимает ОДИН текст за запрос, поэтому
     * на каждый текст — отдельный POST /embeddings (порт getEmbedding из 05kbm).
     * Порядок результата соответствует порядку входа.
     *
     * @param  list<string>  $texts  тексты
     * @return list<list<float>> векторы (Embeddings — размерность 1024)
     *
     * @throws EmbeddingException при ошибке авторизации, транспорта или пустом векторе
     */
    public function embed(array $texts): array
    {
        $vectors = [];

        foreach ($texts as $text) {
            $vectors[] = $this->embedOne($text);
        }

        return $vectors;
    }

    /**
     * Размерность вектора активной модели Embeddings: из конфига канала или 1024 по умолчанию.
     */
    public function dimension(): int
    {
        return (int) ($this->config['dimension'] ?? 1024);
    }

    /**
     * Эмбеддинг одного текста: POST /embeddings c обрезкой входа по rag.embedding.max_chars
     * (модель держит ~514 токенов).
     *
     * @return list<float> вектор
     *
     * @throws EmbeddingException при не-200 или пустом векторе в ответе
     */
    private function embedOne(string $text): array
    {
        $response = Http::withOptions(['verify' => $this->verifyOption()])
            ->timeout((int) config('rag.embedding.timeout'))
            ->withToken($this->token())
            ->asJson()
            ->post($this->apiUrl('/embeddings'), [
                'model' => $this->config['model'] ?? 'Embeddings',
                'input' => [mb_substr($text, 0, (int) config('rag.embedding.max_chars', 1400))],
            ]);

        if (! $response->successful()) {
            throw new EmbeddingException("Ошибка эмбеддинга (HTTP {$response->status()}): {$response->body()}");
        }

        $data = $response->json();
        $embedding = is_array($data) ? ($data['data'][0]['embedding'] ?? null) : null;

        if (! is_array($embedding) || $embedding === []) {
            throw new EmbeddingException('Нет эмбеддинга в ответе: '.$response->body());
        }

        return $embedding;
    }

    /**
     * Access-токен GigaChat с кэшем (главное улучшение порта: в 05kbm токен
     * запрашивался на каждый запрос). POST /api/v2/oauth: client_credentials
     * через Bearer auth_key + RqUID (UUID v4) + scope в теле формы.
     *
     * @throws LlmException при не-200 или пустом access_token
     */
    private function token(): string
    {
        /** @var string $token */
        $token = Cache::remember(
            self::TOKEN_CACHE_KEY,
            (int) config('rag.gigachat.token_cache_ttl', 1800),
            function (): string {
                $response = Http::withOptions(['verify' => $this->verifyOption()])
                    ->timeout(30)
                    ->asForm()
                    ->withHeaders([
                        'Authorization' => 'Bearer '.($this->config['api_key'] ?? ''),
                        'RqUID' => (string) Str::uuid(),
                        'Accept' => 'application/json',
                    ])
                    ->post((string) config('rag.gigachat.auth_url'), [
                        'scope' => (string) config('rag.gigachat.scope', 'GIGACHAT_API_PERS'),
                    ]);

                if (! $response->successful()) {
                    throw new LlmException("Ошибка авторизации GigaChat (HTTP {$response->status()}): {$response->body()}");
                }

                $accessToken = $response->json('access_token');

                if (! is_string($accessToken) || $accessToken === '') {
                    throw new LlmException('Нет access_token в ответе: '.$response->body());
                }

                return $accessToken;
            },
        );

        return $token;
    }

    /**
     * Опция verify для Guzzle: путь к CA-файлу (если задан rag.gigachat.ca_file)
     * или булево rag.gigachat.verify_ssl (в 05kbm VERIFYPEER был жёстко false).
     */
    private function verifyOption(): string|bool
    {
        $caFile = config('rag.gigachat.ca_file');

        if (is_string($caFile) && $caFile !== '') {
            return $caFile;
        }

        return (bool) config('rag.gigachat.verify_ssl');
    }

    /**
     * Абсолютный URL эндпоинта API из базы rag.gigachat.api_url.
     */
    private function apiUrl(string $path): string
    {
        return rtrim((string) config('rag.gigachat.api_url'), '/').$path;
    }
}
