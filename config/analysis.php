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

];
