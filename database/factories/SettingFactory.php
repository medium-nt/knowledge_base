<?php

namespace Database\Factories;

use App\Models\Setting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Setting>
 */
class SettingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'key' => 'ai.'.$this->faker->unique()->word(),
            'value' => ['driver' => $this->faker->randomElement(['gigachat', 'openai-compatible'])],
        ];
    }
}
