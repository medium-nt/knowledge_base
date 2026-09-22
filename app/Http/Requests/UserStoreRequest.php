<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Создание пользователя админом: имя, уникальный email, пароль, роль.
 */
final class UserStoreRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:200', Rule::unique(User::class)],
            'password' => ['required', 'string', 'min:8', 'max:200'],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_CURATOR, User::ROLE_USER])],
        ];
    }
}
