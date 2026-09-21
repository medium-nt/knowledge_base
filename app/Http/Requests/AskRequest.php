<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Запрос «задать вопрос базе знаний»: вопрос обязателен с лимитом из
 * конфига, session_id — опциональный uuid (новая сессия, если не задан).
 */
final class AskRequest extends FormRequest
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
            'question' => ['required', 'string', 'max:'.(int) config('rag.limits.max_question_length')],
            'session_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question.required' => 'Задайте вопрос.',
            'question.max' => 'Вопрос слишком длинный (максимум :max символов).',
        ];
    }
}
