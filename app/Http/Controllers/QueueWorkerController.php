<?php

namespace App\Http\Controllers;

use App\Services\QueueWorkerUiStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Windows-only Queue Worker actions:
 *   - POST /queue-worker/start   — start an already-installed, stopped
 *     Scheduled Task (App\Services\QueueWorkerUiStatusService::start()).
 *   - POST /queue-worker/install — install-and-start a genuinely missing
 *     one (App\Services\QueueWorkerUiStatusService::install() / App\
 *     Services\QueueWorkerInstaller), so a user never has to open
 *     PowerShell by hand.
 *   - GET  /queue-worker/status  — read-only JSON snapshot, used only by
 *     the post-start/install confirmation modal (resources/views/
 *     partials/queue-worker-start-actions.blade.php) to poll for the
 *     status actually flipping to healthy, without a full page reload.
 *     Never triggers detection itself beyond the same cached snapshot()
 *     every other page already reads.
 *
 * Both actions share the same safety rules (config-only task/program name,
 * a fresh re-check before acting, never surfacing a raw command's stderr)
 * and the same flash-message mechanism — this controller never touches a
 * Process or a file itself, and never reads a task/program/path from the
 * request. start()/install() keep responding with the existing
 * redirect+flash behaviour for a plain form submit (unchanged, so every
 * existing test/non-JS fallback keeps working exactly as before) and only
 * switch to a small JSON body when the request itself asks for JSON (the
 * modal's fetch() calls) — no server-side business logic changes either
 * way.
 */
class QueueWorkerController extends Controller
{
    public function __construct(
        private readonly QueueWorkerUiStatusService $queueWorkerUi,
    ) {
    }

    public function start(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless((bool) Auth::user()->is_active, 403);

        $result = $this->queueWorkerUi->start();
        $reason = $this->flashReason($result);

        if ($request->wantsJson()) {
            return response()->json(['ok' => $result['ok'], 'reason' => $reason]);
        }

        return back()->with('queue_worker_start_status', $reason);
    }

    public function install(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless((bool) Auth::user()->is_active, 403);

        $result = $this->queueWorkerUi->install();
        $reason = $this->flashReason($result);

        if ($request->wantsJson()) {
            return response()->json(['ok' => $result['ok'], 'reason' => $reason]);
        }

        return back()->with('queue_worker_start_status', $reason);
    }

    /**
     * Read-only status snapshot for the confirmation modal's polling loop
     * — the exact same cached App\Services\QueueWorkerUiStatusService::
     * snapshot() every other page already renders from, just as a small
     * JSON body instead of full HTML. Never starts, installs, or touches
     * anything; a plain GET, safe to call repeatedly.
     */
    public function status(): JsonResponse
    {
        $snapshot = $this->queueWorkerUi->snapshot();

        return response()->json([
            'status' => $snapshot['status'],
            'status_label' => $snapshot['status_label'],
            'show_windows_start_button' => $snapshot['show_windows_start_button'],
            'show_windows_install_button' => $snapshot['show_windows_install_button'],
        ]);
    }

    /**
     * @param  array{ok: bool, reason: ?string}  $result
     */
    private function flashReason(array $result): string
    {
        if ($result['ok'] && $result['reason'] === null) {
            return 'success';
        }

        // install()'s "already running" case returns ok: true with a
        // reason (nothing needed to be installed/started) — kept as its
        // own distinct message rather than collapsed into "success".
        return $result['reason'] ?? 'command_failed';
    }
}
