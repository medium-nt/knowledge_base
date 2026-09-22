<?php

namespace App\Http\Resources;

use App\Models\Feedback;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Отзыв на ответ для UI: голос, комментарий и статус триажа.
 *
 * @property Feedback $resource
 */
final class FeedbackResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'vote' => (int) $this->resource->vote,
            'comment' => $this->resource->comment,
            'triage_status' => $this->resource->triage_status,
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
