<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Правка пользователя: любые поля карточки по отдельности (частичный PATCH),
 * email остаётся уникальным для всех, кроме самого пользователя.
 */
final class UserUpdateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['filled', 'string', 'max:100'],
            'email' => [
                'filled',
                'email:rfc',
                'max:200',
                Rule::unique('users', 'email')->ignoreModel($this->route('user')),
            ],
            'role' => ['filled', Rule::in([User::ROLE_ADMIN, User::ROLE_CURATOR, User::ROLE_USER])],
        ];
    }
}
