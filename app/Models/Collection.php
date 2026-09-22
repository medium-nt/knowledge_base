<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * База знаний: изолированный набор документов и проверенных ответов.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $system_prompt
 */
class Collection extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'slug', 'description', 'system_prompt'];

    /**
     * Документы базы.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Поиск базы по slug или id (аргумент CLI/роута: «reglamenty» или «42»).
     * Цифровой идентификатор сначала пробуется как id, затем как slug.
     */
    public static function findByIdentifier(string $identifier): ?self
    {
        if (ctype_digit($identifier)) {
            return self::query()->where('id', (int) $identifier)->first()
                ?? self::query()->where('slug', $identifier)->first();
        }

        return self::query()->where('slug', $identifier)->first();
    }

    /**
     * Проверенные ответы базы.
     */
    public function corrections(): HasMany
    {
        return $this->hasMany(Correction::class);
    }

    /**
     * Диалоги по базе.
     */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * Свободный slug для новой базы: транслит имени (ru), при коллизии —
     * числовой суффикс («reglamenty-2»).
     */
    public static function generateSlug(string $name): string
    {
        $base = Str::slug($name, '-', 'ru');
        if ($base === '') {
            $base = 'baza';
        }

        $slug = $base;
        $suffix = 2;
        while (self::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
