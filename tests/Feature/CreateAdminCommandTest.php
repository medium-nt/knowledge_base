<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Консольная команда kb:create-admin: первичное создание администратора
 * из опций (скрипты/деплой) или интерактивных промптов.
 */
final class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Опционный вызов: админ создаётся, пароль хешируется.
     */
    public function test_creates_admin_from_options(): void
    {
        $this->artisan('kb:create-admin', [
            '--name' => 'Мария Петрова',
            '--email' => 'maria@company.ru',
            '--password' => 'secret123',
        ])->assertSuccessful();

        $user = User::query()->where('email', 'maria@company.ru')->first();

        $this->assertNotNull($user);
        $this->assertSame('Мария Петрова', $user->name);
        $this->assertSame(User::ROLE_ADMIN, $user->role);
        $this->assertTrue(Hash::check('secret123', $user->password));
    }

    /**
     * Дубликат email: отказ без создания записи.
     */
    public function test_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'dup@kb.local']);

        $this->artisan('kb:create-admin', [
            '--name' => 'Второй админ',
            '--email' => 'dup@kb.local',
            '--password' => 'secret123',
        ])
            ->expectsOutputToContain('уже существует')
            ->assertFailed();

        $this->assertDatabaseCount('users', 1);
    }

    /**
     * Валидация опций: короткий пароль и битый email не проходят.
     */
    public function test_validates_email_and_password(): void
    {
        $this->artisan('kb:create-admin', [
            '--name' => 'X',
            '--email' => 'не-емейл',
            '--password' => 'secret123',
        ])->assertFailed();

        $this->artisan('kb:create-admin', [
            '--name' => 'X',
            '--email' => 'ok@kb.local',
            '--password' => 'short',
        ])->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }
}
