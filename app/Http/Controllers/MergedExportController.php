<?php

namespace App\Http\Controllers;

use App\Exceptions\MergedExportException;
use App\Models\Dataset;
use App\Services\MergedExportService;
use App\Services\MergedExportZipBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The "merge mode" on /export (App\Http\Controllers\ExportController::
 * index() itself is untouched): combine several already-completed,
 * already-verified Datasets into one merged/deduplicated CSV, JSON, or ZIP
 * download. Every action here is a POST from the same /export page (never
 * a new page) — see resources/views/export/index.blade.php's merge action
 * bar. All the actual merging/deduplication/streaming logic lives in
 * App\Services\MergedExportService and App\Services\MergedExportZipBuilder;
 * this Controller only validates the request and wires HTTP in and out,
 * matching App\Http\Controllers\ExportController's existing split.
 */
class MergedExportController extends Controller
{
    public function __construct(
        private readonly MergedExportService $merger,
        private readonly MergedExportZipBuilder $zipBuilder,
    ) {
    }

    /**
     * The real, server-side answer behind "تحديد جميع Datasets الجاهزة" —
     * every currently-exportable dataset's id and its contracts_count sum,
     * computed from the database each time (never just whatever happens to
     * already be rendered in the page).
     */
    public function selectAllReady(): JsonResponse
    {
        $ids = $this->merger->allReadyDatasetIds();

        $contractsTotal = $ids === []
            ? 0
            : (int) Dataset::query()->whereIn('id', $ids)->sum('contracts_count');

        return response()->json([
            'dataset_ids' => $ids,
            'datasets_count' => count($ids),
            'contracts_total' => $contractsTotal,
        ]);
    }

    public function csv(Request $request): StreamedResponse|RedirectResponse
    {
        try {
            [$datasets, $policy] = $this->resolveRequest($request);
        } catch (MergedExportException $exception) {
            return $this->backWithError($exception);
        }

        $plan = $this->merger->plan($datasets, $policy);
        $filename = $this->merger->filenameFor('csv');

        $response = response()->streamDownload(function () use ($datasets, $plan) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, MergedExportService::CSV_COLUMNS);

            foreach ($this->merger->streamRows($datasets, $plan) as $row) {
                fputcsv($handle, array_map(
                    static fn (string $column) => $row[$column] ?? null,
                    MergedExportService::CSV_COLUMNS
                ));
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);

        $this->merger->recordExport($datasets, 'csv', $policy, $plan, $request->user());

        return $response;
    }

    public function json(Request $request): StreamedResponse|RedirectResponse
    {
        try {
            [$datasets, $policy] = $this->resolveRequest($request);
        } catch (MergedExportException $exception) {
            return $this->backWithError($exception);
        }

        $plan = $this->merger->plan($datasets, $policy);
        $filename = $this->merger->filenameFor('json');
        $merger = $this->merger;

        $response = response()->streamDownload(function () use ($datasets, $plan, $policy, $merger) {
            $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

            echo '{';
            echo '"exported_at":'.json_encode(now()->toIso8601String()).',';
            echo '"format_version":"1.0",';
            echo '"selection":'.json_encode([
                'datasets_count' => $datasets->count(),
                'dataset_ids' => $datasets->pluck('id')->values()->all(),
                'deduplication_policy' => $policy,
            ], $jsonFlags).',';
            echo '"summary":'.json_encode([
                'contracts_before_deduplication' => $plan['before_count'],
                'contracts_exported' => $plan['kept_count'],
                'duplicates_removed' => $plan['duplicates_removed'],
                'conflicts' => count($plan['conflicts']),
            ], $jsonFlags).',';
            echo '"datasets":'.json_encode($datasets->map(static fn (Dataset $dataset) => [
                'id' => $dataset->id,
                'name' => $dataset->name,
                'contracts_count' => (int) $dataset->contracts_count,
            ])->values()->all(), $jsonFlags).',';
            echo '"contracts":[';

            $first = true;

            foreach ($merger->streamRows($datasets, $plan) as $row) {
                unset($row['_zip_entry_dir']);
                echo ($first ? '' : ',').json_encode($row, $jsonFlags);
                $first = false;
            }

            echo ']}';
        }, $filename, ['Content-Type' => 'application/json']);

        $this->merger->recordExport($datasets, 'json', $policy, $plan, $request->user());

        return $response;
    }

    public function zip(Request $request): mixed
    {
        try {
            [$datasets, $policy] = $this->resolveRequest($request);
        } catch (MergedExportException $exception) {
            return $this->backWithError($exception);
        }

        $plan = $this->merger->plan($datasets, $policy);
        $tmpPath = $this->zipBuilder->build($datasets, $plan, $this->merger->streamRows($datasets, $plan), $policy);

        $this->merger->recordExport($datasets, 'zip', $policy, $plan, $request->user());

        return response()
            ->download($tmpPath, $this->merger->filenameFor('zip'))
            ->deleteFileAfterSend(true);
    }

    /**
     * @return array{0: \Illuminate\Support\Collection<int, Dataset>, 1: string}
     */
    private function resolveRequest(Request $request): array
    {
        $validator = Validator::make($request->all(), [
            'dataset_ids' => ['required', 'array', 'min:1'],
            'dataset_ids.*' => ['integer'],
            'deduplication_policy' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            throw new MergedExportException(__('app.merged_export_error_no_selection'));
        }

        $policy = (string) $request->input('deduplication_policy', MergedExportService::POLICY_ADDRESS);

        if (! in_array($policy, MergedExportService::POLICIES, true)) {
            throw new MergedExportException(__('app.merged_export_error_invalid_policy'));
        }

        $datasets = $this->merger->resolveSelection((array) $request->input('dataset_ids', []));

        return [$datasets, $policy];
    }

    private function backWithError(MergedExportException $exception): RedirectResponse
    {
        return redirect()->route('export.index')->withErrors(['merge' => $exception->getMessage()]);
    }
}
