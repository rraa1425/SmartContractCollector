<?php

return [

    /*
    |--------------------------------------------------------------------
    | Default requested contract count
    |--------------------------------------------------------------------
    |
    | Not currently pre-filled into the create-Dataset form (the field is
    | left blank for the user to enter explicitly); kept here as the single
    | documented "normal" value and as a safe fallback if a future feature
    | needs one.
    */
    'default_target_count' => (int) env('COLLECTOR_DEFAULT_TARGET_COUNT', 5),

    /*
    |--------------------------------------------------------------------
    | Maximum requested contract count
    |--------------------------------------------------------------------
    |
    | Hard ceiling enforced server-side in CollectorController's validation
    | rules, and mirrored in the create/edit forms' `max` attribute and
    | helper text. This used to be a hardcoded "temporary testing" constant
    | (CollectorController::TEST_MAX_TARGET_COUNT = 5) — raising it here
    | (via COLLECTOR_MAX_TARGET_COUNT) is now the only way to change the
    | limit; there is no other hardcoded copy of it left in validation.
    */
    'max_target_count' => (int) env('COLLECTOR_MAX_TARGET_COUNT', 1000),

    /*
    |--------------------------------------------------------------------
    | Collector process/job timeout (seconds)
    |--------------------------------------------------------------------
    |
    | Ceiling passed to both RunCollectorJob's own $timeout (the queue
    | worker kills the job if it runs longer than this) and to
    | CollectorService::start()'s Process timeout (the collector.py child
    | process is killed if it runs longer than this).
    |
    | Deliberately NOT auto-scaled from target_count: how long a run of N
    | contracts actually takes depends on live Etherscan/chain conditions
    | (block activity, API latency, rate-limit backoff) that cannot be
    | predicted from N alone, so a formula here would just be a different
    | kind of guess. Raising max_target_count well above what has been
    | verified to complete within the default 3600s should be paired with
    | raising this value (and the queue worker's own --timeout, see
    | `php artisan collector:windows-worker` / `collector:supervisor-config`)
    | to match, based on real observed run times — not a formula.
    */
    'process_timeout_seconds' => (int) env('COLLECTOR_PROCESS_TIMEOUT_SECONDS', 3600),

];
