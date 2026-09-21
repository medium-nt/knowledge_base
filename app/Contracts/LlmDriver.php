<?php

namespace App\Contracts;

use App\AI\Exceptions\LlmException;
use App\AI\LlmRequest;
use App\AI\LlmResponse;

/**
 * Драйвер генерации ответа (LLM). Реализации: OpenAI-совместимый, GigaChat, Anthropic.
 * Сигнатура chat() спроектирована так, чтобы позже добавить stream() без ломки контракта.
 */
interface LlmDriver
{
    /**
     * Синхронный запрос генерации.
     *
     * @param  LlmRequest  $request  системный промпт, цепочка сообщений (история + вопрос), параметры
     *
     * @throws LlmException при ошибке транспорта или ответа API
     */
    public function chat(LlmRequest $request): LlmResponse;
}
