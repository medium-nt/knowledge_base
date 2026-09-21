<?php

namespace Database\Factories;

use App\Models\Chunk;
use App\Models\Document;
use Illuminate\Database\Eloquent\Factories\Factory;
use Pgvector\Vector;

/**
 * @extends Factory<Chunk>
 */
class ChunkFactory extends Factory
{
    public function definition(): array
    {
        return [
            'document_id' => Document::factory(),
            'position' => $this->faker->unique()->randomNumber(),
            'text' => implode("\n", $this->faker->paragraphs(2)),
            'meta' => ['page' => $this->faker->numberBetween(1, 40)],
            // Заглушка без вектора: на pgsql вектор проставляет пайплайн этапа 2.
            'embedding' => null,
        ];
    }

    /**
     * Фрагмент с заданным вектором (для векторных feature-тестов на pgsql).
     */
    public function withVector(array $vector): static
    {
        return $this->state(fn () => ['embedding' => new Vector($vector)]);
    }
}
