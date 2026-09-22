<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Черновик LLM-подключения (проверка и сохранение): драйвер из списка
 * config('rag.drivers.llm'), модель, опционально ключ и base_url.
 */
final class LlmDraftRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'driver' => ['required', 'string', Rule::in(array_keys((array) config('rag.drivers.llm')))],
            'model' => ['required', 'string', 'max:100'],
            'api_key' => ['nullable', 'string', 'max:500'],
            'base_url' => ['nullable', 'url', 'max:300'],
        ];
    }
}
