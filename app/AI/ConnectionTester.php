<?php

namespace App\AI;

/**
 * Живая проверка ИИ-подключения реальным запросом (кнопка «Проверить
 * подключение» на странице настроек и проба перед переиндексацией).
 */
final class ConnectionTester
{
    public function __construct(private readonly AiManager $ai) {}

    /**
     * Мини-запрос генерации: модель, задержка, суммарные токены.
     *
     * @param  array<string, mixed>  $draft  конфиг-черновик {driver, api_key?, base_url?, model}
     * @return array{model: string, latency_ms: int, tokens_total: int}
     */
    public function testLlm(array $draft): array
    {
        $start = microtime(true);
        $response = $this->ai->makeLlm($draft)->chat(
            LlmRequest::make('Ты техническая проверка подключения.', [], 'Ответь одним словом: работает?'),
        );

        return [
            'model' => (string) ($draft['model'] ?? ''),
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'tokens_total' => $response->totalTokens,
        ];
    }

    /**
     * Проба эмбеддинга одного текста: модель, задержка и фактическая
     * размерность вектора (сверяется с размерностью колонки pgvector).
     *
     * @param  array<string, mixed>  $draft
     * @return array{model: string, latency_ms: int, dimension: int}
     */
    public function testEmbedding(array $draft): array
    {
        $start = microtime(true);
        $vectors = $this->ai->makeEmbedder($draft)->embed(['проверка подключения']);

        $first = $vectors[0] ?? [];
        if ($first === []) {
            throw new \RuntimeException('Драйвер эмбеддингов вернул пустой ответ.');
        }

        return [
            'model' => (string) ($draft['model'] ?? ''),
            'latency_ms' => (int) round((microtime(true) - $start) * 1000),
            'dimension' => count($first),
        ];
    }
}
