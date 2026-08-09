<?php

namespace App\Http\Controllers;

use App\Exceptions\DatasetNotExportableException;
use App\Models\Dataset;
use App\Models\DatasetExport;
use App\Services\ExportService;
use App\Services\VerificationReportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The real /export feature: lists only completed datasets and lets the
 * user download CSV/JSON/ZIP for the ones that pass verification. All the
 * actual file-building logic lives in App\Services\ExportService — this
 * Controller only wires HTTP in and out (never reads dataset.json or any
 * other on-disk file directly, never renders file content through Blade).
 *
 * No new middleware is added here — /export sits at the same access level
 * as /, /verify, and /logs (no auth required), matching the precedent
 * already set explicitly for /verify (see docs/PROGRESS_LOG.md entry #44,
 * point 8: "no additional protection beyond what's already on /, /collect,
 * /logs"). Authorization here is about dataset *state*, not user role —
 * enforced server-side in ExportService::assertExportable() regardless of
 * what the UI shows or hides.
 */
class ExportController extends Controller
{
    public function __construct(
        private readonly ExportService $exports,
        private readonly VerificationReportService $reports,
    ) {
    }

    /**
     * Every completed dataset, its real verification status, and whether it
     * currently qualifies for export — never just "every dataset that has a
     * button", the same eligibility check the download routes enforce.
     */
    public function index(): View
    {
        $datasets = Dataset::query()
            ->where('status', Dataset::STATUS_COMPLETED)
            ->latest('completed_at')
            ->get();

        $rows = $datasets->map(fn (Dataset $dataset) => [
            'dataset' => $dataset,
            'summary' => $this->reports->summarize($dataset->id),
            'exportable' => $this->exports->isExportable($dataset),
        ]);

        $lastExport = DatasetExport::query()->with('dataset')->latest('exported_at')->first();

        return view('export.index', [
            'rows' => $rows,
            'lastExport' => $lastExport,
        ]);
    }

    public function csv(Dataset $dataset, Request $request): Response
    {
        $this->authorizeExport($dataset);

        $response = $this->exports->csvResponse($dataset);
        $this->exports->recordExport($dataset, 'csv', $request->user());

        return $response;
    }

    public function json(Dataset $dataset, Request $request): Response
    {
        $this->authorizeExport($dataset);

        $response = $this->exports->jsonResponse($dataset);
        $this->exports->recordExport($dataset, 'json', $request->user());

        return $response;
    }

    public function zip(Dataset $dataset, Request $request): BinaryFileResponse
    {
        $this->authorizeExport($dataset);

        try {
            $tmpPath = $this->exports->buildZipFile($dataset);
        } catch (DatasetNotExportableException $exception) {
            abort(403, $exception->getMessage());
        }

        $this->exports->recordExport($dataset, 'zip', $request->user());

        return response()
            ->download($tmpPath, $this->exports->filenameFor($dataset, 'zip'))
            ->deleteFileAfterSend(true);
    }

    /**
     * Dataset "not completed" / "Needs Review" / "verification report
     * missing" are all the same server-side denial: a clear 403 with a
     * safe, translated message — never a 500, and never allowed through
     * just because the /export page happened to hide the button.
     */
    private function authorizeExport(Dataset $dataset): void
    {
        try {
            $this->exports->assertExportable($dataset);
        } catch (DatasetNotExportableException $exception) {
            abort(403, $exception->getMessage());
        }
    }
}
