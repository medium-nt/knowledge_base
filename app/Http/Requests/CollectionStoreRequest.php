<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Создание базы знаний: имя обязательно, описание и системный промпт — опции.
 */
final class CollectionStoreRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:1000'],
            'system_prompt' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
