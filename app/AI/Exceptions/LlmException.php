<?php

namespace App\AI\Exceptions;

use RuntimeException;

/**
 * Ошибка драйвера LLM: транспорт, HTTP-статус, пустой или некорректный ответ API.
 */
class LlmException extends RuntimeException {}
