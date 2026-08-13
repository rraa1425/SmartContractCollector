<?php

namespace App\Http\Controllers;

use App\Models\Dataset;
use App\Services\DashboardService;
use App\Services\ExportService;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * The user-facing homepage ("الرئيسية", route `dashboard`) — a summary of
 * system health, current operations, recent activity, and links into the
 * specialized pages (results/collect/verify/export/logs). Never a
 * replacement for those pages: no tables, no full contract/dataset lists,
 * no system commands. All real aggregation lives in DashboardService; this
 * controller only calls it and hands the result to the view.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly ExportService $exportService,
    ) {}

    /**
     * Available to any signed-in, active user (enforced here the same way
     * App\Http\Middleware\EnsureUserIsAdmin defensively re-checks is_active
     * for admin routes: an account deactivated mid-session must lose access
     * immediately, not just on next login attempt).
     */
    public function index(): View
    {
        abort_unless((bool) Auth::user()->is_active, 403);

        $recentActivity = $this->dashboard->recentActivity();
        $latestOperation = $this->dashboard->latestOperation($recentActivity);
        $latestDataset = $this->dashboard->latestDataset();

        return view('dashboard.index', [
            'systemStatus' => $this->dashboard->systemStatus(),
            'latestOperation' => $latestOperation,
            'kpis' => $this->dashboard->kpis(),
            'currentOperations' => $this->dashboard->currentOperations(),
            'recentActivity' => $recentActivity,
            'latestDataset' => $latestDataset,
            // Never show a button invalid for the dataset's current state:
            // Verify only ever applies to a completed dataset (the same
            // rule VerificationController::index() itself enforces), and
            // Export reuses the exact same gate ExportController does
            // (ExportService::isExportable — completed AND report says
            // Ready) rather than a second, possibly-drifting definition.
            'latestDatasetCanVerify' => $latestDataset !== null && $latestDataset->status === Dataset::STATUS_COMPLETED,
            'latestDatasetCanExport' => $latestDataset !== null && $this->exportService->isExportable($latestDataset),
            'contractDistribution' => $this->dashboard->contractDistribution(),
            'analysisSummary' => $this->dashboard->analysisSummary(),
            'researchSummary' => $this->dashboard->researchSummary(),
            'lastUpdatedAt' => $latestOperation['at'] ?? now(),
        ]);
    }
}
