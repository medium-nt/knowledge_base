<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Настройка приложения: строковый ключ и json-значение.
 *
 * @property string $key
 * @property mixed $value
 */
class Setting extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'json'];
}
