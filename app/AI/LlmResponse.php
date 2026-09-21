<?php

namespace App\AI;

/**
 * Иммутабельный ответ LLM: текст + расход токенов (для логирования и оценки стоимости).
 */
final readonly class LlmResponse
{
    public function __construct(
        public string $content,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public int $totalTokens = 0,
    ) {}

    /**
     * Собирает ответ из payload API-формата OpenAI/GigaChat
     * (usage.prompt_tokens / completion_tokens / total_tokens).
     */
    public static function fromUsage(string $content, ?array $usage): self
    {
        return new self(
            $content,
            (int) ($usage['prompt_tokens'] ?? 0),
            (int) ($usage['completion_tokens'] ?? 0),
            (int) ($usage['total_tokens'] ?? 0),
        );
    }

    /**
     * Оценка стоимости в рублях по тарифам за 1 млн токенов.
     */
    public function cost(float $priceInputPerMillion, float $priceOutputPerMillion): float
    {
        return round(
            $this->promptTokens / 1_000_000 * $priceInputPerMillion
            + $this->completionTokens / 1_000_000 * $priceOutputPerMillion,
            4,
        );
    }
}
