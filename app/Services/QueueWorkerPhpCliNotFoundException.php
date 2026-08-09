<?php

namespace App\Services;

use RuntimeException;

/**
 * Thrown by QueueWorkerPhpCliDetector/QueueWorkerInstaller when no real PHP
 * CLI executable (php.exe / php-cgi.exe) could be found — a distinct type
 * from a generic RuntimeException so App\Services\QueueWorkerUiStatusService
 * can map it to its own specific, safe message ("تعذر العثور على PHP CLI
 * المطلوب لتشغيل Queue Worker.") instead of the generic install-failed one.
 */
final class QueueWorkerPhpCliNotFoundException extends RuntimeException
{
}
