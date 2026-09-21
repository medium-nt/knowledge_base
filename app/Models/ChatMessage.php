<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Реплика диалога: вопрос, ответ, снимок использованных источников, расход токенов
 * и стоимость, флаги самоисправления. Порт smt_ai_chat_log из 05kbm + расширение.
 *
 * @property int $id
 * @property string|null $session_id
 * @property int|null $collection_id
 * @property int|null $user_id
 * @property string $question
 * @property string|null $answer
 * @property array|null $sources снимок [{chunk_id, document_id, label, score}]
 * @property bool $is_verified
 * @property bool $low_confidence
 */
class ChatMessage extends Model
{
    use HasFactory;

    protected $fillable = [
        'session_id', 'collection_id', 'user_id', 'question', 'answer', 'sources',
        'tokens_prompt', 'tokens_completion', 'tokens_total', 'cost',
        'provider', 'model', 'latency_ms', 'error',
        'is_verified', 'correction_id', 'low_confidence',
    ];

    protected $casts = [
        'sources' => 'json',
        'is_verified' => 'boolean',
        'low_confidence' => 'boolean',
    ];

    /**
     * База знаний, по которой шёл диалог.
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /**
     * Пользователь, задавший вопрос.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Проверенный ответ, которым отвечен вопрос (если is_verified).
     */
    public function correction(): BelongsTo
    {
        return $this->belongsTo(Correction::class);
    }

    /**
     * Фидбек на ответ (один на ответ).
     */
    public function feedback(): HasOne
    {
        return $this->hasOne(Feedback::class);
    }
}
