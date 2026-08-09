<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\ToolFindingRaw;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 3: raw finding + raw output persistence for a real
 * Phase 1 Dataset contract (not a benchmark) — the full pipeline running
 * against `contracts`/`datasets`, proving the shared engine genuinely
 * works for both targets, not just benchmarks.
 */
class RawFindingPersistenceTest extends TestCase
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

        foreach (AnalysisRun::query()->pluck('id') as $id) {
            $dir = storage_path('app/analysis/run_'.$id);

            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_raw_findings_are_persisted_for_a_phase_one_contract(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['id' => 'f1', 'category' => 'reentrancy-eth', 'severity' => 'High', 'message' => 'Reentrancy in withdraw()', 'confidence' => 'High', 'location' => ['line_start' => 10, 'line_end' => 20]],
            ['id' => 'f2', 'category' => 'unused-return', 'severity' => 'Low', 'message' => 'Unused return value'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $this->assertSame(2, ToolFindingRaw::where('contract_id', $contract->id)->count());

        $finding = ToolFindingRaw::where('contract_id', $contract->id)->where('raw_finding_key', 'f1')->firstOrFail();
        $this->assertSame('reentrancy-eth', $finding->raw_category);
        $this->assertSame('High', $finding->raw_severity);
        $this->assertSame(10, $finding->raw_location['line_start']);
        $this->assertSame($tool->id, $finding->analysis_tool_id);
        $this->assertNull($finding->benchmark_contract_id);
    }

    public function test_the_full_raw_output_file_is_written_to_disk(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();

        $this->assertNotNull($contractRun->raw_output_path);
        $this->assertStringStartsWith('analysis/run_'.$run->id.'/', $contractRun->raw_output_path);
        $this->assertFileExists(storage_path('app/'.$contractRun->raw_output_path));
    }

    public function test_duration_and_exit_code_are_recorded(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]', 0, 1234));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(1234, $contractRun->duration_ms);
        $this->assertSame(0, $contractRun->exit_code);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * @return array{0: Dataset, 1: Contract}
     */
    private function makeDatasetWithContract(): array
    {
        $dataset = Dataset::create([
            'name' => 'Raw Finding Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->makeDatasetWithContract();
        }

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.str_repeat('b', 40);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Source.sol', 'contract Fixture { function withdraw() public {} }');
        $this->dirsToCleanUp[] = $outputPath;

        $contract = Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'category' => 'token',
            'compiler_version' => '0.8.20',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);

        return [$dataset, $contract];
    }

    private function makeTool(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'raw-finding-test-tool-'.uniqid(),
            'name' => 'Raw Finding Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/raw-finding-test-tool',
            'is_enabled' => true,
        ]);
    }
}
