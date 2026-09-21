<?php

namespace Database\Factories;

use App\Models\Collection;
use App\Models\Correction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Correction>
 */
class CorrectionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'collection_id' => Collection::factory(),
            'question' => $this->faker->sentence().'?',
            'aliases' => null,
            'answer_html' => '<p>'.$this->faker->paragraph().'</p>',
            'chunk_ids' => null,
            'question_embedding' => null,
            'is_active' => true,
            'created_by' => User::factory(),
        ];
    }

    /**
     * Неактивный (архивный) проверенный ответ.
     */
    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
