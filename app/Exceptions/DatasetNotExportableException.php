<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by App\Services\ExportService whenever a dataset does not
 * currently qualify for export (not completed, its verification status is
 * "Needs Review", its verification_report.json is missing/unreadable, or
 * its on-disk output folder cannot be found for a ZIP build). The message
 * is always a safe, translated, user-facing string — never a raw path or
 * internal detail.
 */
class DatasetNotExportableException extends RuntimeException
{
}
