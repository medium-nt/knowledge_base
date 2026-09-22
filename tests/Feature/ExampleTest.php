<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Главная страница отвечает 200 для залогиненного пользователя
     * (контур закрыт входом — гость уходит на /login).
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/')->assertStatus(200);
    }
}
