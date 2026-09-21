<?php

namespace App\AI\Drivers\Fakes;

use App\Contracts\EmbeddingDriver;

/**
 * Фейковый драйвер эмбеддингов для тестов: детерминированные векторы
 * (хэш текста → размерность), без сети.
 */
final class FakeEmbeddingDriver implements EmbeddingDriver
{
    public function __construct(
        private readonly array $config = [],
        private readonly int $dim = 8,
    ) {}

    /**
     * Детерминированный вектор из хэша текста: одинаковый текст — одинаковый вектор.
     *
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    public function embed(array $texts): array
    {
        return array_map(function (string $text): array {
            $vector = [];
            $hash = md5($text);
            for ($i = 0; $i < $this->dim; $i++) {
                $vector[] = ((int) (hexdec($hash[$i % 32]) % 10) - 4.5) / 10;
            }

            return $vector;
        }, $texts);
    }

    /**
     * Заданная в конструкторе размерность.
     */
    public function dimension(): int
    {
        return $this->dim;
    }
}
