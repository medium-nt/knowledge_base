<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Вход и выход: страница логина, авторизация по сидовым кредам,
 * редиректы залогиненного и завершение сессии.
 */
final class LoginTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Гость видит страницу входа.
     */
    public function test_guest_sees_login_page(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('Вход');
    }

    /**
     * Залогиненного со страницы входа уводит на чат.
     */
    public function test_authenticated_user_is_redirected_from_login(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/login')->assertRedirect('/');
    }

    /**
     * Верный email и пароль логинят и ведут на чат.
     */
    public function test_user_logs_in_with_valid_credentials(): void
    {
        $user = User::factory()->create(['email' => 'admin@kb.local']);

        $this->post('/login', ['email' => 'admin@kb.local', 'password' => 'password'])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
    }

    /**
     * Неверный пароль возвращает ошибку и не логинит.
     */
    public function test_wrong_password_is_rejected(): void
    {
        User::factory()->create(['email' => 'admin@kb.local']);

        $this->from('/login')
            ->post('/login', ['email' => 'admin@kb.local', 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    /**
     * Несуществующий email обрабатывается как неверные креды: ошибка, без входа.
     */
    public function test_unknown_email_is_rejected(): void
    {
        $this->from('/login')
            ->post('/login', ['email' => 'nobody@kb.local', 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    /**
     * POST /logout завершает сессию и ведёт на страницу входа.
     */
    public function test_logout_ends_session(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/logout')
            ->assertRedirect('/login');

        $this->assertGuest();
    }
}
