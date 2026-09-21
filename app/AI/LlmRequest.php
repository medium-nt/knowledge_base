<?php

namespace App\AI;

/**
 * Иммутабельный запрос к LLM: системный промпт + полная цепочка сообщений
 * (история диалога + текущий вопрос последним сообщением роли user).
 */
final readonly class LlmRequest
{
    /**
     * @param  string  $system  системный промпт (роль, ограничения, правила цитирования)
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages  история + текущий вопрос
     * @param  float  $temperature  близко к 0 для фактических ответов по документам
     * @param  int|null  $maxTokens  ограничение ответа, null — дефолт провайдера
     */
    public function __construct(
        public string $system,
        public array $messages,
        public float $temperature = 0.1,
        public ?int $maxTokens = null,
    ) {}

    /**
     * Собирает запрос из истории диалога и текущего вопроса: вопрос добавляется
     * последним сообщением user.
     *
     * @param  list<array{role: string, content: string}>  $history  уже нормализованная история
     */
    public static function make(
        string $system,
        array $history,
        string $question,
        float $temperature = 0.1,
        ?int $maxTokens = null,
    ): self {
        $messages = $history;
        $messages[] = ['role' => 'user', 'content' => $question];

        return new self($system, $messages, $temperature, $maxTokens);
    }
}
