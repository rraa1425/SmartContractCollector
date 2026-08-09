<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by App\Services\DatasetDeletionService whenever a dataset does
 * not currently qualify for permanent deletion (still genuinely active, or
 * still has an associated row in the jobs table). The message is always a
 * safe, translated, user-facing string — never raw internal detail.
 */
class DatasetNotDeletableException extends RuntimeException
{
}
