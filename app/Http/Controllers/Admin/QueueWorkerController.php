<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\QueueWorkerUiStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * "الإدارة → إدارة Queue Worker" — read-only diagnostics (App\Services\
 * QueueWorkerUiStatusService::adminDiagnostics(), always fresh/non-cached)
 * for an admin to see exactly why the worker is/isn't running, without
 * opening PowerShell.
 *
 * The page's "تشغيل Queue Worker" button is NOT handled here — it submits
 * to the exact same existing route/controller the /collect page already
 * uses (POST /queue-worker/start — see App\Http\Controllers\
 * QueueWorkerController), unchanged.
 *
 * "إعادة إنشاء إعدادات Queue Worker" IS handled here (recreate(), below) —
 * deliberately its own dedicated admin-only action, separate from POST
 * /queue-worker/install (which also backs the general-access "تثبيت
 * وتشغيل Queue Worker" button elsewhere and is expected to keep starting
 * the worker afterward). This action only ever repairs/verifies the
 * Windows Scheduled Task's configuration — see
 * App\Services\QueueWorkerUiStatusService::recreateConfiguration().
 */
class QueueWorkerController extends Controller
{
    public function __construct(private readonly QueueWorkerUiStatusService $queueWorkerUi)
    {
    }

    public function index(): View
    {
        return view('admin.queue-worker.index', [
            'diagnostics' => $this->queueWorkerUi->adminDiagnostics(),
        ]);
    }

    /**
     * "إعادة إنشاء إعدادات Queue Worker" — repairs/recreates the Windows
     * Scheduled Task's configuration only (regenerates run-worker.bat for
     * the CURRENT project, replaces the exact configured task's action,
     * then reads it back from Windows to verify — see
     * QueueWorkerUiStatusService::recreateConfiguration() for the full
     * flow and why a command's own exit code alone is never trusted).
     * Never starts the worker, never touches the live process, and never
     * touches any Scheduled Task other than the one exact configured
     * name. The full result (including the read-back comparison) is
     * flashed to the session for the admin page to render as a plain,
     * always-visible result block — no AJAX/polling here, since this
     * action does not change whether the worker becomes "healthy" (the
     * shared confirmation modal's polling loop assumes an action either
     * results in "healthy" or is a failure, which does not apply to a
     * configuration-only repair).
     */
    public function recreate(): RedirectResponse
    {
        $result = $this->queueWorkerUi->recreateConfiguration();

        return redirect()
            ->route('admin.queue-worker.index')
            ->with('queue_worker_recreate_result', $result);
    }
}
