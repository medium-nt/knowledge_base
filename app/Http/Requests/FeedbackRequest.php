<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Валидация отзыва на ответ: голос ±1 и необязательный комментарий.
 */
final class FeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'vote' => ['required', 'integer', 'in:-1,1'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'vote.required' => 'Укажите оценку ответа.',
            'vote.in' => 'Оценка может быть только 👍 или 👎.',
            'comment.max' => 'Комментарий не длиннее 2000 символов.',
        ];
    }

    /**
     * Голос из запроса (уже провалидирован).
     */
    public function vote(): int
    {
        return (int) $this->validated('vote');
    }

    /**
     * Комментарий из запроса или null.
     */
    public function comment(): ?string
    {
        $comment = $this->validated('comment');

        return $comment === null || $comment === '' ? null : (string) $comment;
    }
}
