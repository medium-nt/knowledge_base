<?php

namespace Database\Factories;

use App\Models\Collection;
use App\Models\Document;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'collection_id' => Collection::factory(),
            'original_name' => $this->faker->words(2, true).'.pdf',
            'mime' => 'application/pdf',
            'path' => 'documents/'.$this->faker->uuid().'.pdf',
            'checksum' => hash('sha256', $this->faker->unique()->text()),
            'status' => Document::STATUS_READY,
            'version' => 1,
            'error' => null,
        ];
    }

    /**
     * Документ в статусе ошибки индексации.
     */
    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => Document::STATUS_FAILED,
            'error' => 'Не удалось извлечь текст',
        ]);
    }
}
