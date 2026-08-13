<?php

use App\Http\Controllers\Admin\AnalysisOperationsController;
use App\Http\Controllers\Admin\AnalysisToolsController;
use App\Http\Controllers\Admin\BenchmarkDatasetsController;
use App\Http\Controllers\Admin\ContractAnalysisController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DatasetAnalysisController;
use App\Http\Controllers\AnalysisReleaseController;
use App\Http\Controllers\AnalysisResultsController;
use App\Http\Controllers\AnalysisRunController;
use App\Http\Controllers\Admin\DatasetsController;
use App\Http\Controllers\Admin\MembersController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Admin\ImportSessionsController;
use App\Http\Controllers\Admin\QueueWorkerController as AdminQueueWorkerController;
use App\Http\Controllers\CollectorController;
use App\Http\Controllers\ConflictQueueController;
use App\Http\Controllers\ContractAnalysisReportController;
use App\Http\Controllers\DatasetDocumentationController;
use App\Http\Controllers\DatasetReleaseController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\DashboardController as HomeDashboardController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\ImportSessionController;
use App\Http\Controllers\JoinController;
use App\Http\Controllers\LogsController;
use App\Http\Controllers\MergedExportController;
use App\Http\Controllers\QualityReportController;
use App\Http\Controllers\QueueWorkerController;
use App\Http\Controllers\ResultsController;
use App\Http\Controllers\ToolValidationController;
use App\Http\Controllers\VerificationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The Dashboard ("الرئيسية") is the homepage after login — a summary +
// links only (see App\Http\Controllers\DashboardController /
// App\Services\DashboardService), never a replacement for the specialized
// pages below. Members-only: EnsureUserIsAdmin's own defensive is_active
// re-check pattern is mirrored inside the controller itself.
Route::middleware('auth')->get('/', [HomeDashboardController::class, 'index'])->name('dashboard');

// Results keeps its existing route name (results.index) so every existing
// Blade/test reference — none of which hardcode "/" — keeps working
// unchanged; only the URL it is mounted at moves, from "/" to "/results".
Route::get('/results', [ResultsController::class, 'index'])->name('results.index');

// Contract details — the page every "View" button (results table,
// verification report) links to. Bound by the numeric Contract id via
// Route Model Binding, never by an on-chain address taken from user input.
// The download routes below never accept a raw filesystem path: {index} is
// only ever used to look up an entry already registered in that specific
// contract's own source_files list (see App\Services\ContractFileService).
// Public at the same access level as /, /verify, and /export (no auth
// middleware) — the same permission model already used by the results page
// these links come from.
Route::get('/contracts/{contract}', [ContractController::class, 'show'])->name('contracts.show');
Route::get('/contracts/{contract}/source/{index}', [ContractController::class, 'downloadSource'])
    ->whereNumber('index')
    ->name('contracts.source.download');
Route::get('/contracts/{contract}/abi', [ContractController::class, 'downloadAbi'])->name('contracts.abi.download');
Route::get('/contracts/{contract}/bytecode', [ContractController::class, 'downloadBytecode'])->name('contracts.bytecode.download');

Route::get('/collect', [CollectorController::class, 'create'])->name('collect.index');
Route::post('/collect', [CollectorController::class, 'store'])->name('collect.store');
Route::get('/collect/{dataset}/edit', [CollectorController::class, 'edit'])->name('collect.edit');
Route::put('/collect/{dataset}', [CollectorController::class, 'update'])->name('collect.update');
Route::delete('/collect/{dataset}', [CollectorController::class, 'destroy'])->name('collect.destroy');
Route::post('/collect/{dataset}/start', [CollectorController::class, 'start'])->name('collect.start');
Route::post('/collect/{dataset}/cancel', [CollectorController::class, 'cancel'])->name('collect.cancel');
Route::get('/collect/{dataset}/status', [CollectorController::class, 'status'])->name('collect.status');
Route::get('/collect/{dataset}', [CollectorController::class, 'show'])->name('collect.show');

