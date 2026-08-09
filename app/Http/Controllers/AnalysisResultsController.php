<?php

namespace App\Http\Controllers;

use App\Models\NormalizedFinding;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * "نتائج التحليل" — public (same access level as /verify and /export, no
 * auth required): every normalized finding, filterable, with a link back
 * to its raw finding. Never loads a raw_payload here — NormalizedFinding
 * itself carries no such column (see App\Models\ToolFindingRaw for that).
 */
class AnalysisResultsController extends Controller
{
    public function index(Request $request): View
    {
        $findings = $this->filtered($request)
            ->with(['contract:id,address,contract_name,dataset_id', 'tool:id,name', 'rawFinding:id,analysis_contract_run_id'])
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('analysis-results.index', [
            'findings' => $findings,
            'filters' => $request->only(['contract_id', 'analysis_tool_id', 'taxonomy', 'category_code', 'severity', 'status']),
        ]);
    }

    public function exportCsv(Request $request): Response
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['contract_address', 'tool', 'taxonomy', 'category_code', 'category_name', 'severity', 'file_path', 'line_start', 'line_end', 'status']);

        $this->filtered($request)->with(['contract:id,address', 'tool:id,name'])->orderBy('id')->chunk(500, function ($chunk) use ($handle) {
            foreach ($chunk as $finding) {
                fputcsv($handle, [
                    $finding->contract?->address, $finding->tool?->name, $finding->taxonomy,
                    $finding->category_code, $finding->category_name, $finding->severity,
                    $finding->file_path, $finding->line_start, $finding->line_end, $finding->status,
                ]);
            }
        });

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="normalized_findings.csv"',
        ]);
    }

    public function exportJson(Request $request): Response
    {
        $rows = $this->filtered($request)
            ->with(['contract:id,address', 'tool:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (NormalizedFinding $finding) => [
                'contract_address' => $finding->contract?->address,
                'tool' => $finding->tool?->name,
                'taxonomy' => $finding->taxonomy,
                'category_code' => $finding->category_code,
                'category_name' => $finding->category_name,
                'severity' => $finding->severity,
                'confidence' => $finding->confidence,
                'file_path' => $finding->file_path,
                'line_start' => $finding->line_start,
                'line_end' => $finding->line_end,
                'function_name' => $finding->function_name,
                'message' => $finding->message,
                'status' => $finding->status,
            ]);

        return response(
            json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            200,
            ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="normalized_findings.json"']
        );
    }

    private function filtered(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        return NormalizedFinding::query()
            ->when($request->filled('contract_id'), fn ($q) => $q->where('contract_id', $request->integer('contract_id')))
            ->when($request->filled('analysis_tool_id'), fn ($q) => $q->where('analysis_tool_id', $request->integer('analysis_tool_id')))
            ->when($request->filled('taxonomy'), fn ($q) => $q->where('taxonomy', $request->string('taxonomy')))
            ->when($request->filled('category_code'), fn ($q) => $q->where('category_code', $request->string('category_code')))
            ->when($request->filled('severity'), fn ($q) => $q->where('severity', $request->string('severity')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')));
    }
}
