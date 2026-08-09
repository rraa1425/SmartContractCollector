<?php

return [

    /*
    |--------------------------------------------------------------------
    | Maximum uploaded ZIP size (bytes)
    |--------------------------------------------------------------------
    |
    | Enforced both by the upload validation rule
    | (App\Http\Controllers\ImportSessionController) and, defensively, by
    | App\Services\Imports\DatasetZipInspector before it even opens the
    | file with ZipArchive. Also bounded in practice by PHP's own
    | upload_max_filesize/post_max_size ini settings, which this value
    | cannot override.
    */
    'max_zip_size_bytes' => (int) env('IMPORT_MAX_ZIP_SIZE_BYTES', 524_288_000),

    /*
    |--------------------------------------------------------------------
    | Maximum number of entries inside the ZIP
    |--------------------------------------------------------------------
    |
    | A guard against an archive with an unreasonable number of tiny
    | entries (a cheap way to exhaust disk inodes / extraction time)
    | independent of the overall archive size. Deliberately NOT the same
    | thing as a limit on the number of *contracts* — one contract can
    | easily span 3+ entries (abi.json, bytecode.hex, one-or-more .sol
    | files under sources/), so a 1000-contract dataset can legitimately
    | contain well over 5000 entries. Use max_import_contracts_per_batch
    | below to bound contracts; use this only to bound raw ZIP entries.
    */
    'max_zip_entries' => (int) env('IMPORT_MAX_ZIP_ENTRIES', 25_000),

    /*
    |--------------------------------------------------------------------
    | Maximum uncompressed size of any single entry (bytes)
    |--------------------------------------------------------------------
    |
    | A basic zip-bomb guard: rejects the archive outright if any single
    | entry claims an uncompressed size above this, checked from the
    | ZIP's central directory before anything is extracted.
    */
    'max_entry_size_bytes' => (int) env('IMPORT_MAX_ENTRY_SIZE_BYTES', 20 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------
    | Maximum total uncompressed size of the whole archive (bytes)
    |--------------------------------------------------------------------
    |
    | Summed from every entry's uncompressed size in the ZIP's central
    | directory before any extraction happens — a zip-bomb guard against
    | many small compressed entries that would together decompress to an
    | unreasonable amount of disk space, which max_entry_size_bytes alone
    | (a per-entry cap) would not catch.
    */
    'max_uncompressed_size_bytes' => (int) env('IMPORT_MAX_UNCOMPRESSED_SIZE_BYTES', 2_147_483_648),

    /*
    |--------------------------------------------------------------------
    | Maximum contracts imported per batch
    |--------------------------------------------------------------------
    |
    | App\Services\Imports\ImportSessionBatchService imports at most this
    | many valid, non-duplicate contracts into a single new Dataset per
    | batch run. A larger import session simply produces more batches
    | (Dataset rows), each independently reviewable/exportable/deletable —
    | see App\Jobs\ImportDatasetBatchJob.
    */
    'max_import_contracts_per_batch' => (int) env('IMPORT_MAX_CONTRACTS_PER_BATCH', 1000),

    /*
    |--------------------------------------------------------------------
    | Temporary ZIP / staging retention (hours)
    |--------------------------------------------------------------------
    |
    | How long an import session's uploaded ZIP and extracted staging
    | folder (storage/app/imports/sessions/{id}/) are kept after the
    | session reaches a terminal state (completed/failed/cancelled),
    | before `php artisan imports:cleanup` is allowed to delete them. A
    | still-active session's files are never deleted regardless of age.
    */
    'temporary_zip_retention_hours' => (int) env('IMPORT_TEMP_ZIP_RETENTION_HOURS', 24),

    /*
    |--------------------------------------------------------------------
    | Queue-wait warning threshold (seconds)
    |--------------------------------------------------------------------
    |
    | Purely a UI hint (App\Http\Controllers\ImportSessionController::
    | status()/show()): if a session has been sitting at status=uploaded
    | for longer than this since preview_dispatched_at, the page shows an
    | advisory that the queue worker may not be running — it never changes
    | the session's actual status, and nothing is auto-cancelled.
    */
    'queue_wait_warning_seconds' => (int) env('IMPORT_QUEUE_WAIT_WARNING_SECONDS', 120),

];
