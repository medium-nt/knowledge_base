<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Фидбек на ответ (порт smt_ai_chat_feedback из 05kbm) со статусом триажа.
 *
 * @property int $id
 * @property int $chat_message_id
 * @property int $user_id
 * @property int $vote 1 = полезно, -1 = неточно
 * @property string|null $comment
 * @property string $triage_status new|dismissed|resolved
 */
class Feedback extends Model
{
    use HasFactory;

    public const STATUS_NEW = 'new';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_RESOLVED = 'resolved';

    protected $fillable = ['chat_message_id', 'user_id', 'vote', 'comment', 'triage_status', 'triaged_by', 'triaged_at'];

    /**
     * Ответ, к которому оставлен фидбек.
     */
    public function chatMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class);
    }

    /**
     * Автор фидбека.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
