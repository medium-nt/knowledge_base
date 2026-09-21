<?php

namespace Tests\Unit\Rag;

use App\Models\Collection;
use App\Services\Rag\GreetingResponder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Перехват этикетных сообщений: чистые приветствия и благодарности получают
 * короткий ответ без обращения к RAG/LLM; вопрос с содержательной частью
 * не перехватывается.
 */
final class GreetingResponderTest extends TestCase
{
    private Collection $collection;

    protected function setUp(): void
    {
        $this->collection = new Collection(['name' => 'Регламенты компании']);
    }

    public static function greetingProvider(): array
    {
        return [
            'привет' => ['Привет'],
            'здравствуйте' => ['Здравствуйте!'],
            'здравствуй' => ['здравствуй'],
            'добрый день' => ['Добрый день'],
            'добрый вечер' => ['добрый вечер!'],
            'хеллоу' => ['Хеллоу'],
            'hello' => ['hello'],
            'приветствую' => ['Приветствую вас'],
            'ку' => ['ку'],
            'доброго времени суток' => ['Доброго времени суток'],
        ];
    }

    public static function thanksProvider(): array
    {
        return [
            'спасибо' => ['Спасибо!'],
            'спасибо большое' => ['спасибо большое'],
            'спасибо огромное заранее' => ['Огромное спасибо заранее!'],
            'благодарю' => ['Благодарю'],
            'благодарю вас' => ['Благодарю вас!'],
            'спс' => ['спс'],
            'thanks' => ['thanks'],
        ];
    }

    public static function notAGreetingProvider(): array
    {
        return [
            'привет и вопрос' => ['Привет! Как оформить отпуск?'],
            'спасибо и вопрос' => ['Спасибо, а теперь расскажи про отпуск'],
            'вопрос' => ['Какие бывают отчёты?'],
            'привет внутри' => ['Скажи привет коллегам из регламента отпусков'],
        ];
    }

    #[DataProvider('greetingProvider')]
    public function test_greetings_get_welcome_reply(string $question): void
    {
        $reply = (new GreetingResponder)->response($this->collection, $question);

        $this->assertNotNull($reply);
        $this->assertStringContainsString('Здравствуйте', $reply);
        $this->assertStringContainsString('Регламенты компании', $reply);
    }

    #[DataProvider('thanksProvider')]
    public function test_thanks_get_polite_reply(string $question): void
    {
        $reply = (new GreetingResponder)->response($this->collection, $question);

        $this->assertNotNull($reply);
        $this->assertStringContainsString('Пожалуйста', $reply);
    }

    #[DataProvider('notAGreetingProvider')]
    public function test_questions_with_content_are_not_intercepted(string $question): void
    {
        $this->assertNull((new GreetingResponder)->response($this->collection, $question));
    }
}
