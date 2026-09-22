<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password', 'role'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    // Роли продукта: admin (настройки/ИИ), curator (документы/триаж), user (чат).
    public const ROLE_ADMIN = 'admin';

    public const ROLE_CURATOR = 'curator';

    public const ROLE_USER = 'user';

    /** Системный гость: атрибуция анонимного фидбека до появления auth (этап 6). */
    public const GUEST_EMAIL = 'guest@kb.local';

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Системный гость для анонимных действий (фидбек в чате): создаётся
     * лениво, после появления auth заменяется реальным пользователем.
     */
    public static function guest(): self
    {
        return static::query()->firstOrCreate(
            ['email' => self::GUEST_EMAIL],
            ['name' => 'Гость', 'role' => self::ROLE_USER, 'password' => Hash::make(Str::random(32))],
        );
    }

    /**
     * Отзывы пользователя (при удалении учётки уходят каскадом).
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /**
     * Сообщения чата пользователя (при удалении учётки user_id → null,
     * история диалогов сохраняется).
     */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
