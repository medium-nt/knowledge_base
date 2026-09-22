<?php

namespace Tests\Concerns;

use App\Models\User;

/**
 * Аутентификация в feature-тестах: весь контур (страницы и API) закрыт
 * входом, эндпоинты без actingAs получают 401/редирект.
 */
trait ActsAs
{
    /**
     * Залогиниться обычным пользователем (роль user — только чат).
     */
    protected function actAsUser(): void
    {
        $this->actingAs(User::factory()->create());
    }

    /**
     * Залогиниться куратором (триаж, проверенные ответы, документы, базы).
     */
    protected function actAsCurator(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CURATOR]));
    }

    /**
     * Залогиниться администратором (всё: ИИ-подключение, пользователи).
     */
    protected function actAsAdmin(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
    }
}
