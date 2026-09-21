<?php

namespace App\Models;

use App\Casts\VectorCast;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pgvector\Vector;

/**
 * Проверенный ответ (слой самоисправления): канонический вопрос + ответ куратора,
 * отдаётся при семантическом совпадении вопроса ДО векторного поиска.
 *
 * @property int $id
 * @property int $collection_id
 * @property string $question
 * @property array|null $aliases переформулировки для матча
 * @property string $answer_html
 * @property array|null $chunk_ids фрагменты-обоснования
 * @property Vector|null $question_embedding
 * @property bool $is_active
 */
class Correction extends Model
{
    use HasFactory;

    protected $fillable = [
        'collection_id', 'question', 'aliases', 'answer_html', 'chunk_ids',
        'question_embedding', 'is_active', 'created_by',
    ];

    protected $casts = [
        'aliases' => 'json',
        'chunk_ids' => 'json',
        'question_embedding' => VectorCast::class,
        'is_active' => 'boolean',
    ];

    /**
     * База знаний, к которой относится проверенный ответ.
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /**
     * Куратор, создавший ответ.
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
