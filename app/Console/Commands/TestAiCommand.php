<?php

namespace App\Console\Commands;

use App\AI\AiManager;
use App\AI\Exceptions\EmbeddingException;
use App\AI\LlmRequest;
use Illuminate\Console\Command;

/**
 * Проверка активных ИИ-подключений (основа кнопки «Проверить подключение» в админке):
 * пингует драйвер генерации и драйвер эмбеддингов реальными запросами,
 * выводит модель, задержку, размерность вектора и расход токенов.
 */
class TestAiCommand extends Command
{
    protected $signature = 'rag:test-ai';

    protected $description = 'Проверить активные ИИ-подключения (LLM и эмбеддинги) реальными запросами';

    /**
     * Выполняет проверку обоих каналов и возвращает код 1 при любой ошибке.
     */
    public function handle(AiManager $ai): int
    {
        $rows = [];
        $failed = false;

        $rows[] = $this->testEmbedding($ai, $failed);
        $rows[] = $this->testLlm($ai, $failed);

        $this->table(['Канал', 'Драйвер', 'Модель', 'Статус', 'Детали'], $rows);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Проверка драйвера эмбеддингов: реальный вектор + размерность + задержка.
     *
     * @return list<string>
     */
    private function testEmbedding(AiManager $ai, bool &$failed): array
    {
        $started = microtime(true);

        try {
            $embedder = $ai->embedder();
            $vectors = $embedder->embed(['проверка подключения']);
            $vector = $vectors[0] ?? null;

            if (! is_array($vector) || $vector === []) {
                throw new EmbeddingException('Пустой вектор в ответе.');
            }

            return [
                'Эмбеддинги',
                $this->driverName($ai, 'embedding'),
                $this->modelName($ai, 'embedding'),
                'OK',
                sprintf('размерность %d, %d мс', count($vector), $this->elapsedMs($started)),
            ];
        } catch (\Throwable $e) {
            $failed = true;

            return ['Эмбеддинги', $this->driverName($ai, 'embedding'), $this->modelName($ai, 'embedding'), 'ОШИБКА', $e->getMessage()];
        }
    }

    /**
     * Проверка драйвера генерации: короткий запрос, задержка, расход токенов.
     *
     * @return list<string>
     */
    private function testLlm(AiManager $ai, bool &$failed): array
    {
        $started = microtime(true);

        try {
            $llm = $ai->llm();
            $response = $llm->chat(
                LlmRequest::make('Ты технический пинг-бот. Отвечай ровно одним словом.', [], 'Работаешь?'),
            );

            $preview = mb_substr(trim($response->content) ?: '(пусто)', 0, 40);

            return [
                'Генерация',
                $this->driverName($ai, 'llm'),
                $this->modelName($ai, 'llm'),
                'OK',
                sprintf('"%s", токены %d/%d, %d мс', $preview, $response->promptTokens, $response->completionTokens, $this->elapsedMs($started)),
            ];
        } catch (\Throwable $e) {
            $failed = true;

            return ['Генерация', $this->driverName($ai, 'llm'), $this->modelName($ai, 'llm'), 'ОШИБКА', $e->getMessage()];
        }
    }

    /**
     * Имя активного драйвера канала без раскрытия секретов.
     */
    private function driverName(AiManager $ai, string $kind): string
    {
        $name = $ai->configFor($kind)['driver'] ?? '—';

        return is_string($name) ? $name : '—';
    }

    /**
     * Модель активного драйвера канала.
     */
    private function modelName(AiManager $ai, string $kind): string
    {
        $model = $ai->configFor($kind)['model'] ?? '—';

        return is_string($model) && $model !== '' ? $model : '(дефолт драйвера)';
    }

    /**
     * Прошедшие миллисекунды от метки старта.
     */
    private function elapsedMs(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
