<?php

namespace App\AI\Drivers;

use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use App\AI\LlmResponse;
use App\Contracts\LlmDriver;
use Illuminate\Support\Facades\Http;

/**
 * Anthropic Messages API драйвер: только генерация (эмбеддингов у Anthropic нет).
 * Адрес и версия API берутся из config('rag.anthropic.api_url' / 'version').
 */
final class AnthropicDriver implements LlmDriver
{
    /** Дефолт max_tokens: Anthropic API требует параметр обязательно. */
    private const DEFAULT_MAX_TOKENS = 1024;

    /**
     * @param  array<string, mixed>  $config  подключение: driver, api_key, model
     */
    public function __construct(private readonly array $config) {}

    /**
     * Синхронный запрос генерации через POST {api_url}/v1/messages.
     * Text-блоки ответа склеиваются через перевод строки.
     *
     * @throws LlmException при не-2xx статусе или пустом контенте
     */
    public function chat(LlmRequest $request): LlmResponse
    {
        $response = Http::withHeaders([
            'x-api-key' => (string) ($this->config['api_key'] ?? ''),
            'anthropic-version' => (string) config('rag.anthropic.version', '2023-06-01'),
        ])
            ->asJson()
            ->acceptJson()
            ->timeout((int) config('rag.chat.timeout', 60))
            ->post(rtrim((string) config('rag.anthropic.api_url', 'https://api.anthropic.com'), '/').'/v1/messages', [
                'model' => (string) ($this->config['model'] ?? ''),
                'max_tokens' => $request->maxTokens ?? self::DEFAULT_MAX_TOKENS,
                'system' => $request->system,
                'messages' => $request->messages,
                'temperature' => $request->temperature,
            ]);

        if (! $response->successful()) {
            throw new LlmException(sprintf(
                'Anthropic API вернул статус %d: %s',
                $response->status(),
                mb_substr($response->body(), 0, 300),
            ));
        }

        $content = $this->extractText($response->json('content'));

        if ($content === '') {
            throw new LlmException(sprintf(
                'Anthropic API вернул пустой контент (статус %d): %s',
                $response->status(),
                mb_substr($response->body(), 0, 300),
            ));
        }

        $usage = is_array($response->json('usage')) ? $response->json('usage') : [];
        $promptTokens = (int) ($usage['input_tokens'] ?? 0);
        $completionTokens = (int) ($usage['output_tokens'] ?? 0);

        return new LlmResponse($content, $promptTokens, $completionTokens, $promptTokens + $completionTokens);
    }

    /**
     * Склеивает тексты всех text-блоков ответа через "\n" (остальные типы блоков игнорируются).
     *
     * @param  mixed  $blocks  поле content из ответа API (массив блоков или null)
     */
    private function extractText(mixed $blocks): string
    {
        if (! is_array($blocks)) {
            return '';
        }

        $parts = [];
        foreach ($blocks as $block) {
            if (is_array($block)
                && ($block['type'] ?? null) === 'text'
                && isset($block['text'])
                && is_string($block['text'])) {
                $parts[] = $block['text'];
            }
        }

        return implode("\n", $parts);
    }
}
