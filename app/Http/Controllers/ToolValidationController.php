<?php

namespace App\Http\Controllers;

use App\Models\AnalysisRun;
use App\Models\BenchmarkDataset;
use App\Models\BenchmarkLabel;
use App\Models\ToolValidationReport;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * "التحقق من الأدوات" — public (same access level as /verify and /export,
 * no auth required): every benchmark and the real, measured Precision/
 * Recall/F1 each tool achieved on it. Never presents a tool as
 * unconditionally "trustworthy" — only the numbers measured on a specific,
 * named benchmark (see resources/views/tool-validation/*.blade.php).
 */
class ToolValidationController extends Controller
{
    public function index(): View
    {
        $benchmarks = BenchmarkDataset::query()->withCount('contracts')->orderBy('name')->get();
        $latestReportIds = ToolValidationReport::query()
            ->selectRaw('MAX(id)')
            ->groupBy('benchmark_dataset_id', 'analysis_tool_id');
        $reports = ToolValidationReport::query()
            ->whereIn('id', $latestReportIds)
            ->with([
                'tool:id,key,name,last_checked_version',
                'benchmarkDataset:id,name,taxonomy',
                'run:id,tool_version,status,contracts_total,contracts_succeeded,contracts_failed',
            ])
            ->latest('generated_at')
            ->get();

        return view('tool-validation.index', [
            'benchmarks' => $benchmarks,
            'reports' => $reports,
            'reportsByBenchmark' => $reports->groupBy('benchmark_dataset_id'),
            'summary' => [
                'benchmarks' => $benchmarks->count(),
                'contracts' => $benchmarks->sum('contracts_count'),
                'labels' => BenchmarkLabel::query()->count(),
                'tools' => $reports->pluck('analysis_tool_id')->unique()->count(),
                'reports' => $reports->count(),
                'latest_at' => $reports->max('generated_at'),
            ],
        ]);
    }

    public function show(BenchmarkDataset $benchmarkDataset): View
    {
        $reports = ToolValidationReport::query()
            ->where('benchmark_dataset_id', $benchmarkDataset->id)
            ->with('tool')
            ->latest('generated_at')
            ->get();

        $failedContractRuns = AnalysisRun::query()
            ->where('benchmark_dataset_id', $benchmarkDataset->id)
            ->with(['tool', 'contractRuns' => fn ($query) => $query->where('status', 'failed')->with('benchmarkContract')])
            ->get()
            ->flatMap(fn (AnalysisRun $run) => $run->contractRuns->map(fn ($contractRun) => [
                'tool' => $run->tool->name,
                'external_id' => $contractRun->benchmarkContract?->external_id,
                'failure_category' => $contractRun->failure_category,
            ]));

        return view('tool-validation.show', [
            'benchmark' => $benchmarkDataset,
            'reports' => $reports,
            'failedContractRuns' => $failedContractRuns,
        ]);
    }

    public function downloadJson(ToolValidationReport $report): Response
    {
        return response(
            json_encode($report->only(['id', 'analysis_run_id', 'benchmark_dataset_id', 'analysis_tool_id', 'taxonomy', 'metrics', 'macro_precision', 'macro_recall', 'macro_f1', 'micro_precision', 'micro_recall', 'micro_f1', 'generated_at']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            200,
            [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="tool_validation_report_'.$report->id.'.json"',
            ]
        );
    }

    public function downloadCsv(ToolValidationReport $report): Response
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['category_code', 'tp', 'fp', 'fn', 'tn', 'precision', 'recall', 'f1', 'support']);

        foreach ($report->metrics['per_category'] ?? [] as $categoryCode => $row) {
            fputcsv($handle, [
                $categoryCode,
                $row['tp'], $row['fp'], $row['fn'], $row['tn'],
                $row['precision'], $row['recall'], $row['f1'], $row['support'],
            ]);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="tool_validation_report_'.$report->id.'.csv"',
        ]);
    }
}
