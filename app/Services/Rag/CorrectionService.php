<?php

namespace App\Services\Rag;

use App\AI\AiManager;
use App\Models\Collection;
use App\Models\Correction;
use App\Models\User;
use Pgvector\Vector;

/**
 * Жизненный цикл «проверенных ответов»: создание куратором с эмбеддингом
 * канонического вопроса (без вектора матч CorrectionMatcher не работает)
 * и пересчёт вектора при правке вопроса или смене модели эмбеддингов.
 */
final class CorrectionService
{
    public function __construct(private readonly AiManager $ai) {}

    /**
     * Создать проверенный ответ с эмбеддингом вопроса.
     *
     * @param  list<int>  $chunkIds  фрагменты-обоснования
     * @param  list<string>  $aliases  переформулировки (справочно, v1)
     */
    public function create(
        Collection $collection,
        User $author,
        string $question,
        string $answerHtml,
        array $chunkIds = [],
        array $aliases = [],
    ): Correction {
        return Correction::create([
            'collection_id' => $collection->id,
            'question' => $question,
            'aliases' => $aliases ?: null,
            'answer_html' => $answerHtml,
            'chunk_ids' => $chunkIds ?: null,
            'question_embedding' => $this->embedQuestion($question),
            'is_active' => true,
            'created_by' => $author->id,
        ]);
    }

    /**
     * Обновить проверенный ответ: при смене канонического вопроса эмбеддинг
     * пересчитывается (иначе матч сломается), правка ответа/алиасов вектор
     * не трогает. Переключение is_active включает/выключает отдачу.
     *
     * @param  array{question?: string, answer_html?: string, aliases?: array|null, is_active?: bool}  $data
     */
    public function update(Correction $correction, array $data): Correction
    {
        $correction->fill($data);

        if ($correction->isDirty('question')) {
            $correction->question_embedding = $this->embedQuestion($correction->question);
        }

        $correction->save();

        return $correction->refresh();
    }

    /**
     * Пересчитать эмбеддинг вопроса (правка текста или смена эмбеддера).
     */
    public function reembed(Correction $correction): Correction
    {
        $correction->forceFill(['question_embedding' => $this->embedQuestion($correction->question)])->save();

        return $correction->refresh();
    }

    /**
     * Вектор канонического вопроса активным эмбеддером.
     */
    private function embedQuestion(string $question): Vector
    {
        return new Vector($this->ai->embedder()->embed([$question])[0]);
    }
}
