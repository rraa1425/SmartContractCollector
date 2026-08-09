<?php

namespace App\Exceptions\Analysis;

use RuntimeException;

/**
 * Thrown by App\Services\Analysis\AnalysisRunService whenever a run cannot
 * be created/dispatched/cancelled/retried right now. Message is always a
 * safe, translated, user-facing string.
 */
class AnalysisRunException extends RuntimeException
{
}
