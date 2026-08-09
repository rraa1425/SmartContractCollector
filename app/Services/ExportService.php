<?php

namespace App\Services;

use App\Exceptions\DatasetNotExportableException;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\DatasetExport;
use App\Models\User;
use App\Support\DatasetStoragePath;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * Everything /export needs to turn a completed, verified Dataset into a
 * real download — CSV and JSON built from the `contracts` table (never
 * from dataset.json, never read inside a Blade view), and a ZIP built from
 * an explicit allow-list of on-disk files (dataset.json, quality_report.json,
 * verification_report.json, contracts/**, plus a freshly generated CSV) —
 * never a directory copy, so cache/, state.json, .env, and anything else
 * that happens to live in storage/app/datasets/dataset_XXX simply cannot
 * end up in the archive: they are never referenced anywhere in this class.
 *
 * Export eligibility (see assertExportable()) is the one written decision
 * in docs/PROJECT_PLAN.md's "Data Storage and GitHub Export" section (item
 * 10) that speaks to this exact question: a dataset whose verification
 * failed ("Needs Review") — or whose verification_report.json cannot even
 * be found — is not allowed to be exported until that is resolved. Nothing
 * in the plan carves out a looser rule for local CSV/JSON/ZIP downloads
 * specifically, so the same gate applies to all three formats here.
 */
class ExportService
{
    /**
     * @var list<string>
     */
    private const CSV_COLUMNS = [
        'address',
        'contract_name',
        'category',
        'network',
        'compiler_version',
        'license',
        'source_hash',
        'bytecode_hash',
        'verification_status',
        'creation_block',
        'creation_tx_hash',
        'creator_address',
        'collected_at_utc',
        'balance_wei',
        'transaction_count',
        'creation_date_utc',
        'optimization_used',
        'proxy_status',
        'implementation_address',
    ];

    public function __construct(private readonly VerificationReportService $reports)
    {
    }

    /**
     * Safe to call from a view — performs no writes, never throws.
     */
    public function isExportable(Dataset $dataset): bool
    {
        try {
            $this->assertExportable($dataset);

            return true;
        } catch (DatasetNotExportableException) {
            return false;
        }
    }

    /**
     * Throws DatasetNotExportableException (safe, translated message) unless
     * $dataset is completed AND its verification_report.json says "Ready".
     */
    public function assertExportable(Dataset $dataset): void
    {
        if ($dataset->status !== Dataset::STATUS_COMPLETED) {
            throw new DatasetNotExportableException(__('app.export_forbidden_not_completed'));
        }

        $summary = $this->reports->summarize($dataset->id);

        if ($summary['status_key'] === VerificationReportService::STATUS_NEEDS_REVIEW) {
            throw new DatasetNotExportableException(__('app.export_forbidden_needs_review'));
        }

        if ($summary['status_key'] === VerificationReportService::STATUS_REPORT_MISSING) {
            throw new DatasetNotExportableException(__('app.export_forbidden_report_missing'));
        }
    }

    /**
     * dataset_%03d.<extension> — same zero-padded convention as the on-disk
     * folder name (App\Support\DatasetStoragePath). Just a naming scheme
     * derived from the numeric id; reveals nothing about the server.
     */
    public function filenameFor(Dataset $dataset, string $extension): string
    {
        return sprintf('dataset_%03d.%s', $dataset->id, $extension);
    }

    /**
     * CSV built entirely from the `contracts` table. UTF-8 BOM prefix so
     * Excel opens Arabic contract names/categories correctly instead of
     * mangling them. Only "basic contract fields" as requested — internal
     * storage-relative paths (source_files/bytecode_file/abi_file) are
     * deliberately left out of the CSV.
     */
    public function csvResponse(Dataset $dataset): Response
    {
        return response(
            $this->buildCsvContent($dataset),
            200,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$this->filenameFor($dataset, 'csv').'"',
            ]
        );
    }

    /**
     * JSON built entirely from the `contracts` table plus Dataset metadata
     * columns — never a raw read of dataset.json.
     */
    public function jsonResponse(Dataset $dataset): Response
    {
        $payload = $this->buildJsonPayload($dataset);

        return response(
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            200,
            [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="'.$this->filenameFor($dataset, 'json').'"',
            ]
        );
    }

    /**
     * @return array{dataset: array<string, mixed>, contracts: list<array<string, mixed>>}
     */
    public function buildJsonPayload(Dataset $dataset): array
    {
        $contracts = Contract::query()
            ->where('dataset_id', $dataset->id)
            ->orderBy('contract_name')
            ->get();

        return [
            'dataset' => [
                'id' => $dataset->id,
                'name' => $dataset->name,
                'status' => $dataset->status,
                'target_count' => $dataset->target_count,
                'contracts_count' => $dataset->contracts_count,
                'accepted_count' => $dataset->accepted_count,
                'rejected_count' => $dataset->rejected_count,
                'duplicate_count' => $dataset->duplicate_count,
                'verification_status' => $dataset->verification_status,
                'completed_at' => optional($dataset->completed_at)->toIso8601String(),
            ],
            'contracts' => $contracts->map(fn (Contract $contract) => [
                'address' => $contract->address,
                'contract_name' => $contract->contract_name,
                'category' => $contract->category,
                'network' => $contract->network,
                'compiler_version' => $contract->compiler_version,
                'license' => $contract->license,
                'source_hash' => $contract->source_hash,
                'bytecode_hash' => $contract->bytecode_hash,
                'verification_status' => $contract->verification_status,
                'source_files' => $contract->source_files,
                'bytecode_file' => $contract->bytecode_file,
                'abi_file' => $contract->abi_file,
                'creation_block' => $contract->creation_block,
                'creation_tx_hash' => $contract->creation_tx_hash,
                'creator_address' => $contract->creator_address,
                'collected_at_utc' => optional($contract->collected_at_utc)->toIso8601String(),
                'balance_wei' => $contract->balance_wei,
                'transaction_count' => $contract->transaction_count,
                'creation_date_utc' => optional($contract->creation_date_utc)->toIso8601String(),
                // Raw true/false/null — JSON natively distinguishes all
                // three, so no special-casing is needed here (contrast with
                // buildCsvContent() below, where CSV has no native null).
                'optimization_used' => $contract->optimization_used,
                'proxy_status' => $contract->proxy_status,
                'implementation_address' => $contract->implementation_address,
            ])->values()->all(),
        ];
    }

    /**
     * Builds a real ZIP file on disk (a temp file — the caller is
     * responsible for streaming it back and deleting it, e.g. via
     * response()->download(...)->deleteFileAfterSend(true)) containing only:
     *   - dataset.json, quality_report.json, verification_report.json
     *     (each added only if actually present — a missing one is skipped,
     *     never fatal, since the CSV/contracts data is still valid),
     *   - contracts/** (recursively, entry names rebuilt relative to the
     *     dataset folder — never the raw absolute disk path),
     *   - a freshly generated contracts.csv.
     * Nothing else is ever referenced, so cache/, state.json, .env, and any
     * other file that might exist in the dataset folder can never be added
     * — there is no code path that would add them.
     *
     * Throws DatasetNotExportableException (never a raw filesystem error,
     * never a 500) if the dataset's output folder cannot be found at all.
     */
    public function buildZipFile(Dataset $dataset): string
    {
        $datasetPath = $this->resolveDatasetPath($dataset->id);

        if ($datasetPath === null || ! is_dir($datasetPath)) {
            throw new DatasetNotExportableException(__('app.export_forbidden_files_missing'));
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'export_');

        if ($tmpPath === false) {
            throw new RuntimeException('Could not allocate a temporary file for the export ZIP.');
        }

        $zip = new ZipArchive();

        if ($zip->open($tmpPath, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            throw new RuntimeException('Could not create the export ZIP archive.');
        }

        foreach (['dataset.json', 'quality_report.json', 'verification_report.json'] as $reportFile) {
            $fullPath = $datasetPath.DIRECTORY_SEPARATOR.$reportFile;

            if (is_file($fullPath)) {
                $zip->addFile($fullPath, $reportFile);
            }
        }

        $contractsPath = $datasetPath.DIRECTORY_SEPARATOR.'contracts';

        if (is_dir($contractsPath)) {
            foreach (File::allFiles($contractsPath) as $file) {
                $absolute = $file->getPathname();
                $relative = 'contracts/'.str_replace('\\', '/', substr($absolute, strlen($contractsPath) + 1));

                // Defensive only: entries are always built from a real,
                // already-guarded on-disk enumeration, never from
                // user-supplied input — this can't actually trigger.
                if (str_contains($relative, '..')) {
                    continue;
                }

                $zip->addFile($absolute, $relative);
            }
        }

        $zip->addFromString('contracts.csv', $this->buildCsvContent($dataset));

        $zip->close();

        return $tmpPath;
    }

    /**
     * Writes one dataset_exports row. Called only after a download has
     * actually been produced successfully — never for a blocked attempt.
     */
    public function recordExport(Dataset $dataset, string $format, ?User $user): void
    {
        DatasetExport::create([
            'dataset_id' => $dataset->id,
            'format' => $format,
            'exported_by' => $user?->id,
            'exported_at' => now(),
        ]);
    }

    /**
     * Public so App\Services\DatasetReleaseService can reuse the exact same
     * CSV content for a release package's contracts.csv — never a second,
     * slightly-different CSV builder (see rule against a third export
     * system in the Phase 1 closure plan).
     */
    public function buildCsvContent(Dataset $dataset): string
    {
        $contracts = Contract::query()
            ->where('dataset_id', $dataset->id)
            ->orderBy('contract_name')
            ->get();

        $handle = fopen('php://temp', 'r+');

        // UTF-8 BOM so Excel recognizes the encoding and renders Arabic
        // contract names/categories correctly instead of mangling them.
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::CSV_COLUMNS);

        foreach ($contracts as $contract) {
            fputcsv($handle, [
                $contract->address,
                $contract->contract_name,
                $contract->category,
                $contract->network,
                $contract->compiler_version,
                $contract->license,
                $contract->source_hash,
                $contract->bytecode_hash,
                $contract->verification_status,
                $contract->creation_block,
                $contract->creation_tx_hash,
                $contract->creator_address,
                optional($contract->collected_at_utc)->toIso8601String(),
                $contract->balance_wei,
                $contract->transaction_count,
                optional($contract->creation_date_utc)->toIso8601String(),
                self::csvBoolean($contract->optimization_used),
                self::csvBoolean($contract->proxy_status),
                $contract->implementation_address,
            ]);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    /**
     * fputcsv() has no native null — a naive `true`/`false` cast would
     * render both `false` and `null` as an empty string, exactly the
     * ambiguity this batch's addendum forbids. `false` is written as "0"
     * (a real value), `null` stays an empty string (via CSV_COLUMNS's
     * ordinary null-to-empty handling), and never the two conflated.
     */
    private static function csvBoolean(?bool $value): ?string
    {
        return match ($value) {
            true => '1',
            false => '0',
            null => null,
        };
    }

    private function resolveDatasetPath(int $datasetId): ?string
    {
        try {
            return DatasetStoragePath::forId($datasetId);
        } catch (RuntimeException) {
            return null;
        }
    }
}
