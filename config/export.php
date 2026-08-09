<?php

return [

    /*
    |--------------------------------------------------------------------
    | Maximum datasets per merged export
    |--------------------------------------------------------------------
    |
    | App\Http\Controllers\MergedExportController rejects a merge request
    | (server-side, regardless of what the UI shows) selecting more than
    | this many datasets. A safety bound on how much a single CSV/JSON/ZIP
    | build can be asked to do at once.
    */
    'merged_max_datasets' => (int) env('MERGED_EXPORT_MAX_DATASETS', 50),

    /*
    |--------------------------------------------------------------------
    | Merged ZIP temporary file retention (hours)
    |--------------------------------------------------------------------
    |
    | Merged ZIP archives are built under storage/app/exports/tmp/ and
    | deleted immediately after being streamed back
    | (deleteFileAfterSend(true)). This is only a safety net for a request
    | that never finished sending (e.g. the process was killed mid-response)
    | — `php artisan exports:cleanup` deletes anything left in that folder
    | older than this many hours. CSV/JSON merged exports never touch disk
    | at all (streamed directly), so this setting only affects the ZIP
    | format.
    */
    'merged_temp_retention_hours' => (int) env('MERGED_EXPORT_TEMP_RETENTION_HOURS', 2),

];
