<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Валидация правки проверенного ответа: все поля опциональны.
 */
final class CorrectionUpdateRequest extends FormRequest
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
            'question' => ['sometimes', 'required', 'string', 'max:2000'],
            'answer_html' => ['sometimes', 'required', 'string', 'max:20000'],
            'aliases' => ['sometimes', 'nullable', 'array', 'max:20'],
            'aliases.*' => ['string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
