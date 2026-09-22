<?php

namespace App\Http\Resources;

use App\Models\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * База знаний для сайдбара UI: имя, слаг, счётчики документов
 * (всего / готовых к поиску).
 *
 * @property Collection $resource
 */
final class CollectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'slug' => $this->resource->slug,
            'name' => $this->resource->name,
            'description' => $this->resource->description,
            'system_prompt' => $this->resource->system_prompt,
            'documents_count' => (int) ($this->resource->documents_count ?? $this->resource->documents()->count()),
            'ready_documents_count' => (int) ($this->resource->ready_documents_count
                ?? $this->resource->documents()->where('status', 'ready')->count()),
        ];
    }
}
