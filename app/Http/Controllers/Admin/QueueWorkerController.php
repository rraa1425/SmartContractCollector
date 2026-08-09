<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\QueueWorkerUiStatusService;
use Illuminate\View\View;

/**
 * "الإدارة → إدارة Queue Worker" — read-only diagnostics (App\Services\
 * QueueWorkerUiStatusService::adminDiagnostics(), always fresh/non-cached)
 * for an admin to see exactly why the worker is/isn't running, without
 * opening PowerShell.
 *
 * The page's own two actions ("تشغيل Queue Worker" / "إعادة إنشاء إعدادات
 * Queue Worker") are NOT handled here — they submit to the exact same
 * existing routes/controller the /collect page already uses (POST
 * /queue-worker/start, POST /queue-worker/install — see
 * App\Http\Controllers\QueueWorkerController), so there is only ever one
 * place in the whole app that actually starts/recovers the worker. This
 * controller only ever reads.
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
}
