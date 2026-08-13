<?php

namespace App\Console\Commands;

use App\Services\Analysis\StaleAnalysisContractRunRecovery;
use Illuminate\Console\Command;

/**
 * Explicit, manually-triggered recovery for analysis_contract_runs rows
 * genuinely stuck at status=running — see App\Services\Analysis\
 * StaleAnalysisContractRunRecovery's own docblock for the full lifecycle
 * this backstops. Never runs automatically: no scheduled task, no cron —
 * an admin (or an operator at a terminal) always runs this by hand, after
 * confirming with --dry-run first.
 *
 * Read-only preview (changes nothing):
 *   php artisan analysis:recover-stale-runs --dry-run
 *
 * Real recovery (atomically transitions each genuinely stale row back to
 * pending — or to cancelled if its parent run was itself cancelled — and
 * re-dispatches through the normal batched pipeline):
 *   php artisan analysis:recover-stale-runs
 */
class RecoverStaleAnalysisRuns extends Command
{
    protected $signature = 'analysis:recover-stale-runs {--dry-run : List stale candidates without changing anything}';

    protected $description = 'Recover analysis_contract_runs rows stuck at status=running longer than the configured stale threshold';

    public function handle(StaleAnalysisContractRunRecovery $recovery): int
    {
        $thresholdSeconds = (int) config('analysis.stale_running_threshold_seconds');
        $this->line("Stale threshold: {$thresholdSeconds}s (config: analysis.stale_running_threshold_seconds)");

        $candidates = $recovery->staleCandidates();

        if ($candidates->isEmpty()) {
            $this->info('No stale running contract-runs found.');

            return self::SUCCESS;
        }

        $this->line("Found {$candidates->count()} stale candidate(s):");
        foreach ($candidates as $candidate) {
            $ageSeconds = $candidate->started_at?->diffInSeconds(now(), true);
            $this->line("  #{$candidate->id} (analysis_run_id={$candidate->analysis_run_id}) running since {$candidate->started_at?->toDateTimeString()} (~{$ageSeconds}s)");
        }

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->info('Dry run only — nothing was changed. Re-run without --dry-run to recover these.');

            return self::SUCCESS;
        }

        $result = $recovery->recoverStale();

        $this->newLine();
        $this->info('Recovered to pending: '.count($result['recovered']).' ('.implode(', ', $result['recovered']).')');

        if (! empty($result['cancelled'])) {
            $this->info('Recovered to cancelled (parent run was cancelled): '.count($result['cancelled']).' ('.implode(', ', $result['cancelled']).')');
        }

        if (! empty($result['skipped_active'])) {
            $this->warn('Skipped (a queued/reserved job still exists for these — left untouched): '.count($result['skipped_active']).' ('.implode(', ', $result['skipped_active']).')');
        }

        $this->info('Analysis runs re-dispatched: '.count($result['runs_resumed']).' ('.implode(', ', $result['runs_resumed']).')');

        return self::SUCCESS;
    }
}
