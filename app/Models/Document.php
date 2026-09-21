<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Документ в базе знаний и статус его индексации.
 *
 * @property int $id
 * @property int $collection_id
 * @property string $original_name
 * @property string $mime
 * @property string $path
 * @property string $checksum
 * @property string $status queued|parsing|embedding|ready|failed
 * @property int $version
 * @property string|null $error
 */
class Document extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PARSING = 'parsing';

    public const STATUS_EMBEDDING = 'embedding';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'collection_id', 'original_name', 'mime', 'path', 'checksum',
        'status', 'version', 'error',
    ];

    /**
     * База знаний, к которой принадлежит документ.
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /**
     * Фрагменты документа (пересоздаются при замене версии).
     */
    public function chunks(): HasMany
    {
        return $this->hasMany(Chunk::class);
    }
}
