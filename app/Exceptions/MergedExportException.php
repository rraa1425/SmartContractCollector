<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by App\Services\MergedExportService whenever a merged-export
 * request cannot proceed (no datasets selected, too many selected, an
 * id that does not exist or is not currently exportable, or an unknown
 * deduplication policy). The message is always a safe, translated,
 * user-facing string — never a raw path, id list details beyond what the
 * user already submitted, or internal exception text.
 */
class MergedExportException extends RuntimeException
{
}
