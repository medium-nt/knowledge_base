<?php

namespace App\Http\Resources;

use App\Models\ChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Реплика диалога для UI: ответ, источники, бейдж «Проверенный ответ»
 * (is_verified), флаг низкой релевантности и метаданные запроса.
 *
 * @property ChatMessage $resource
 */
final class ChatMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'session_id' => $this->resource->session_id,
            'question' => $this->resource->question,
            'answer' => $this->resource->answer,
            'sources' => $this->resource->sources ?? [],
            'is_verified' => (bool) $this->resource->is_verified,
            'low_confidence' => (bool) $this->resource->low_confidence,
            'correction_id' => $this->resource->correction_id,
            'model' => $this->resource->model,
            'latency_ms' => $this->resource->latency_ms,
            'error' => $this->resource->error,
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
