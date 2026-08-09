<?php

namespace App\Exceptions\Analysis;

use RuntimeException;

/**
 * Thrown by App\Services\Analysis\BenchmarkImportService whenever a
 * benchmark ZIP cannot be imported (invalid manifest, unsafe path,
 * duplicate key/external id, missing files). Message is always a safe,
 * translated, user-facing string — never raw internal detail.
 */
class BenchmarkImportException extends RuntimeException
{
}
