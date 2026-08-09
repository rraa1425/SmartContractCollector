<?php

namespace App\Http\Controllers;

use App\Models\Dataset;
use App\Services\QualityReportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * quality_report.json download (same access level as /export and /verify —
 * no auth required) and explicit regeneration (admin-only, POST, see the
 * `admin` middleware group in routes/web.php). Both actions go through
 * App\Services\QualityReportService — this Controller never reads or
 * writes the report file itself.
 */
class QualityReportController extends Controller
{
    public function __construct(private readonly QualityReportService $reports)
    {
    }

    public function download(Dataset $dataset): Response
    {
        $report = $this->reports->read($dataset);

        return response(
            json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            200,
            [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="quality_report_dataset_'.$dataset->id.'.json"',
            ]
        );
    }

    public function regenerate(Dataset $dataset): RedirectResponse
    {
        $this->reports->write($dataset);

        return redirect()->route('collect.show', $dataset)->with('status', 'quality-report-regenerated');
    }
}
