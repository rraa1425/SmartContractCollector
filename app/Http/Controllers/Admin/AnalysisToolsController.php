<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\Analysis\InstallAnalysisToolJob;
use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisToolInstallerContract;
use App\Services\Analysis\AnalysisToolInstallStateRecovery;
use App\Services\Analysis\AnalysisToolRegistry;
use App\Services\QueueWorkerUiStatusService;
use App\Services\SystemSettingsService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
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
        private readonly SystemSettingsService $settings,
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

        return view('admin.analysis-tools.index', [
            'tools' => $tools,
            'installer' => $this->installer,
            'registry' => $this->registry,
            // "بيئة تشغيل أدوات التحليل" — the saved PYTHONUSERBASE
            // override, if any (see App\Services\SystemSettingsService and
            // App\Services\Analysis\AnalysisProcessHomeResolver). Always
            // read fresh from the database on every request, never cached,
            // so a just-saved value is reflected immediately by the next
            // "فحص التوفر" — see updateEnvironment() below.
            'pythonUserBase' => $this->settings->get('PYTHONUSERBASE'),
        ]);
    }

    /**
     * "بيئة تشغيل أدوات التحليل" — saves (or clears) the single allow-listed
     * PYTHONUSERBASE override used by App\Services\Analysis\
     * AnalysisProcessHomeResolver for Python-based analysis subprocesses
     * only (Slither today). Reuses the exact same SystemSettingsService/
     * SystemSetting key-value store already used for collector_python/
     * collector_path/etherscan_api_key — no second settings system, no new
     * migration. Never writes to .env, never mutates this PHP process's own
     * (or Apache's, or Windows') environment — see AnalysisProcessHomeResolver
     * for where the saved value is actually consumed, always scoped to one
     * subprocess's own $env array.
     */
    public function updateEnvironment(Request $request): RedirectResponse
    {
        $normalized = $this->normalizePathInput($request->input('python_userbase'));

        $validated = Validator::make(
            ['python_userbase' => $normalized],
            ['python_userbase' => ['nullable', 'string', 'max:500', $this->readableDirectoryRule()]]
        )->validate();

        $this->settings->set('PYTHONUSERBASE', $validated['python_userbase'] ?: null);

        return redirect()->route('admin.analysis-tools.index')->with('status', 'environment-updated');
    }

    /**
     * Strips a single matching pair of surrounding quotes (e.g. a path
     * pasted from a "Copy as path" clipboard action) and a trailing
     * directory separator, and nothing else — never touches internal path
     * content, and never collapses a bare Windows drive root ("C:\") into
     * a bare drive letter ("C:"), which is a different, relative-path
     * meaning on Windows, not the same directory.
     */
    private function normalizePathInput(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (strlen($value) >= 2) {
            $first = $value[0];
            $last = $value[-1];

            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = trim(substr($value, 1, -1));
            }
        }

        if ($value === '') {
            return null;
        }

        $trimmed = rtrim($value, '\\/');

        if ($trimmed === '' || preg_match('#^[A-Za-z]:$#', $trimmed) === 1) {
            return $value;
        }

        return $trimmed;
    }

    private function readableDirectoryRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            if (! is_string($value) || ! is_dir($value) || ! is_readable($value)) {
                $fail(__('app.analysis_tools_environment_error_not_directory'));
            }
        };
    }

    /**
     * Runs only the tool's version command (or, for docker, an image
     * inspect) — never analyzes a contract. The raw command output is
     * intentionally never persisted or shown; only the resulting status
     * word and a short, bounded version string.
     */
    public function checkAvailability(AnalysisTool $tool): RedirectResponse
    {
        $result = $this->registry->checkAvailability($tool);

        return redirect()->route('admin.analysis-tools.index')
            ->with('status', 'availability-checked')
            ->with('checked_tool_id', $tool->id)
            ->with('checked_tool_message', $this->checkedFlashMessage($tool->fresh(), $result));
    }

    /**
     * Generic "التفاصيل" diagnostics screen — the same view renders for
     * every registered tool (Slither, Mythril, a future tool, whatever),
     * driven entirely by the route-model-bound $tool row and the existing
     * authoritative services below. Performs no process execution at all:
     * every value shown here is either a trusted, already-persisted
     * database field or a pure computation over those fields
     * (AnalysisToolRegistry::isReady()/hasValidConfiguration()) — the last
     * live availability probe was whenever "فحص التوفر"/"إعادة فحص
     * التوفر" was last pressed, never triggered by viewing this page.
     */
    public function details(AnalysisTool $tool): View
    {
        return view('admin.analysis-tools.details', [
            'tool' => $tool,
            'ready' => $this->registry->isReady($tool),
            'configValid' => $this->registry->hasValidConfiguration($tool),
            // The value that will actually run (admin-configured path, this
            // project's own node_modules/.bin, or neither) — never the raw
            // executable_path column alone, so this page can never show
            // "الإعداد صحيح" right above a command field that reads "غير
            // متاح" for a tool (Solhint) that is really resolved through the
            // project-local fallback. Docker-driven tools have no local
            // executable to resolve at all.
            'resolvedExecutablePath' => $tool->execution_driver === AnalysisTool::DRIVER_DOCKER
                ? null
                : $this->registry->resolvedExecutablePath($tool),
            'workerStatus' => app(QueueWorkerUiStatusService::class)->snapshot()['status'] ?? 'unknown',
        ]);
    }

    /**
     * Re-runs the exact same safe version-only probe as the existing
     * "فحص التوفر" action above (same AnalysisToolRegistry::
     * checkAvailability() call, same rate limiter) — this is deliberately
     * not a second readiness implementation, only a second entry point
     * into the one that already exists. Accepts nothing from the request
     * beyond the route-bound $tool itself: no command, path, or argument
     * is ever read from the POST body, so this can never be used to probe
     * anything other than the trusted, already-configured tool.
     */
    public function recheck(AnalysisTool $tool): RedirectResponse
    {
        $result = $this->registry->checkAvailability($tool);

        return redirect()
            ->route('admin.analysis-tools.details', $tool)
            ->with('status', 'availability-checked')
            ->with('checked_tool_message', $this->checkedFlashMessage($tool->fresh(), $result));
    }

    /**
     * Generic "تفعيل/تعطيل الأداة" action — the ONLY column this can ever
     * change is is_enabled. The request may submit nothing but a strict
     * boolean 'enabled' flag; no tool key/driver/executable_path/
     * docker_image/version_command/timeout/argument is ever read from the
     * request, so a poisoned field in the POST body can never alter this
     * or any other tool's configuration.
     *
     * Disabling is always immediate — an admin may take a tool out of use
     * at any time. Enabling first re-runs the exact same trusted
     * AnalysisToolRegistry::checkAvailability() probe used by "فحص
     * التوفر"/"إعادة فحص التوفر" (never a request-supplied command/path,
     * never a contract analysis, never a Queue Worker start) and only
     * flips is_enabled to true when the resulting last_checked_status is
     * STATUS_AVAILABLE right now — an unavailable tool can never be left
     * "enabled" through this action, even if a stale previous check once
     * said it was available.
     */
    public function activation(Request $request, AnalysisTool $tool): RedirectResponse
    {
        $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        if (! $request->boolean('enabled')) {
            $tool->update(['is_enabled' => false]);

            return redirect()->route('admin.analysis-tools.index')->with('status', 'tool-disabled');
        }

        $result = $this->registry->checkAvailability($tool);

        if ($result['status'] !== AnalysisTool::STATUS_AVAILABLE) {
            return redirect()->route('admin.analysis-tools.index')
                ->withErrors(['activation' => __('app.analysis_tools_activation_enable_failed')]);
        }

        $tool->update(['is_enabled' => true]);

        return redirect()->route('admin.analysis-tools.index')->with('status', 'tool-enabled');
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
     * Builds the actual, current-result Arabic/English flash message for
     * "فحص التوفر"/"إعادة فحص التوفر" — replaces the previous
     * always-the-same "اكتمل فحص التوفر." text, which told the admin the
     * request completed but never what it actually found. Reads only the
     * $result this same request's AnalysisToolRegistry::checkAvailability()
     * call just returned (never re-derives status independently) plus
     * AnalysisToolRegistry::isReady() on the freshly-updated $tool — the
     * same two authoritative sources every other part of this page already
     * uses. The failure branch reuses the existing, already-translated
     * app.analysis_tools_details_reason_* strings (no new failure-message
     * text invented here) so a real failure is always described the same
     * way everywhere on this page. Never includes a version unless this
     * check itself just confirmed one, and never includes a command, path,
     * or raw process output.
     */
    private function checkedFlashMessage(AnalysisTool $tool, array $result): string
    {
        if ($this->registry->isReady($tool)) {
            return $result['version'] !== null
                ? __('app.analysis_tools_checked_flash_ready', ['tool' => $tool->name, 'version' => $result['version']])
                : __('app.analysis_tools_checked_flash_ready_no_version', ['tool' => $tool->name]);
        }

        if ($result['status'] === AnalysisTool::STATUS_AVAILABLE) {
            // Available right now but not enabled — not a failure, just
            // not "ready" yet; never described with the same failure-reason
            // copy used for a genuine missing/misconfigured/unsupported
            // result.
            return __('app.analysis_tools_checked_flash_available_but_disabled', ['tool' => $tool->name]);
        }

        $reasonKey = in_array($result['status'], [
            AnalysisTool::STATUS_MISSING,
            AnalysisTool::STATUS_MISCONFIGURED,
            AnalysisTool::STATUS_UNSUPPORTED,
        ], true) ? $result['status'] : 'unknown';

        return __('app.analysis_tools_checked_flash_not_ready', [
            'tool' => $tool->name,
            'reason' => __('app.analysis_tools_details_reason_'.$reasonKey),
        ]);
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
