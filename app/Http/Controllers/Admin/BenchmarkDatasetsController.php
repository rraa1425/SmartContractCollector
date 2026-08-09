<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\Analysis\AnalysisRunException;
use App\Exceptions\Analysis\BenchmarkImportException;
use App\Http\Controllers\Controller;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkDataset;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\AnalysisToolRegistry;
use App\Services\Analysis\BenchmarkImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\View\View;

/**
 * Admin-only: importing a benchmark ZIP and triggering a tool validation
 * run against it. Viewing results (App\Http\Controllers\
 * ToolValidationController) is public, same access level as /verify —
 * only these mutating actions require admin.
 */
class BenchmarkDatasetsController extends Controller
{
    public function __construct(
        private readonly BenchmarkImportService $importer,
        private readonly AnalysisRunService $runs,
        private readonly AnalysisToolRegistry $registry,
    ) {
    }

    public function index(): View
    {
        $this->registry->ensureSeeded();

        return view('admin.benchmarks.index', [
            'benchmarks' => BenchmarkDataset::query()->withCount('contracts')->latest('id')->get(),
            'tools' => AnalysisTool::query()->where('is_enabled', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['benchmark_zip' => ['required', 'file', 'max:'.((int) config('analysis.benchmark_max_zip_size_bytes') / 1024)]]);

        $tmpPath = $request->file('benchmark_zip')->getRealPath();

        try {
            $this->importer->importFromZip($tmpPath);
        } catch (BenchmarkImportException $exception) {
            return redirect()->route('admin.benchmarks.index')->withErrors(['benchmark' => $exception->getMessage()]);
        }

        return redirect()->route('admin.benchmarks.index')->with('status', 'benchmark-imported');
    }

    public function validateWithTool(Request $request, BenchmarkDataset $benchmarkDataset): RedirectResponse
    {
        $validated = $request->validate(['analysis_tool_id' => ['required', 'integer']]);

        $tool = AnalysisTool::query()->findOrFail($validated['analysis_tool_id']);

        try {
            $run = $this->runs->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmarkDataset, $request->user());
            $this->runs->dispatch($run);
        } catch (AnalysisRunException $exception) {
            return redirect()->route('admin.benchmarks.index')->withErrors(['benchmark' => $exception->getMessage()]);
        }

        return redirect()->route('admin.benchmarks.index')->with('status', 'validation-started');
    }
}
