<?php

namespace App\Http\Resources;

use App\Models\Correction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Проверенный ответ для UI куратора.
 *
 * @property Correction $resource
 */
final class CorrectionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'question' => $this->resource->question,
            'aliases' => $this->resource->aliases ?? [],
            'answer_html' => $this->resource->answer_html,
            'is_active' => (bool) $this->resource->is_active,
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