// quality_report.json download — same access level as the rest of
// /collect and /export (no auth required); see App\Services\
// QualityReportService. Regeneration (admin-only) lives in the `admin`
// middleware group below.
Route::get('/collect/{dataset}/quality-report', [QualityReportController::class, 'download'])->name('quality-report.download');

// schema.json / datasheet.md downloads — same access level as above. See
// App\Services\DatasetSchemaService / App\Services\DatasetDatasheetGenerator.
Route::get('/collect/{dataset}/schema.json', [DatasetDocumentationController::class, 'downloadSchema'])->name('dataset.schema.download');
Route::get('/collect/{dataset}/datasheet', [DatasetDocumentationController::class, 'downloadDatasheet'])->name('dataset.datasheet.download');

// Release package download — same access level as above (no auth); only
// ever serves a `released` release's ZIP (see
// App\Http\Controllers\DatasetReleaseController::download()). Creating and
// retrying a release are admin-only, in the `admin` middleware group below.
Route::get('/dataset-releases/{release}/download', [DatasetReleaseController::class, 'download'])->name('dataset-releases.download');

// Phase 2 batch 7 — analysis release package download. Same public access
// level as above; creating/retrying is admin-only, in the `admin`
// middleware group below. See App\Services\Analysis\AnalysisReleaseService.
Route::get('/analysis-releases/{release}/download', [AnalysisReleaseController::class, 'download'])->name('analysis-releases.download');

// Importing a previously-collected Dataset from a ZIP upload — entirely
// separate from the block-scan flow above: no CollectorService, no Python
// process. This is the single official path (an ImportSession, previewed
// and then imported batch by batch — see App\Services\Imports\*); there is
// no synchronous single-shot alternative anywhere in the app.
Route::post('/import-sessions', [ImportSessionController::class, 'store'])
    ->middleware('throttle:import-session-upload')
    ->name('import-sessions.store');
Route::get('/import-sessions/{importSession}', [ImportSessionController::class, 'show'])->name('import-sessions.show');
Route::get('/import-sessions/{importSession}/status', [ImportSessionController::class, 'status'])->name('import-sessions.status');
Route::post('/import-sessions/{importSession}/batches/next', [ImportSessionController::class, 'startBatch'])->name('import-sessions.batches.next');
Route::post('/import-sessions/{importSession}/batches/all', [ImportSessionController::class, 'importAll'])->name('import-sessions.batches.all');
Route::post('/import-sessions/{importSession}/retry', [ImportSessionController::class, 'retry'])->name('import-sessions.retry');
Route::post('/import-sessions/{importSession}/cancel', [ImportSessionController::class, 'cancel'])->name('import-sessions.cancel');

Route::get('/verify', [VerificationController::class, 'index'])->name('verify.index');
Route::get('/verify/{dataset}', [VerificationController::class, 'show'])->name('verify.show');

// Phase 2 — "التحقق من الأدوات": real, measured Precision/Recall/F1 per
// tool per benchmark (never a claim of general tool trustworthiness). Same
// access level as /verify — no auth required.
Route::get('/tool-validation', [ToolValidationController::class, 'index'])->name('tool-validation.index');
Route::get('/tool-validation/{benchmarkDataset}', [ToolValidationController::class, 'show'])->name('tool-validation.show');
Route::get('/tool-validation-reports/{report}/download.json', [ToolValidationController::class, 'downloadJson'])->name('tool-validation.download-json');
Route::get('/tool-validation-reports/{report}/download.csv', [ToolValidationController::class, 'downloadCsv'])->name('tool-validation.download-csv');

// One AnalysisRun's status/results page ("حالة التحليل" — reached from
// "تحليل العقد" on /verify/{dataset} and /contracts/{contract}, and from the
// Dataset "التحليل الأمني" tab) — same public access level as above; only
// starting a run is admin-gated (Admin\ContractAnalysisController /
// Admin\DatasetAnalysisController below).
Route::get('/analysis-runs/{run}', [AnalysisRunController::class, 'show'])->name('analysis-runs.show');

// One contract's canonical cross-tool report. It aggregates the latest
// current-source result per operational tool while each AnalysisRun remains
// independently available below as immutable execution history.
Route::get('/contracts/{contract}/analysis-report', [ContractAnalysisReportController::class, 'show'])
    ->name('contract-analysis-reports.show');

