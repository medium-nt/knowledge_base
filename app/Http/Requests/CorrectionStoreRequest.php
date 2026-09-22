<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Валидация создания проверенного ответа куратором.
 */
final class CorrectionStoreRequest extends FormRequest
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
            'question' => ['required', 'string', 'max:2000'],
            'answer_html' => ['required', 'string', 'max:20000'],
            'aliases' => ['nullable', 'array', 'max:20'],
            'aliases.*' => ['string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            // item триажа, который этим ответом закрывается (resolved)
            'feedback_id' => ['nullable', 'integer', 'exists:feedback,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'question.required' => 'Укажите канонический вопрос.',
            'question.max' => 'Вопрос не длиннее 2000 символов.',
            'answer_html.required' => 'Укажите текст проверенного ответа.',
            'answer_html.max' => 'Ответ не длиннее 20000 символов.',
        ];
    }
}
