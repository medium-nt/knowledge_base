<?php

namespace Database\Factories;

use App\Models\ChatMessage;
use App\Models\Collection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChatMessage>
 */
class ChatMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'session_id' => $this->faker->uuid(),
            'collection_id' => Collection::factory(),
            'user_id' => User::factory(),
            'question' => $this->faker->sentence().'?',
            'answer' => $this->faker->paragraph(),
            'sources' => null,
            'tokens_prompt' => $this->faker->numberBetween(100, 2000),
            'tokens_completion' => $this->faker->numberBetween(50, 800),
            'tokens_total' => fn (array $attrs) => $attrs['tokens_prompt'] + $attrs['tokens_completion'],
            'cost' => 0.0142,
            'provider' => 'gigachat',
            'model' => 'GigaChat',
            'latency_ms' => $this->faker->numberBetween(800, 4000),
            'error' => null,
            'is_verified' => false,
            'correction_id' => null,
            'low_confidence' => false,
        ];
    }

    /**
     * Ответ из проверенных (Correction).
     */
    public function verified(): static
    {
        return $this->state(fn () => ['is_verified' => true]);
    }

    /**
     * Ответ с авто-флагом низкой релевантности (кандидат в триаж).
     */
    public function lowConfidence(): static
    {
        return $this->state(fn () => ['low_confidence' => true]);
    }
}
