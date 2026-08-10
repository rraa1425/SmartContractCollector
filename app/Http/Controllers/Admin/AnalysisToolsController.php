<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\Analysis\InstallAnalysisToolJob;
use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisToolInstallerContract;
use App\Services\Analysis\AnalysisToolInstallStateRecovery;
use App\Services\Analysis\AnalysisToolRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * "الإدارة → أدوات التحليل" (admin-only — see the `admin` middleware group
 * in routes/web.php). Lists every known tool's real, live-detected
 * availability, lets an admin run a version-only check, and (D2) queue a
 * real one-click install for tools App\Services\Analysis\
 * AnalysisToolInstaller supports (Slither only for now). Never runs an
 * actual analysis, never shows raw stderr, and never runs an install
 * inside this HTTP request — see App\Jobs\Analysis\InstallAnalysisToolJob.
 */
class AnalysisToolsController extends Controller
{
    public function __construct(
        private readonly AnalysisToolRegistry $registry,
        private readonly AnalysisToolInstallerContract $installer,
        private readonly AnalysisToolInstallStateRecovery $recovery,
    ) {
    }

    public function index(): View
    {
        $this->registry->ensureSeeded();

        // Self-heal any orphaned D2 install state before rendering — a
        // pending/installing/verifying row left behind by a crashed queue
        // worker (see App\Jobs\Analysis\InstallAnalysisToolJob::failed())
        // must never show an indefinite "بانتظار بدء التثبيت" with no way
        // forward. Only ever recovers a state that is both stale and has
        // no queued/reserved job backing it — see
        // App\Services\Analysis\AnalysisToolInstallStateRecovery.
        foreach (AnalysisTool::query()->get() as $tool) {
            $this->recovery->recoverIfStale($tool);
        }

        $tools = AnalysisTool::query()->orderBy('group_key')->orderBy('name')->get();

        return view('admin.analysis-tools.index', ['tools' => $tools, 'installer' => $this->installer]);
    }

    /**
     * Runs only the tool's version command (or, for docker, an image
     * inspect) — never analyzes a contract. The raw command output is
     * intentionally never persisted or shown; only the resulting status
     * word and a short, bounded version string.
     */
    public function checkAvailability(AnalysisTool $tool): RedirectResponse
    {
        $this->registry->checkAvailability($tool);

        return redirect()->route('admin.analysis-tools.index')->with('status', 'availability-checked')->with('checked_tool_id', $tool->id);
    }

    /**
     * Queues a real background install (App\Jobs\Analysis\
     * InstallAnalysisToolJob) and returns immediately — the install itself
     * never runs inside this request. Rejects tools with no fixed,
     * trusted install definition, and rejects a second request while one
     * is already pending/installing/verifying. Accepts no package/
     * command/executable from the request — only the route-model-bound
     * $tool's key is ever consulted, and only to look up a fixed spec in
     * AnalysisToolInstaller.
     */
    public function install(AnalysisTool $tool): RedirectResponse
    {
        if (! $this->installer->supports($tool)) {
            return redirect()->route('admin.analysis-tools.index')->with('status', 'install-unsupported');
        }

        // Recover first, so a stale orphaned state (e.g. left behind by a
        // crashed queue worker) doesn't block a fresh attempt — clicking
        // "تثبيت"/"إصلاح التثبيت" on a stale row self-heals and queues a
        // new install in the same request, without requiring a page
        // reload first.
        $this->recovery->recoverIfStale($tool);
        $tool = $tool->fresh();

        $state = $tool->installState();

        if ($state !== null && in_array($state['status'] ?? null, AnalysisTool::INSTALL_ACTIVE_STATUSES, true)) {
            return redirect()->route('admin.analysis-tools.index')->with('status', 'install-already-active');
        }

        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_PENDING,
            'started_at' => now()->toIso8601String(),
            'ended_at' => null,
            'version' => null,
            'executable_path' => null,
            'failure_reason' => null,
            'manual_command' => null,
        ]);

        InstallAnalysisToolJob::dispatch($tool->id);

        return redirect()->route('admin.analysis-tools.index')
            ->with('status', 'install-queued')
            ->with('install_queued_tool_name', $tool->name);
    }

    /**
     * Safe, read-only JSON snapshot of a tool's D2 install state, polled
     * by the admin page's JavaScript only while an install is active.
     * Never exposes raw process output, a stack trace, or any path beyond
     * the tool's own (non-secret) executable_path.
     */
    public function installStatus(AnalysisTool $tool): JsonResponse
    {
        // The page's own polling JS only calls this while it believes an
        // install is active — recovering here too means a stale/orphaned
        // state resolves to "failed" (and the polling JS then reloads
        // the page) within one poll tick, not just on the next full page
        // load.
        $this->recovery->recoverIfStale($tool);

        $state = $tool->fresh()->installState() ?? [];

        return response()->json([
            'status' => $state['status'] ?? null,
            'version' => $state['version'] ?? null,
            'executable_path' => $state['executable_path'] ?? null,
            'failure_reason' => $state['failure_reason'] ?? null,
            'manual_command' => $state['manual_command'] ?? null,
        ]);
    }
}
