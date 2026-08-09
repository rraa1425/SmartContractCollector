<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CollectorService;
use App\Services\SystemSettingsService;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly SystemSettingsService $settings,
        private readonly CollectorService $collector,
    ) {
    }

    /**
     * Only boolean "configured / not configured" status is exposed here —
     * never a path, filename, or key fragment. Python/script readiness is
     * asked of CollectorService (which applies the full admin-setting →
     * env → auto-detect resolution order and actually checks the file
     * exists on disk) rather than just "is a setting present" — an admin
     * who has configured nothing at all, but whose server has a working
     * system Python and the bundled collector script, correctly sees
     * "ready" here instead of a misleading "incomplete". For the exact
     * reason (missing entirely vs. resolved-but-not-found-on-disk), run
     * php artisan collector:doctor.
     */
    public function index(): View
    {
        return view('admin.dashboard', [
            'pythonConfigured' => is_file($this->collector->pythonExecutable()),
            'pathConfigured' => is_file($this->collector->scriptPath()),
            'apiKeySaved' => $this->settings->has('etherscan_api_key'),
        ]);
    }
}
