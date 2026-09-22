<?php

namespace Tests\Feature\Auth;

use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Закрытие контура: страницы и API доступны только после входа,
 * роль user не попадает в зоны куратора и админа.
 */
final class AccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Гость с любой страницы уходит на /login.
     */
    public function test_guest_is_redirected_to_login_from_pages(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/curation')->assertRedirect('/login');
    }

    /**
     * Гость из API получает 401 JSON, а не редирект на HTML-логин.
     */
    public function test_guest_gets_401_json_from_api(): void
    {
        $this->getJson('/api/collections')
            ->assertStatus(401)
            ->assertJsonPath('message', 'Требуется вход в систему.');
    }

    /**
     * Залогиненный пользователь любого профиля работает с чат-API.
     */
    public function test_authenticated_user_can_list_collections(): void
    {
        Collection::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/collections')->assertOk()->assertJsonCount(1, 'data');
    }

    /**
     * Роль user не проходит на страницу куратора (редирект на чат).
     */
    public function test_user_role_cannot_open_curation(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/curation')->assertRedirect('/');
    }

    /**
     * Страница вне /api/* с ожиданием JSON (Accept: application/json)
     * получает 403 JSON, а не HTML-редирект.
     */
    public function test_web_page_with_json_expectation_gets_403_json(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/curation', ['Accept' => 'application/json'])
            ->assertStatus(403)
            ->assertJsonPath('message', 'Недостаточно прав.');
    }

    /**
     * Куратор и админ видят страницу куратора.
     */
    public function test_curator_and_admin_can_open_curation(): void
    {
        $curator = User::factory()->create(['role' => User::ROLE_CURATOR]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($curator)->get('/curation')->assertOk();
        $this->actingAs($admin)->get('/curation')->assertOk();
    }

    /**
     * Роль user получает 403 на кураторские API (триаж, загрузка документов).
     */
    public function test_user_role_gets_403_from_curation_apis(): void
    {
        $collection = Collection::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->getJson("/api/collections/{$collection->slug}/triage")
            ->assertStatus(403)
            ->assertJsonPath('message', 'Недостаточно прав.');

        $this->postJson("/api/collections/{$collection->slug}/corrections", [])
            ->assertStatus(403);

        $this->postJson("/api/collections/{$collection->slug}/documents", [])
            ->assertStatus(403);
    }

    /**
     * Куратор проходит на кураторские API.
     */
    public function test_curator_passes_role_gate_on_triage_api(): void
    {
        $collection = Collection::factory()->create();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CURATOR]));

        $this->getJson("/api/collections/{$collection->slug}/triage")->assertOk();
    }

    /**
     * Живая cookie-сессия сквозь API: логин формой (без actingAs) —
     * и авторизованный ответ /api/collections. Ловит потерю stateful-набора
     * (EncryptCookies/StartSession) в api-группе: actingAs это не проверяет.
     */
    public function test_real_login_session_carries_over_to_api(): void
    {
        Collection::factory()->create();
        $user = User::factory()->create(['email' => 'session@kb.local']);

        $this->post('/login', ['email' => 'session@kb.local', 'password' => 'password'])
            ->assertRedirect('/');

        $this->getJson('/api/collections')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->assertAuthenticatedAs($user);
    }

    /**
     * Отзыв атрибутируется залогиненному пользователю, гость не создаётся.
     */
    public function test_feedback_attributes_to_authenticated_user(): void
    {
        $collection = Collection::factory()->create();
        $message = ChatMessage::factory()->create([
            'collection_id' => $collection->id,
            'answer' => 'Ответ',
        ]);
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson("/api/collections/{$collection->slug}/messages/{$message->id}/feedback", ['vote' => 1])
            ->assertCreated();

        $this->assertDatabaseHas('feedback', [
            'chat_message_id' => $message->id,
            'user_id' => $user->id,
            'vote' => Feedback::VOTE_UP,
        ]);
        $this->assertDatabaseMissing('users', ['email' => User::GUEST_EMAIL]);
    }
}
