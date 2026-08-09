<?php

namespace App\Exceptions\Analysis;

use RuntimeException;

/**
 * Thrown by App\Services\Analysis\AnalysisReleaseService whenever a release
 * cannot be created/built right now (a publishability check failed, a
 * duplicate version, etc). Message is always a safe, translated,
 * user-facing string.
 */
class AnalysisReleaseException extends RuntimeException
{
}
