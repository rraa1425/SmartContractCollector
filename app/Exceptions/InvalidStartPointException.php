<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by App\Services\CollectorStartPointService whenever a block-scan
 * starting point cannot be resolved or validated (a "custom" block that is
 * not a positive integer, exceeds the network's real latest block, or the
 * latest block could not be verified at all). The message is always a
 * safe, translated, user-facing string — never raw internal detail.
 */
class InvalidStartPointException extends RuntimeException
{
}
