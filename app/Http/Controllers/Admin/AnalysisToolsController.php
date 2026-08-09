<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisToolRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * "الإدارة → أدوات التحليل" (admin-only — see the `admin` middleware group
 * in routes/web.php). Lists every known tool's real, live-detected
 * availability and lets an admin run a version-only check. Never runs an
 * actual analysis and never shows raw stderr — see
 * App\Services\Analysis\AnalysisToolRegistry::checkAvailability().
 */
class AnalysisToolsController extends Controller
{
    public function __construct(private readonly AnalysisToolRegistry $registry)
    {
    }

    public function index(): View
    {
        $this->registry->ensureSeeded();

        $tools = AnalysisTool::query()->orderBy('group_key')->orderBy('name')->get();

        return view('admin.analysis-tools.index', ['tools' => $tools]);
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
}
