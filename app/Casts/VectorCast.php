<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Pgvector\Vector;

/**
 * Каст колонки vector (pgvector) ↔ объект Pgvector\Vector.
 * Свою обёртку держим вместо Vector::class из пакета: Laravel 13 инстанцирует
 * класс-каст без аргументов, а конструктор Vector требует значение.
 *
 * @implements CastsAttributes<Vector|null, Vector|string|array<float>|null>
 */
final class VectorCast implements CastsAttributes
{
    /**
     * Из БД (текст '[1,2,3]') в объект Vector.
     */
    public function get($model, string $key, $value, array $attributes): ?Vector
    {
        return $value === null ? null : new Vector($value);
    }

    /**
     * Из Vector/массива в строковое представление для БД.
     */
    public function set($model, string $key, $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return (string) ($value instanceof Vector ? $value : new Vector($value));
    }
}
