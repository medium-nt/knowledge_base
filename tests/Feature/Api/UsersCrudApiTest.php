<?php

namespace Tests\Feature\Api;

use App\Models\ChatMessage;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\ActsAs;
use Tests\TestCase;

/**
 * CRUD пользователей (зона админа): создание с ролью и хешированным паролем,
 * правка имени/email/роли, отдельная смена пароля, удаление с каскадом
 * отзывов (диалоги выживают без автора). Гварды: нельзя удалить себя,
 * разжаловать или удалить последнего администратора.
 */
final class UsersCrudApiTest extends TestCase
{
    use ActsAs, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actAsAdmin();
    }

    /**
     * POST: пользователь создаётся с ролью, пароль хешируется и не возвращается.
     */
    public function test_admin_creates_user_with_role(): void
    {
        $response = $this->postJson('/api/users', [
            'name' => 'Иван Кураторов',
            'email' => 'ivan@kb.local',
            'password' => 'password123',
            'role' => User::ROLE_CURATOR,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Иван Кураторов')
            ->assertJsonPath('data.email', 'ivan@kb.local')
            ->assertJsonPath('data.role', User::ROLE_CURATOR);

        $this->assertArrayNotHasKey('password', $response->json('data'));

        $user = User::query()->where('email', 'ivan@kb.local')->firstOrFail();
        $this->assertTrue(Hash::check('password123', $user->password));
    }

    /**
     * Валидация создания: имя/email/пароль/роль.
     */
    public function test_store_validates_fields(): void
    {
        User::factory()->create(['email' => 'taken@kb.local']);

        $this->postJson('/api/users', [])->assertUnprocessable();
        $this->postJson('/api/users', [
            'name' => 'X',
            'email' => 'taken@kb.local',
            'password' => 'password123',
            'role' => User::ROLE_USER,
        ])->assertUnprocessable();
        $this->postJson('/api/users', [
            'name' => 'X',
            'email' => 'new@kb.local',
            'password' => 'short',
            'role' => User::ROLE_USER,
        ])->assertUnprocessable();
        $this->postJson('/api/users', [
            'name' => 'X',
            'email' => 'new@kb.local',
            'password' => 'password123',
            'role' => 'boss',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('users', 2); // actingAs-админ + занятый email
    }

    /**
     * GET: список с ролями и счётчиками (для предупреждения о каскаде отзывов).
     */
    public function test_index_lists_users_with_counts(): void
    {
        $target = User::factory()->create(['role' => User::ROLE_USER]);
        $message = ChatMessage::factory()->for($target)->create();
        Feedback::factory()->for($message)->for($target)->create();

        $this->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.role', User::ROLE_USER)
            ->assertJsonPath('data.1.messages_count', 1)
            ->assertJsonPath('data.1.feedback_count', 1);
    }

    /**
     * PATCH: имя и роль меняются; email уникален для всех, кроме себя.
     */
    public function test_admin_updates_name_and_role(): void
    {
        $target = User::factory()->create(['role' => User::ROLE_USER]);
        $other = User::factory()->create(['email' => 'other@kb.local']);

        $this->patchJson("/api/users/{$target->id}", [
            'name' => 'Новое имя',
            'role' => User::ROLE_CURATOR,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Новое имя')
            ->assertJsonPath('data.role', User::ROLE_CURATOR);

        $this->patchJson("/api/users/{$target->id}", ['email' => 'other@kb.local'])->assertUnprocessable();
        $this->patchJson("/api/users/{$target->id}", ['email' => 'own@kb.local'])->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'name' => 'Новое имя',
            'role' => User::ROLE_CURATOR,
            'email' => 'own@kb.local',
        ]);
    }

    /**
     * Гвард: собственную роль менять нельзя (админ не должен уметь
     * разжаловать себя, даже если есть второй админ).
     */
    public function test_cannot_change_own_role(): void
    {
        User::factory()->create(['role' => User::ROLE_ADMIN]);

        $response = $this->patchJson('/api/users/'.auth()->id(), ['role' => User::ROLE_USER])
            ->assertUnprocessable();
        $this->assertSame(
            'Нельзя изменить собственную роль.',
            $response->json('errors.role.0'),
        );

        $this->assertDatabaseHas('users', ['id' => auth()->id(), 'role' => User::ROLE_ADMIN]);
    }

    /**
     * Роль другого админа меняется свободно (админов остаётся достаточно).
     */
    public function test_admin_can_demote_another_admin(): void
    {
        $second = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->patchJson("/api/users/{$second->id}", ['role' => User::ROLE_USER])
            ->assertOk()
            ->assertJsonPath('data.role', User::ROLE_USER);

        $this->assertDatabaseHas('users', ['id' => $second->id, 'role' => User::ROLE_USER]);
    }

    /**
     * PATCH password: пароль меняется, в ответе не раскрывается.
     */
    public function test_admin_sets_new_password(): void
    {
        $target = User::factory()->create();

        $this->patchJson("/api/users/{$target->id}/password", ['password' => 'newpassword1'])
            ->assertOk()
            ->assertJsonMissing(['password']);

        $this->assertTrue(Hash::check('newpassword1', $target->fresh()->password));
        $this->patchJson("/api/users/{$target->id}/password", ['password' => 'short'])->assertUnprocessable();
    }

    /**
     * DELETE: отзывы уходят каскадом, диалоги остаются без автора.
     */
    public function test_delete_cascades_feedback_but_keeps_dialogs(): void
    {
        $target = User::factory()->create();
        $message = ChatMessage::factory()->for($target)->create();
        Feedback::factory()->for($message)->for($target)->create();

        $this->deleteJson("/api/users/{$target->id}")->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        $this->assertDatabaseCount('feedback', 0);
        $this->assertDatabaseHas('chat_messages', ['id' => $message->id, 'user_id' => null]);
    }

    /**
     * Гварды удаления: себя и последнего администратора удалить нельзя,
     * второго админа — можно.
     */
    public function test_cannot_delete_self(): void
    {
        $this->deleteJson('/api/users/'.auth()->id())
            ->assertUnprocessable()
            ->assertJsonPath('errors.user.0', 'Нельзя удалить собственную учётную запись.');

        $this->assertDatabaseHas('users', ['id' => auth()->id()]);
    }

    /**
     * Админа можно удалить, если besides него есть другой админ.
     */
    public function test_admin_can_delete_another_admin(): void
    {
        $second = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->deleteJson("/api/users/{$second->id}")->assertNoContent();
        $this->assertDatabaseMissing('users', ['id' => $second->id]);
    }

    /**
     * Куратор и обычный пользователь к управлению пользователями не допускаются.
     */
    public function test_curator_and_user_get_403(): void
    {
        $target = User::factory()->create();

        $this->actAsCurator();
        $this->getJson('/api/users')->assertStatus(403);
        $this->postJson('/api/users', [
            'name' => 'X', 'email' => 'x@kb.local', 'password' => 'password123', 'role' => 'user',
        ])->assertStatus(403);

        $this->actAsUser();
        $this->getJson('/api/users')->assertStatus(403);
        $this->deleteJson("/api/users/{$target->id}")->assertStatus(403);

        $this->assertDatabaseHas('users', ['id' => $target->id]);
    }

    /**
     * Страница /users: только админ, куратор уводит на главную.
     */
    public function test_only_admin_opens_users_page(): void
    {
        $this->get('/users')->assertOk();

        $this->actAsCurator();
        $this->get('/users')->assertRedirect('/');
    }
}
