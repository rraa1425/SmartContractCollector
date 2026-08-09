<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by App\Services\Imports\DatasetZipInspector and
 * App\Services\Imports\ImportRecordCollector whenever an uploaded ZIP fails
 * validation (corrupt archive, too large, a path-traversal/symlink entry,
 * no dataset.json/dataset.csv found, invalid encoding, ...) or preview
 * cannot otherwise proceed. The message is always a safe, translated,
 * user-facing string — never raw internal detail (no filesystem path, no
 * PHP exception text).
 */
class InvalidDatasetZipException extends RuntimeException
{
}
