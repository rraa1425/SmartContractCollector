<?php

namespace Tests\Feature;

use App\Exceptions\Analysis\AnalysisReleaseException;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRelease;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolFindingRaw;
use App\Services\Analysis\AgreementRecordService;
use App\Services\Analysis\AnalysisReleaseService;
use App\Services\Analysis\ConsensusLabelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers Phase 2 batch 7: App\Services\Analysis\AnalysisReleaseService —
 * publishability checks (section 7.5), the full build lifecycle
 * (draft -> building -> released, atomic rename, checksummed ZIP), and
 * that download only ever serves an actually-released package.
 */
class AnalysisReleaseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $dirsToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->dirsToCleanUp as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_a_release_cannot_be_created_while_a_run_is_still_in_progress(): void
    {
        $dataset = $this->makeCompletedDataset();
        $this->makeContract($dataset, 'a');

        AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $this->makeTool()->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_RUNNING, 'contracts_total' => 1, 'config_snapshot' => [],
        ]);

        $this->expectException(AnalysisReleaseException::class);

        app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null);
    }

    public function test_a_release_cannot_be_created_with_open_conflicts_unless_explicitly_allowed(): void
    {
        [$dataset] = $this->makeScenarioWithOpenConflict();

        $this->expectException(AnalysisReleaseException::class);

        app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null, false);
    }

    public function test_a_release_can_be_created_with_open_conflicts_when_explicitly_allowed(): void
    {
        [$dataset] = $this->makeScenarioWithOpenConflict();

        $release = app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null, true);

        $this->assertSame(AnalysisRelease::STATUS_DRAFT, $release->status);
        $this->assertGreaterThan(0, $release->unresolved_conflicts_count);
    }

    public function test_duplicate_version_is_rejected(): void
    {
        $dataset = $this->makeCompletedDataset();
        $this->makeContract($dataset, 'a');

        app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null);

        $this->expectException(AnalysisReleaseException::class);

        app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null);
    }

    public function test_building_a_release_produces_a_checksummed_openable_zip_with_the_full_package_structure(): void
    {
        [$dataset] = $this->makeScenarioWithUnanimousLabel();

        $service = app(AnalysisReleaseService::class);
        $release = $service->createDraft($dataset, '1.0.0', 'swc', null);
        $service->build($release);
        $release->refresh();

        $this->assertSame(AnalysisRelease::STATUS_RELEASED, $release->status);
        $this->assertNotNull($release->package_sha256);
        $this->assertNotNull($release->package_path);

        $path = $service->packagePath($release);
        $this->assertFileExists($path);
        $this->assertSame($release->package_sha256, hash_file('sha256', $path));

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $prefix = 'analysis-release-v1.0.0/';
        $this->assertContains($prefix.'base_dataset/contracts.csv', $names);
        $this->assertContains($prefix.'analysis/consensus_labels.csv', $names);
        $this->assertContains($prefix.'analysis/consensus_labels.json', $names);
        $this->assertContains($prefix.'analysis/tool_findings.csv', $names);
        $this->assertContains($prefix.'analysis/normalized_findings.csv', $names);
        $this->assertContains($prefix.'reports/tool_accuracy_report.json', $names);
        $this->assertContains($prefix.'reports/disagreement_report.json', $names);
        $this->assertContains($prefix.'reports/audit_execution_report.json', $names);
        $this->assertContains($prefix.'reports/consensus_label_report.json', $names);
        $this->assertContains($prefix.'documentation/datasheet.md', $names);
        $this->assertContains($prefix.'documentation/methodology.md', $names);
        $this->assertContains($prefix.'documentation/taxonomy_mapping.json', $names);
        $this->assertContains($prefix.'release_manifest.json', $names);
        $this->assertContains($prefix.'README.md', $names);
        $this->assertContains($prefix.'LICENSE', $names);
    }

    public function test_the_fingerprint_is_deterministic_and_content_sensitive(): void
    {
        [$dataset] = $this->makeScenarioWithUnanimousLabel();

        $fingerprintService = app(\App\Services\Analysis\AnalysisReleaseFingerprintService::class);
        $first = $fingerprintService->calculate($dataset);
        $second = $fingerprintService->calculate($dataset);

        $this->assertSame($first, $second);

        NormalizedFinding::where('contract_id', $dataset->contracts()->first()->id)->update(['severity' => 'critical']);

        $third = $fingerprintService->calculate($dataset);
        $this->assertNotSame($first, $third);
    }

    public function test_download_only_serves_an_actually_released_package(): void
    {
        $dataset = $this->makeCompletedDataset();
        $this->makeContract($dataset, 'a');

        $release = app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null);

        $this->get(route('analysis-releases.download', $release))->assertNotFound();
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * A completed dataset that passes ExportService::isExportable() (a
     * "Ready" verification_report.json on disk) — the same fixture pattern
     * tests\Feature\DatasetReleaseTest uses.
     */
    private function makeCompletedDataset(): Dataset
    {
        $dataset = Dataset::create([
            'name' => 'Release Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));

        if (is_dir($outputPath)) {
            $dataset->delete();

            return $this->makeCompletedDataset();
        }

        $this->dirsToCleanUp[] = $outputPath;
        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/verification_report.json', json_encode([
            'generated_at_utc' => now()->toIso8601String(),
            'target' => 1, 'record_count' => 1,
            'checks' => [
                'target_count_reached' => true, 'no_duplicate_contract_address' => true,
                'no_duplicate_source_hash' => true, 'no_duplicate_bytecode_hash' => true,
                'solidity_files_present' => true, 'abi_present_and_valid' => true, 'bytecode_present' => true,
            ],
            'duplicate_contract_addresses' => [], 'duplicate_source_hashes' => [], 'duplicate_bytecode_hashes' => [],
            'missing_solidity_files' => [], 'missing_or_invalid_abi' => [], 'missing_bytecode_files' => [],
            'passed' => true, 'status' => 'Ready',
        ]));

        return $dataset;
    }

    private function makeContract(Dataset $dataset, string $suffix): Contract
    {
        static $counter = 0;
        $counter++;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_pad((string) $counter, 40, '0', STR_PAD_LEFT),
            'contract_name' => 'ReleaseFixture'.$suffix.$counter,
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);
    }

    private function makeTool(string $groupKey = AnalysisTool::GROUP_A): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'release-test-tool-'.uniqid(),
            'name' => 'Release Test Tool',
            'group_key' => $groupKey,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/release-test-tool',
            'is_enabled' => true,
            'last_checked_version' => '1.0.0',
        ]);
    }

    private function runTool(Dataset $dataset, AnalysisTool $tool, Contract $contract, ?string $categoryCode): AnalysisRun
    {
        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => 1, 'contracts_processed' => 1,
            'contracts_succeeded' => 1, 'contracts_failed' => 0, 'config_snapshot' => [], 'completed_at' => now(),
        ]);

        $contractRun = AnalysisContractRun::create([
            'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
            'status' => AnalysisContractRun::STATUS_SUCCEEDED, 'findings_count' => $categoryCode ? 1 : 0,
            'duration_ms' => 500, 'completed_at' => now(),
        ]);

        if ($categoryCode !== null) {
            $rawFinding = ToolFindingRaw::create([
                'analysis_contract_run_id' => $contractRun->id, 'analysis_tool_id' => $tool->id, 'contract_id' => $contract->id,
                'raw_category' => strtolower($categoryCode), 'raw_payload' => [],
            ]);

            NormalizedFinding::create([
                'tool_finding_raw_id' => $rawFinding->id, 'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
                'analysis_tool_id' => $tool->id, 'taxonomy' => 'swc', 'category_code' => $categoryCode, 'category_name' => $categoryCode,
                'severity' => 'high', 'message' => 'found', 'normalized_fingerprint' => hash('sha256', uniqid('', true)),
                'status' => NormalizedFinding::STATUS_MAPPED,
            ]);
        }

        return $run;
    }

    /**
     * @return array{0: Dataset}
     */
    private function makeScenarioWithUnanimousLabel(): array
    {
        $dataset = $this->makeCompletedDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        $this->runTool($dataset, $toolA, $contract, 'SWC-107');
        $this->runTool($dataset, $toolB, $contract, 'SWC-107');

        app(AgreementRecordService::class)->computeForDataset($dataset);
        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        return [$dataset];
    }

    /**
     * @return array{0: Dataset}
     */
    private function makeScenarioWithOpenConflict(): array
    {
        $dataset = $this->makeCompletedDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_A);

        $this->runTool($dataset, $toolA, $contract, 'SWC-107');
        $this->runTool($dataset, $toolB, $contract, null);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        return [$dataset];
    }
}
