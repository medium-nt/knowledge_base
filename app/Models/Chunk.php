<?php

namespace App\Models;

use App\Casts\VectorCast;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pgvector\Vector;

/**
 * Фрагмент документа с эмбеддингом (строка векторного индекса pgvector).
 *
 * @property int $id
 * @property int $document_id
 * @property int $position
 * @property string $text
 * @property array|null $meta страница/раздел/заголовок для ссылки на источник
 * @property Vector|null $embedding
 */
class Chunk extends Model
{
    use HasFactory;

    protected $fillable = ['document_id', 'position', 'text', 'meta', 'embedding'];

    protected $casts = [
        'meta' => 'json',
        'embedding' => VectorCast::class,
    ];

    /**
     * Документ-владелец фрагмента.
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
