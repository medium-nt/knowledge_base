<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Валидация загрузки документа в базу знаний.
 */
final class DocumentUploadRequest extends FormRequest
{
    /**
     * Разрешаем всем: контур установки закрыт снаружи, auth — этап 6.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:pdf,docx,md,txt,html,htm', 'max:20480'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => 'Выберите файл документа.',
            'file.mimes' => 'Поддерживаются форматы: PDF, DOCX, MD, TXT, HTML.',
            'file.max' => 'Файл слишком большой — максимум 20 МБ.',
        ];
    }
}
