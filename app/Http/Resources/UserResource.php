<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Публичный профиль пользователя для админ-страницы: без пароля,
 * со счётчиками активности (для предупреждения о каскаде при удалении).
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $role
 */
final class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'feedback_count' => $this->whenCounted('feedback'),
            'messages_count' => $this->messages_count ?? 0,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
