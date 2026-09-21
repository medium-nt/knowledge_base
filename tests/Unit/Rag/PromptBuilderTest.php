<?php

namespace Tests\Unit\Rag;

use App\Models\Collection;
use App\Services\Rag\PromptBuilder;
use App\Services\Rag\RetrievedChunk;
use PHPUnit\Framework\TestCase;

/**
 * Сборка промпта: системный промпт базы или дефолтный, контекст фрагментов
 * с нумерованными метками источников и вопрос.
 */
final class PromptBuilderTest extends TestCase
{
    /**
     * Сообщение пользователя: нумерованные фрагменты с метками + вопрос.
     */
    public function test_user_message_with_context(): void
    {
        $chunks = [
            self::chunk('Регламент.docx', 'Порядок оформления отпусков.', ['pages' => [3, 4]]),
            self::chunk('Инструкция.pdf', 'Срок согласования — три дня.', ['pages' => [12]]),
        ];

        $message = (new PromptBuilder)->buildUserMessage($chunks, 'Как оформить отпуск?');

        $this->assertStringContainsString('[1] (Регламент.docx, стр. 3–4)', $message);
        $this->assertStringContainsString('Порядок оформления отпусков.', $message);
        $this->assertStringContainsString('[2] (Инструкция.pdf, стр. 12)', $message);
        $this->assertStringContainsString('Срок согласования — три дня.', $message);
        $this->assertStringEndsWith('Вопрос: Как оформить отпуск?', $message);
    }

    /**
     * Дефолтный системный промпт: отвечать строго по контексту, не выдумывать.
     */
    public function test_default_system_prompt(): void
    {
        $system = (new PromptBuilder)->buildSystem(null);

        $this->assertStringContainsString('базе знаний', $system);
        $this->assertStringContainsString('контекст', $system);
    }

    /**
     * Системный промпт коллекции приоритетнее дефолтного.
     */
    public function test_collection_system_prompt_wins(): void
    {
        $collection = new Collection;
        $collection->system_prompt = 'Ты юрист компании, отвечай ссылками на пункты регламента.';

        $system = (new PromptBuilder)->buildSystem($collection);

        $this->assertSame('Ты юрист компании, отвечай ссылками на пункты регламента.', $system);
    }

    /**
     * Тестовый фрагмент.
     */
    private static function chunk(string $name, string $text, array $meta): RetrievedChunk
    {
        return new RetrievedChunk(
            chunkId: 1,
            documentId: 1,
            documentName: $name,
            position: 1,
            text: $text,
            meta: $meta,
            similarity: 0.9,
        );
    }
}