// Safe, read-only JSON status snapshot polled by the page above's own JS
// only while the run is still queued/running (same public access level and
// same fields already shown on the page — never anything more; see
// AnalysisRunController::status()). Same convention as GET /collect/
// {dataset}/status and GET /import-sessions/{importSession}/status: a
// plain unauthenticated GET, no throttle, since it is a pure read scoped by
// route model binding.
Route::get('/analysis-runs/{run}/status', [AnalysisRunController::class, 'status'])->name('analysis-runs.status');

// Raw tool output for one contract-run — same public access level as above.
Route::get('/analysis-contract-runs/{contractRun}/raw', [AnalysisRunController::class, 'downloadRawOutput'])->name('analysis-contract-runs.download-raw');

// Phase 2 batch 4 — "نتائج التحليل": every normalized finding, filterable.
// Same public access level as above.
Route::get('/analysis-results', [AnalysisResultsController::class, 'index'])->name('analysis-results.index');
Route::get('/analysis-results/export.csv', [AnalysisResultsController::class, 'exportCsv'])->name('analysis-results.export-csv');
Route::get('/analysis-results/export.json', [AnalysisResultsController::class, 'exportJson'])->name('analysis-results.export-json');

// Phase 2 batch 6 — "قائمة النزاعات": every App\Models\ConflictQueueItem
// built by App\Services\Analysis\AgreementRecordService. Same public
// access level as /tool-validation and /analysis-results above; the
// assign/adjudicate actions below are auth-gated per-request inside
// App\Http\Controllers\ConflictQueueController itself (admin vs. a
// specifically-granted reviewer — see App\Models\User::canAdjudicate()).
Route::get('/conflict-queue', [ConflictQueueController::class, 'index'])->name('conflict-queue.index');
Route::get('/conflict-queue/{conflictQueueItem}', [ConflictQueueController::class, 'show'])->name('conflict-queue.show');

Route::middleware('auth')->group(function () {
    Route::post('/conflict-queue/{conflictQueueItem}/assign', [ConflictQueueController::class, 'assign'])
        ->middleware('throttle:conflict-queue-adjudicate')
        ->name('conflict-queue.assign');
    Route::post('/conflict-queue/{conflictQueueItem}/adjudicate', [ConflictQueueController::class, 'adjudicate'])
        ->middleware('throttle:conflict-queue-adjudicate')
        ->name('conflict-queue.adjudicate');
});

Route::get('/export', [ExportController::class, 'index'])->name('export.index');
Route::get('/export/{dataset}/csv', [ExportController::class, 'csv'])->name('export.csv');
Route::get('/export/{dataset}/json', [ExportController::class, 'json'])->name('export.json');
Route::get('/export/{dataset}/zip', [ExportController::class, 'zip'])->name('export.zip');

// Merge mode on the same /export page (App\Http\Controllers\
// MergedExportController) — combine several completed, verified datasets
// into one CSV/JSON/ZIP. Same access level as the rest of /export (no
// auth required); throttled since each request does real streaming/ZIP
// work, unlike a plain page view.
Route::post('/export/merged/select-all-ready', [MergedExportController::class, 'selectAllReady'])
    ->name('export.merged.select-all-ready');
Route::post('/export/merged/csv', [MergedExportController::class, 'csv'])
    ->middleware('throttle:merged-export')
    ->name('export.merged.csv');
Route::post('/export/merged/json', [MergedExportController::class, 'json'])
    ->middleware('throttle:merged-export')
    ->name('export.merged.json');
Route::post('/export/merged/zip', [MergedExportController::class, 'zip'])
    ->middleware('throttle:merged-export')
    ->name('export.merged.zip');

Route::get('/logs', [LogsController::class, 'index'])->name('logs.index');

