<?php

namespace App\Services\Ingestion;

use RuntimeException;

/**
 * Ошибка пайплайна загрузки документа: неподдерживаемый формат,
 * отсутствие файла, пустой текст после парсинга, дубликат в базе.
 */
final class IngestionException extends RuntimeException {}
