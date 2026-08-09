<?php

namespace App\Exceptions\Analysis;

use RuntimeException;

/**
 * Thrown by App\Services\Analysis\AdjudicationService whenever a decision
 * cannot be recorded right now (missing rationale, an unauthorized attempt
 * to reopen an already-final decision, etc). Message is always a safe,
 * translated, user-facing string.
 */
class AdjudicationException extends RuntimeException
{
}
