<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRelease;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolFindingRaw;
use App\Models\User;
use App\Services\Analysis\AgreementRecordService;
use App\Services\Analysis\AnalysisReleaseService;
use App\Services\Analysis\ConsensusLabelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers cross-cutting security properties of Phase 2 batch 7's release
 * surface: only an admin may create/retry an App\Models\AnalysisRelease,
 * a non-released package is never downloadable, and the built package
 * never leaks a filesystem path, an executable path/Docker image, or raw
 * stderr into its JSON/CSV content.
 */
class AnalysisSecurityTest extends TestCase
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

    public function test_a_member_cannot_create_an_analysis_release(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $dataset = $this->makeCompletedDataset();

        $response = $this->actingAs($member)->post(route('analysis-releases.store', $dataset), ['version' => '1.0.0']);

        $response->assertForbidden();
        $this->assertDatabaseCount('analysis_releases', 0);
    }

    public function test_a_viewer_cannot_retry_an_analysis_release(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER, 'is_active' => true]);
        $dataset = $this->makeCompletedDataset();
        $this->makeContract($dataset, 'a');
        $release = app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null);
        $release->update(['status' => AnalysisRelease::STATUS_FAILED]);

        $response = $this->actingAs($viewer)->post(route('analysis-releases.retry', $release));

        $response->assertForbidden();
    }

    public function test_an_admin_can_create_an_analysis_release(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $dataset = $this->makeCompletedDataset();
        $this->makeContract($dataset, 'a');

        $response = $this->actingAs($admin)->post(route('analysis-releases.store', $dataset), ['version' => '1.0.0']);

        $response->assertRedirect(route('collect.show', $dataset));
        $this->assertDatabaseCount('analysis_releases', 1);
    }

    public function test_a_failed_release_is_never_downloadable(): void
    {
        $dataset = $this->makeCompletedDataset();
        $this->makeContract($dataset, 'a');
        $release = app(AnalysisReleaseService::class)->createDraft($dataset, '1.0.0', 'swc', null);
        $release->update(['status' => AnalysisRelease::STATUS_FAILED]);

        $this->get(route('analysis-releases.download', $release))->assertNotFound();
    }

    public function test_the_built_package_never_leaks_a_filesystem_path_executable_path_or_docker_image(): void
    {
        $dataset = $this->makeCompletedDataset();
        $contract = $this->makeContract($dataset, 'a');
        $tool = AnalysisTool::create([
            'key' => 'security-test-tool-'.uniqid(), 'name' => 'Security Test Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/very/secret/local/path/to/tool', 'docker_image' => 'secret-registry.internal/tool:latest',
            'is_enabled' => true, 'last_checked_version' => '1.0.0',
        ]);

        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => 1, 'contracts_processed' => 1,
            'contracts_succeeded' => 1, 'contracts_failed' => 0, 'config_snapshot' => [], 'completed_at' => now(),
        ]);

        $contractRun = AnalysisContractRun::create([
            'analysis_run_id' => $run->id, 'contract_id' => $contract->id, 'status' => AnalysisContractRun::STATUS_SUCCEEDED,
            'findings_count' => 1, 'raw_output_path' => 'analysis/run_'.$run->id.'/contracts/contract_'.$contract->id.'/raw/output.json',
            'stderr_excerpt' => 'Warning: internal stack trace at /very/secret/local/path/to/tool/src/main.rs:42', 'completed_at' => now(),
        ]);

        $rawFinding = ToolFindingRaw::create([
            'analysis_contract_run_id' => $contractRun->id, 'analysis_tool_id' => $tool->id, 'contract_id' => $contract->id,
            'raw_category' => 'swc-107', 'raw_payload' => ['note' => 'no secrets here'],
        ]);

        NormalizedFinding::create([
            'tool_finding_raw_id' => $rawFinding->id, 'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
            'analysis_tool_id' => $tool->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107', 'category_name' => 'Reentrancy',
            'severity' => 'high', 'message' => 'found', 'normalized_fingerprint' => hash('sha256', uniqid('', true)),
            'status' => NormalizedFinding::STATUS_MAPPED,
        ]);

        app(AgreementRecordService::class)->computeForDataset($dataset);
        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $service = app(AnalysisReleaseService::class);
        $release = $service->createDraft($dataset, '1.0.0', 'swc', null);
        $service->build($release);
        $release->refresh();

        $this->assertSame(AnalysisRelease::STATUS_RELEASED, $release->status);

        $zip = new \ZipArchive();
        $zip->open($service->packagePath($release));

        $forbidden = ['/very/secret/local/path', 'secret-registry.internal', storage_path('app'), 'stack trace'];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);

            if (! str_ends_with($name, '.json') && ! str_ends_with($name, '.csv') && ! str_ends_with($name, '.md')) {
                continue;
            }

            $content = $zip->getFromName($name);

            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString($needle, $content, "Leaked \"{$needle}\" into {$name}");
            }
        }

        $zip->close();
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeCompletedDataset(): Dataset
    {
        $dataset = Dataset::create([
            'name' => 'Security Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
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
            'contract_name' => 'SecurityFixture'.$suffix.$counter,
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);
    }
}
