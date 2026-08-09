<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by App\Services\DatasetReleaseService whenever a release cannot be
 * created right now (invalid SemVer, duplicate version, dataset not
 * exportable). The message is always a safe, translated, user-facing
 * string — never raw internal detail.
 */
class DatasetReleaseException extends RuntimeException
{
}
