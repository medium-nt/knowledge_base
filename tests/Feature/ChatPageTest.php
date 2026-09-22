<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Главная страница «База знаний» рендерит каркас чата, данные догружает JS из API.
 */
final class ChatPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_renders_chat_page(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertViewIs('chat')
            ->assertSee('База знаний', false)
            ->assertSee('Базы знаний', false)
            ->assertSee('id="question"', false)
            ->assertSee('ИИ может ошибаться', false)
            ->assertSee('href="/curation"', false);
    }

    /**
     * Страница куратора: триаж и проверенные ответы.
     */
    public function test_curation_page_renders(): void
    {
        $this->get('/curation')
            ->assertOk()
            ->assertViewIs('curation')
            ->assertSee('Триаж', false)
            ->assertSee('Проверенные ответы', false)
            ->assertSee('id="corrForm"', false);
    }
}