Route::middleware('auth')->group(function () {
    Route::get('/account', [AccountController::class, 'edit'])->name('account.edit');
    Route::put('/account/profile', [AccountController::class, 'updateProfile'])->name('account.profile.update');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('account.password.update');

    // Windows-only "Start Queue Worker" action — real Scheduled Task
    // detection lives in App\Services\QueueWorkerUiStatusService. Any
    // signed-in, active user may press it (same access level already
    // established for the rest of /collect); CSRF is the standard `web`
    // middleware group protection (the button is a real form, not fetch).
    // The task name is never accepted from this request — see the
    // controller/service.
    Route::post('/queue-worker/start', [QueueWorkerController::class, 'start'])
        ->middleware('throttle:queue-worker-start')
        ->name('queue-worker.start');

    // Windows-only "تثبيت وتشغيل Queue Worker" — install-and-start a
    // genuinely missing Scheduled Task (writes run-worker.bat + `schtasks
    // /Create` + `schtasks /Run`, all config-only — see App\Services\
    // QueueWorkerUiStatusService::install() / App\Services\
    // QueueWorkerInstaller). Same access level and CSRF protection as
    // /queue-worker/start above; a separate rate limiter since this is a
    // heavier, file-writing action.
    Route::post('/queue-worker/install', [QueueWorkerController::class, 'install'])
        ->middleware('throttle:queue-worker-install')
        ->name('queue-worker.install');

    // Read-only JSON status poll used only by the start/install
    // confirmation modal (see App\Http\Controllers\QueueWorkerController::
    // status()) — same access level as the rest of this group, no
    // separate throttle since it never runs a fresh command beyond the
    // existing cached snapshot() every page already reads.
    Route::get('/queue-worker/status', [QueueWorkerController::class, 'status'])
        ->name('queue-worker.status');
});

