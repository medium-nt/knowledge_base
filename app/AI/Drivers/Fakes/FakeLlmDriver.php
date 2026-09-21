<?php

namespace App\AI\Drivers\Fakes;

use App\AI\LlmRequest;
use App\AI\LlmResponse;
use App\Contracts\LlmDriver;

/**
 * Фейковый LLM-драйвер для тестов: возвращает заданный ответ, запоминает запросы.
 * Подключается подменой config('rag.drivers.llm') на ['fake' => ...::class].
 */
final class FakeLlmDriver implements LlmDriver
{
    /** @var list<LlmRequest> все запросы через драйвер */
    public array $requests = [];

    public function __construct(
        private readonly array $config = [],
        private readonly string $content = 'Фейковый ответ ассистента.',
        private readonly array $usage = ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15],
    ) {}

    /**
     * Вернуть заданный контент и usage, записав запрос.
     */
    public function chat(LlmRequest $request): LlmResponse
    {
        $this->requests[] = $request;

        return LlmResponse::fromUsage($this->content, $this->usage);
    }
}
