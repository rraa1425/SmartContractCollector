<?php

namespace App\Exceptions\Analysis;

use RuntimeException;

/**
 * Thrown by App\Jobs\Analysis\AnalyzeContractWithToolJob::handle() when it
 * is asked to start from anything other than a genuinely fresh state —
 * the target App\Models\AnalysisContractRun row is missing entirely, or it
 * is sitting at a non-terminal status (status=running) that this exact
 * execution never itself produced.
 *
 * Deliberately never thrown for an already-terminal row (succeeded/
 * failed/skipped/cancelled) — a duplicate delivery of an already-finished
 * job is a normal, expected idempotent no-op (see the database queue's
 * retry_after race described in that job's own handle() docblock), not an
 * anomaly worth surfacing.
 *
 * Always caught by that same job's failed() and never used to overwrite
 * the analysis_contract_runs row — this execution never owned it (never
 * performed its own pending->running transition), so there is nothing to
 * roll back. The only effect of this exception is that Laravel records the
 * queue job itself as failed (visible in failed_jobs/logs) instead of the
 * previous behavior of a job silently returning and reporting false
 * success.
 */
class AnalysisContractRunNotStartableException extends RuntimeException
{
}