Route::middleware('admin')->group(function () {
    Route::get('/admin', [DashboardController::class, 'index'])->name('admin.index');
    Route::get('/admin/settings', [SettingsController::class, 'edit'])->name('admin.settings.edit');
    Route::put('/admin/settings', [SettingsController::class, 'update'])->name('admin.settings.update');

    // "إدارة Queue Worker" — read-only diagnostics only (App\Services\
    // QueueWorkerUiStatusService::adminDiagnostics()). "تشغيل Queue Worker"
    // submits to the existing POST /queue-worker/start route above (same
    // controller/service the /collect page already uses). "إعادة إنشاء
    // إعدادات Queue Worker" has its own dedicated action below — see
    // App\Http\Controllers\Admin\QueueWorkerController::recreate() — kept
    // separate from POST /queue-worker/install specifically so it never
    // starts the worker, unlike that route's other, general-access button.
    Route::get('/admin/queue-worker', [AdminQueueWorkerController::class, 'index'])->name('admin.queue-worker.index');
    Route::post('/admin/queue-worker/recreate', [AdminQueueWorkerController::class, 'recreate'])
        ->middleware('throttle:queue-worker-recreate')
        ->name('admin.queue-worker.recreate');

    Route::get('/admin/members', [MembersController::class, 'index'])->name('admin.members.index');
    Route::put('/admin/members/{user}/password', [MembersController::class, 'resetPassword'])->name('admin.members.password.reset');
    Route::put('/admin/members/{user}/role', [MembersController::class, 'updateRole'])->name('admin.members.role.update');
    Route::put('/admin/members/{user}/activate', [MembersController::class, 'activate'])->name('admin.members.activate');
    Route::put('/admin/members/{user}/reviewer', [MembersController::class, 'updateReviewer'])->name('admin.members.reviewer.update');

    Route::post('/admin/members/join-link', [MembersController::class, 'createJoinLink'])->name('admin.members.join-link.create');
    Route::post('/admin/members/join-link/{link}/revoke', [MembersController::class, 'revokeJoinLink'])->name('admin.members.join-link.revoke');

    // Permanent (hard) delete of a Dataset + its contracts + its on-disk
    // folder. Deliberately separate from DELETE /collect/{dataset} (draft
    // deletion only, not admin-restricted) — see App\Services\
    // DatasetDeletionService for the deletability rules and safe-delete
    // sequence. Server-side authorization only (no reliance on hiding the
    // button in the UI): this route sits inside the same `admin`
    // middleware group as every other admin-only route on this page.
    Route::delete('/admin/datasets/{dataset}', [DatasetsController::class, 'destroy'])->name('admin.datasets.destroy');

    // Permanent delete of an ImportSession (its own staging/ZIP folder and
    // its import_session_contracts rows only — cascadeOnDelete). Never
    // deletes the Datasets it produced: datasets.import_session_id is
    // nullOnDelete, not cascadeOnDelete — see
    // Admin\ImportSessionsController::destroy().
    Route::delete('/admin/import-sessions/{importSession}', [ImportSessionsController::class, 'destroy'])
        ->name('admin.import-sessions.destroy');

    // Recovery action for a session stuck on status=uploaded — re-dispatches
    // the preview job for the same session, never re-uploads or deletes the
    // ZIP. See Admin\ImportSessionsController::resendPreview().
    Route::post('/admin/import-sessions/{importSession}/resend-preview', [ImportSessionsController::class, 'resendPreview'])
        ->name('admin.import-sessions.resend-preview');

    // Phase 2 — "أدوات التحليل": lists the known tool catalogue and its
    // live-detected availability. checkAvailability() only ever runs a
    // version command, never an actual analysis — see
    // App\Services\Analysis\AnalysisToolRegistry.
    Route::get('/admin/analysis-tools', [AnalysisToolsController::class, 'index'])->name('admin.analysis-tools.index');

    // "بيئة تشغيل أدوات التحليل" — a single allow-listed PYTHONUSERBASE
    // override for Python-based analysis subprocesses only (see
    // App\Services\SystemSettingsService::ALLOWED_KEYS and
    // App\Services\Analysis\AnalysisProcessHomeResolver). Never touches
    // .env or this process's own environment — see
    // Admin\AnalysisToolsController::updateEnvironment().
    Route::put('/admin/analysis-tools/environment', [AnalysisToolsController::class, 'updateEnvironment'])
        ->name('admin.analysis-tools.environment.update');

    Route::post('/admin/analysis-tools/{tool}/check', [AnalysisToolsController::class, 'checkAvailability'])
        ->middleware('throttle:analysis-tool-check')
        ->name('admin.analysis-tools.check');

    // Generic "التفاصيل" diagnostics page — one shared view for every
    // registered tool (never a per-tool Blade file). GET performs no
    // process execution at all (pure read of already-persisted/trusted
    // config and last-check state); recheck reuses the exact same
    // AnalysisToolRegistry::checkAvailability() probe as the existing
    // "فحص التوفر" button above (same rate limiter, same safe
    // version-only command — never a full analysis). See
    // Admin\AnalysisToolsController::details()/recheck().
    Route::get('/admin/analysis-tools/{tool}/details', [AnalysisToolsController::class, 'details'])
        ->name('admin.analysis-tools.details');
    Route::post('/admin/analysis-tools/{tool}/recheck', [AnalysisToolsController::class, 'recheck'])
        ->middleware('throttle:analysis-tool-check')
        ->name('admin.analysis-tools.recheck');

    // Generic enable/disable action — the request may only ever change
    // this row's is_enabled column (strictly validated boolean). Enabling
    // always re-runs the same trusted AnalysisToolRegistry::
    // checkAvailability() probe first and only takes effect if it comes
    // back available; see Admin\AnalysisToolsController::activation().
    // Shares the same throttle as check/recheck since enabling can also
    // spawn a real (short-timeout) subprocess.
    Route::post('/admin/analysis-tools/{tool}/activation', [AnalysisToolsController::class, 'activation'])
        ->middleware('throttle:analysis-tool-check')
        ->name('admin.analysis-tools.activation');

    // D2 — real, automatic one-click install (Slither only for now). The
    // POST only ever queues App\Jobs\Analysis\InstallAnalysisToolJob; the
    // GET is a safe, read-only status snapshot polled by the page's JS
    // while an install is active. See App\Services\Analysis\
    // AnalysisToolInstaller.
    Route::post('/admin/analysis-tools/{tool}/install', [AnalysisToolsController::class, 'install'])
        ->middleware('throttle:analysis-tool-install')
        ->name('admin.analysis-tools.install');
    Route::get('/admin/analysis-tools/{tool}/install-status', [AnalysisToolsController::class, 'installStatus'])
        ->name('admin.analysis-tools.install-status');

    // Phase 2 — benchmark import (local ZIP only) and triggering a
    // validation run. See App\Services\Analysis\BenchmarkImportService /
    // AnalysisRunService.
    Route::get('/admin/benchmarks', [BenchmarkDatasetsController::class, 'index'])->name('admin.benchmarks.index');
    Route::post('/admin/benchmarks', [BenchmarkDatasetsController::class, 'store'])
        ->middleware('throttle:benchmark-import')
        ->name('admin.benchmarks.store');
    Route::post('/admin/benchmarks/{benchmarkDataset}/validate', [BenchmarkDatasetsController::class, 'validateWithTool'])
        ->middleware('throttle:analysis-run-start')
        ->name('admin.benchmarks.validate');

    // Phase 2 batch 3 — "التحليل الأمني" tab on a Dataset's page: start a
    // full-audit run (one or more tools), cancel/retry/resume. Always
    // targets the Dataset's own `contracts` rows — never a Release
    // package. See App\Http\Controllers\Admin\DatasetAnalysisController.
    Route::post('/collect/{dataset}/analysis-runs', [DatasetAnalysisController::class, 'store'])
        ->middleware('throttle:analysis-run-start')
        ->name('dataset-analysis.store');
    Route::post('/analysis-runs/{run}/cancel', [DatasetAnalysisController::class, 'cancel'])
        ->middleware('throttle:analysis-run-start')
        ->name('dataset-analysis.cancel');
    Route::post('/analysis-runs/{run}/retry', [DatasetAnalysisController::class, 'retry'])
        ->middleware('throttle:analysis-run-start')
        ->name('dataset-analysis.retry');
    Route::post('/analysis-runs/{run}/resume', [DatasetAnalysisController::class, 'resume'])
        ->middleware('throttle:analysis-run-start')
        ->name('dataset-analysis.resume');

    // "تحليل العقد" — the single-contract entry point from /verify/{dataset}
    // and /contracts/{contract}: creates and dispatches exactly one
    // AnalysisRun scoped to one contract, reusing the same pipeline as
    // dataset-analysis.* above (see App\Services\Analysis\AnalysisRunService
    // ::createRun()'s $onlyContract parameter). Same admin-only, same
    // throttle as starting any other analysis run.
    Route::get('/contracts/{contract}/analyze', [ContractAnalysisController::class, 'create'])
        ->name('admin.contract-analysis.create');
    Route::post('/contracts/{contract}/analyze', [ContractAnalysisController::class, 'store'])
        ->middleware('throttle:analysis-run-start')
        ->name('admin.contract-analysis.store');

    // "عمليات التحليل" — the central select-contracts/select-tool(s)/start
    // page ("بدء تحليل جديد" tab). GET never creates or modifies anything
    // (see Admin\AnalysisOperationsController::index()); POST reuses the
    // exact same AnalysisRunService::createRun()/dispatch() pipeline as
    // "تحليل العقد" above, looped per (contract, tool) — same admin-only,
    // same throttle as every other analysis-starting route. Every run this
    // creates is grouped into one App\Models\AnalysisBatch row (unless zero
    // runs were created) — see AnalysisOperationsController::store()'s own
    // docblock and the "العمليات الجماعية"/"تفاصيل العملية" tab routes
    // below.
    Route::get('/analysis-operations', [AnalysisOperationsController::class, 'index'])
        ->name('admin.analysis-operations.index');
    Route::post('/analysis-operations', [AnalysisOperationsController::class, 'store'])
        ->middleware('throttle:analysis-run-start')
        ->name('admin.analysis-operations.store');
    Route::get('/analysis-operations/eligible-contract-ids', [AnalysisOperationsController::class, 'eligibleContractIds'])
        ->name('admin.analysis-operations.eligible-contract-ids');

    // Read-only progress snapshot for the selected Dataset's own opened-
    // detail section (the live "تقدم تحليل العقود" card polled every 3
    // seconds — see AnalysisOperationsController::progress()'s own
    // docblock). Dataset-scoped (never a batch id in the URL) because the
    // page itself only ever knows the Dataset it has open, not any batch
    // id — the controller resolves the latest App\Models\AnalysisBatch for
    // that Dataset itself. Purely a read, same admin-only access level as
    // the rest of this group; never writes to the database, session, or
    // cache.
    Route::get('/analysis-operations/progress', [AnalysisOperationsController::class, 'progress'])
        ->name('admin.analysis-operations.progress');

    // "العمليات الجماعية" tab — persistent, paginated App\Models\
    // AnalysisBatch history (every batch store() above created). Purely a
    // read, same admin-only access level as the rest of this group.
    Route::get('/analysis-operations/batches', [AnalysisOperationsController::class, 'batches'])
        ->name('admin.analysis-operations.batches.index');

    // "تفاصيل العملية" tab — one batch's own paginated run list plus its
    // live-derived progress, and the read-only JSON snapshot its page polls
    // every 3 seconds while still active (see AnalysisOperationsController::
    // batchStatus()). Route-model-bound by {batch} — no separate dataset
    // scoping needed, same as every other admin-only route in this group.
    Route::get('/analysis-operations/batches/{batch}', [AnalysisOperationsController::class, 'batchShow'])
        ->name('admin.analysis-operations.batches.show');
    Route::get('/analysis-operations/batches/{batch}/status', [AnalysisOperationsController::class, 'batchStatus'])
        ->name('admin.analysis-operations.batches.status');

    // Explicit quality_report.json regeneration — the only action that ever
    // rewrites the file on disk outside of a completed collection/import run
    // (see App\Services\QualityReportService::write()). Fast, local,
    // synchronous (DB + a bounded filesystem scan) — no queue needed.
    Route::post('/admin/datasets/{dataset}/quality-report/regenerate', [QualityReportController::class, 'regenerate'])
        ->middleware('throttle:quality-report-regenerate')
        ->name('admin.datasets.quality-report.regenerate');

    // Create (+ immediately build) a new Dataset Release, and retry a
    // failed one. See App\Services\DatasetReleaseService /
    // App\Jobs\BuildDatasetReleaseJob.
    Route::post('/collect/{dataset}/releases', [DatasetReleaseController::class, 'store'])
        ->middleware('throttle:dataset-release-build')
        ->name('dataset-releases.store');
    Route::post('/dataset-releases/{release}/retry', [DatasetReleaseController::class, 'retry'])
        ->middleware('throttle:dataset-release-build')
        ->name('dataset-releases.retry');

    // Phase 2 batch 7 — create (+ build) a new analysis release, and retry
    // a failed one. See App\Services\Analysis\AnalysisReleaseService /
    // App\Jobs\Analysis\BuildAnalysisReleaseJob.
    Route::post('/collect/{dataset}/analysis-releases', [AnalysisReleaseController::class, 'store'])
        ->middleware('throttle:dataset-release-build')
        ->name('analysis-releases.store');
    Route::post('/analysis-releases/{release}/retry', [AnalysisReleaseController::class, 'retry'])
        ->middleware('throttle:dataset-release-build')
        ->name('analysis-releases.retry');
});

Route::middleware('throttle:join')->group(function () {
    Route::get('/join/{token}', [JoinController::class, 'show'])
        ->where('token', '[0-9a-fA-F]+')
        ->name('join.show');
    Route::post('/join/{token}', [JoinController::class, 'store'])
        ->where('token', '[0-9a-fA-F]+')
        ->name('join.store');
});

Route::get('/about', function () {
    return view('about');
})->name('about.index');

Route::get('/login', [LoginController::class, 'create'])
    ->middleware('guest')
    ->name('login');
Route::post('/login', [LoginController::class, 'store'])
    ->middleware(['guest', 'throttle:login'])
    ->name('login.store');
Route::post('/logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::get('/language/{locale}', function (Request $request, string $locale) {
    if (! in_array($locale, ['ar', 'en'], true)) {
        abort(404);
    }

    $request->session()->put('locale', $locale);

    return redirect($request->query('redirect', url('/')));
})->name('language.switch');
