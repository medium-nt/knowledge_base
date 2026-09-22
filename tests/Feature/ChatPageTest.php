<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Главная страница «База знаний» рендерит каркас чата, данные догружает JS из API.
 * Кураторские ссылки и панель документов видны только ролям admin/curator.
 */
final class ChatPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Куратор видит чат, панель документов и ссылку на триаж.
     */
    public function test_home_renders_chat_page_for_curator(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CURATOR]));

        $this->get('/')
            ->assertOk()
            ->assertViewIs('chat')
            ->assertSee('База знаний', false)
            ->assertSee('Базы знаний', false)
            ->assertSee('id="question"', false)
            ->assertSee('ИИ может ошибаться', false)
            ->assertSee('href="/curation"', false)
            ->assertSee('id="docPanel"', false)
            ->assertSee('Выйти', false);
    }

    /**
     * Обычный пользователь видит чат без документов и триажа.
     */
    public function test_home_hides_curation_ui_from_plain_user(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/')
            ->assertOk()
            ->assertDontSee('href="/curation"', false)
            ->assertDontSee('href="/ai"', false)
            ->assertDontSee('id="docPanel"', false);
    }

    /**
     * Страница куратора: триаж и проверенные ответы.
     */
    public function test_curation_page_renders(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CURATOR]));

        $this->get('/curation')
            ->assertOk()
            ->assertViewIs('curation')
            ->assertSee('Триаж', false)
            ->assertSee('Проверенные ответы', false)
            ->assertSee('id="corrForm"', false);
    }
}
