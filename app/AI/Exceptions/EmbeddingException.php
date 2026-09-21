<?php

namespace App\AI\Exceptions;

use RuntimeException;

/**
 * Ошибка драйвера эмбеддингов: транспорт, HTTP-статус, пустой вектор.
 */
class EmbeddingException extends RuntimeException {}
