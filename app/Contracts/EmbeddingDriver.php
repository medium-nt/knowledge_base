<?php

namespace App\Contracts;

use App\AI\Exceptions\EmbeddingException;

/**
 * Драйвер эмбеддингов. Пространства векторов разных моделей несовместимы:
 * смена драйвера требует переиндексации базы (pgvector-колонка фиксированной размерности).
 */
interface EmbeddingDriver
{
    /**
     * Эмбеддинг батча текстов. Порядок результата соответствует порядку входа.
     *
     * @param  list<string>  $texts  тексты (каждый уже обрезан по лимиту на стороне вызова)
     * @return list<list<float>> векторы той же размерности, что и dimension()
     *
     * @throws EmbeddingException при ошибке транспорта или ответа API
     */
    public function embed(array $texts): array;

    /**
     * Размерность вектора активной модели (GigaChat Embeddings — 1024).
     */
    public function dimension(): int;
}
