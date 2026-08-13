<?php

return [

    /*
    |--------------------------------------------------------------------
    | Benchmark ZIP import limits
    |--------------------------------------------------------------------
    |
    | App\Services\Analysis\BenchmarkImportService rejects an import ZIP
    | outright if it exceeds either of these — a basic zip-bomb / runaway
    | upload guard, checked before extraction.
    */
    'benchmark_max_zip_size_bytes' => (int) env('ANALYSIS_BENCHMARK_MAX_ZIP_SIZE_BYTES', 209_715_200),
    'benchmark_max_zip_entries' => (int) env('ANALYSIS_BENCHMARK_MAX_ZIP_ENTRIES', 20_000),

    /*
    |--------------------------------------------------------------------
    | Default per-contract analysis timeout (seconds)
    |--------------------------------------------------------------------
    |
    | Used when a run's requested timeout is not overridden — see
    | App\Services\Analysis\AnalysisRunService (Phase 2 batch 3).
    */
    'default_contract_timeout_seconds' => (int) env('ANALYSIS_DEFAULT_CONTRACT_TIMEOUT_SECONDS', 180),

    /*
    |--------------------------------------------------------------------
    | Taxonomy mapping version
    |--------------------------------------------------------------------
    |
    | There is no per-row version column on `taxonomy_mappings` (Phase 2
    | batch 4) — this single string stands in for "which edition of the
    | SWC/DASP mapping table produced this release's normalized findings".
    | Bump it by hand whenever App\Models\TaxonomyMapping rows are meaningfully
    | changed (added/removed/re-categorized), never automatically. Recorded
    | on every App\Models\AnalysisRelease and folded into its fingerprint
    | (App\Services\Analysis\AnalysisReleaseFingerprintService).
    */
    'taxonomy_version' => env('ANALYSIS_TAXONOMY_VERSION', '1.0.0'),

    /*
    |--------------------------------------------------------------------
    | Analysis-tool process HOME directory override
    |--------------------------------------------------------------------
    |
    | Optional, empty by default. See App\Services\Analysis\
    | AnalysisProcessHomeResolver — when a web-server service account has
    | no usable HOME/USERPROFILE (a common cause of Python tools like
    | Slither raising "Could not determine home directory" only through
    | Apache/PHP-FPM, never from an interactive shell), set this to an
    | existing, readable directory the web server process can access.
    | Never assumed automatically; this is always an explicit, manual
    | admin decision.
    */
    'tool_home' => env('ANALYSIS_TOOL_HOME'),

    /*
    |--------------------------------------------------------------------
    | Analysis run "waiting longer than usual" threshold (seconds)
    |--------------------------------------------------------------------
    |
    | Purely a UI hint (App\Http\Controllers\AnalysisRunController::
    | status()/show(), same convention as config('imports.
    | queue_wait_warning_seconds')): if a run has been sitting at
    | status=queued for longer than this since it was created, the page
    | shows an advisory that the queue worker may not be running — it
    | never changes the run's actual status, and nothing is auto-retried.
    */
    'queue_wait_warning_seconds' => (int) env('ANALYSIS_QUEUE_WAIT_WARNING_SECONDS', 60),

    /*
    |--------------------------------------------------------------------
    | AnalyzeContractWithToolJob's WithoutOverlapping lock
    |--------------------------------------------------------------------
    |
    | contract_run_lock_expiry_seconds: a finite ceiling (never 0/forever)
    | on how long the per-analysis-contract-run lock can be held, kept
    | safely above the longest realistic single tool invocation
    | (default_contract_timeout_seconds above, or a tool/run's own
    | configured override) plus runner/DB overhead — so the lock can never
    | be mistaken as "stuck forever" while a real analysis is still
    | legitimately running, yet still recovers on its own (without any
    | admin action) if the worker process that held it dies outright.
    |
    | contract_run_lock_release_delay_seconds: how long a job that lost the
    | lock race (WithoutOverlapping did not acquire it — another execution
    | for the exact same contract-run is already in flight) waits before
    | its next automatic attempt. See that job's own $tries/backoff()
    | docblock for why this is never immediate.
    */
    'contract_run_lock_expiry_seconds' => (int) env('ANALYSIS_CONTRACT_RUN_LOCK_EXPIRY_SECONDS', 1200),
    'contract_run_lock_release_delay_seconds' => (int) env('ANALYSIS_CONTRACT_RUN_LOCK_RELEASE_DELAY_SECONDS', 15),

    /*
    |--------------------------------------------------------------------
    | Stale "running" analysis-contract-run recovery
    |--------------------------------------------------------------------
    |
    | App\Services\Analysis\StaleAnalysisContractRunRecovery only ever
    | recovers a contract-run sitting at status=running for at least this
    | long — comfortably above contract_run_lock_expiry_seconds above, so
    | a row can never be mistaken as stale while its own job's lock could
    | still legitimately be held. Never runs automatically; only
    | App\Console\Commands\RecoverStaleAnalysisRuns (an explicit admin
    | command) ever calls it — there is no scheduled task, no cron.
    */
    'stale_running_threshold_seconds' => (int) env('ANALYSIS_STALE_RUNNING_THRESHOLD_SECONDS', 1800),

];
