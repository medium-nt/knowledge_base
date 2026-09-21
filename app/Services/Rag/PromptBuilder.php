<?php

namespace App\Services\Rag;

use App\Models\Collection;

/**
 * Сборка промпта чат-рантайма: системный промпт (кастомный от базы знаний
 * или дефолтный) и сообщение пользователя с контекстом найденных фрагментов.
 * Порт идеи buildPrompt из 05kbm/osago-chat-ai/functions.php:223.
 */
final class PromptBuilder
{
    /**
     * Системный промпт базы или дефолтный: роль, опора на контекст, отказ
     * от фантазий при отсутствии данных.
     */
    public function buildSystem(?Collection $collection): string
    {
        $custom = trim((string) ($collection->system_prompt ?? ''));

        if ($custom !== '') {
            return $custom;
        }

        return 'Ты — ассистент по внутренней базе знаний компании. Отвечай на вопрос '
            .'строго на основе приведённого контекста из базы знаний. Если ответа '
            .'в контексте нет — честно скажи об этом и предложи переформулировать вопрос. '
            .'Отвечай кратко, по делу, на русском языке. Не выдумывай факты и не привлекай '
            .'знания вне контекста.';
    }

    /**
     * Сообщение пользователя: нумерованные фрагменты контекста с метками
     * источников (документ, страница) и вопрос в конце.
     *
     * @param  list<RetrievedChunk>  $chunks
     */
    public function buildUserMessage(array $chunks, string $question): string
    {
        $blocks = [];
        foreach ($chunks as $i => $chunk) {
            $blocks[] = sprintf("[%d] (%s)\n%s", $i + 1, $chunk->sourceLabel(), $chunk->text);
        }

        return "Контекст из базы знаний:\n\n".implode("\n\n", $blocks)."\n\nВопрос: ".$question;
    }
}
