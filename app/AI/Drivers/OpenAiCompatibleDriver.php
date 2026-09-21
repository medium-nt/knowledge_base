<?php

namespace App\AI\Drivers;

use App\AI\Exceptions\EmbeddingException;
use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use App\AI\LlmResponse;
use App\Contracts\EmbeddingDriver;
use App\Contracts\LlmDriver;
use Illuminate\Support\Facades\Http;

/**
 * OpenAI-совместимый драйвер (OpenAI, vLLM, OpenRouter и любые /v1-совместимые API):
 * генерация через /chat/completions + эмбеддинги через /embeddings в одном классе.
 */
final class OpenAiCompatibleDriver implements EmbeddingDriver, LlmDriver
{
    /** Base_url по умолчанию, если в конфиге подключения он не задан. */
    private const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    /** Размерность вектора из последнего embed() — используется dimension(), если в конфиге нет 'dimension'. */
    private ?int $lastDimension = null;

    /**
     * @param  array<string, mixed>  $config  подключение: driver, api_key, base_url, model, dimension (опц.)
     */
    public function __construct(private readonly array $config) {}

    /**
     * Синхронный запрос генерации через POST {base_url}/chat/completions.
     *
     * @throws LlmException при не-2xx статусе или пустом контенте
     */
    public function chat(LlmRequest $request): LlmResponse
    {
        $payload = [
            'model' => (string) ($this->config['model'] ?? ''),
            'messages' => [
                ['role' => 'system', 'content' => $request->system],
                ...$request->messages,
            ],
            'temperature' => $request->temperature,
        ];

        if ($request->maxTokens !== null) {
            $payload['max_tokens'] = $request->maxTokens;
        }

        $response = Http::withToken((string) ($this->config['api_key'] ?? ''))
            ->timeout((int) config('rag.chat.timeout', 60))
            ->post($this->baseUrl().'/chat/completions', $payload);

        if (! $response->successful()) {
            throw new LlmException(sprintf(
                'OpenAI-совместимый API вернул статус %d: %s',
                $response->status(),
                mb_substr($response->body(), 0, 300),
            ));
        }

        $content = $response->json('choices.0.message.content');

        if (! is_string($content) || $content === '') {
            throw new LlmException(sprintf(
                'OpenAI-совместимый API вернул пустой контент (статус %d): %s',
                $response->status(),
                mb_substr($response->body(), 0, 300),
            ));
        }

        $usage = $response->json('usage');

        return LlmResponse::fromUsage($content, is_array($usage) ? $usage : null);
    }

    /**
     * Эмбеддинг батча текстов через POST {base_url}/embeddings.
     * Векторы возвращаются в порядке входа (ответ сортируется по index).
     *
     * @param  list<string>  $texts
     * @return list<list<float>>
     *
     * @throws EmbeddingException при не-2xx статусе или битом ответе
     */
    public function embed(array $texts): array
    {
        if ($texts === []) {
            return [];
        }

        $response = Http::withToken((string) ($this->config['api_key'] ?? ''))
            ->timeout((int) config('rag.embedding.timeout', 30))
            ->post($this->baseUrl().'/embeddings', [
                'model' => (string) ($this->config['model'] ?? ''),
                'input' => $texts,
            ]);

        if (! $response->successful()) {
            throw new EmbeddingException(sprintf(
                'OpenAI-совместимый embeddings API вернул статус %d: %s',
                $response->status(),
                mb_substr($response->body(), 0, 300),
            ));
        }

        $data = $response->json('data');

        if (! is_array($data) || count($data) !== count($texts)) {
            throw new EmbeddingException(sprintf(
                'Некорректный ответ embeddings API: ожидалось %d векторов, получено %s (статус %d).',
                count($texts),
                is_array($data) ? (string) count($data) : 'не массив',
                $response->status(),
            ));
        }

        $vectors = [];
        foreach ($data as $item) {
            $index = is_array($item) ? ($item['index'] ?? null) : null;
            $embedding = is_array($item) ? ($item['embedding'] ?? null) : null;

            if (! is_int($index) || ! is_array($embedding) || $embedding === []) {
                throw new EmbeddingException('Некорректный ответ embeddings API: ожидались элементы вида {index, embedding}.');
            }

            $vectors[$index] = array_map('floatval', $embedding);
        }

        ksort($vectors);
        $vectors = array_values($vectors);

        if (count($vectors) !== count($texts)) {
            throw new EmbeddingException('Некорректный ответ embeddings API: дублирующиеся index в data.');
        }

        $this->lastDimension = count($vectors[0]);

        return $vectors;
    }

    /**
     * Размерность вектора: из конфига ('dimension'), иначе из последнего embed().
     *
     * @throws EmbeddingException если размерность нигде не определена
     */
    public function dimension(): int
    {
        if (is_numeric($this->config['dimension'] ?? null)) {
            return (int) $this->config['dimension'];
        }

        if ($this->lastDimension !== null) {
            return $this->lastDimension;
        }

        throw new EmbeddingException('Размерность эмбеддингов неизвестна: укажите dimension в конфиге драйвера (или выполните embed() до вызова dimension()).');
    }

    /**
     * Base_url подключения без завершающего слэша (с дефолтом OpenAI).
     */
    private function baseUrl(): string
    {
        $baseUrl = trim((string) ($this->config['base_url'] ?? ''));

        return rtrim($baseUrl !== '' ? $baseUrl : self::DEFAULT_BASE_URL, '/');
    }
}
