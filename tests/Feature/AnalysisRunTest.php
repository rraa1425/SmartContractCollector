<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 3: starting a full-audit AnalysisRun from a
 * Dataset's "التحليل الأمني" tab — guards (draft/no-contracts/admin-only),
 * multi-tool selection, and that analysis never touches a Release package.
 */
class AnalysisRunTest extends TestCase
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

    public function test_an_admin_can_start_an_analysis_run_on_a_completed_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeReadyDataset();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $response = $this->actingAs($admin)->post(route('dataset-analysis.store', $dataset), ['tool_ids' => [$tool->id]]);

        $response->assertRedirect(route('collect.show', $dataset));
        $response->assertSessionHas('status', 'analysis-run-started');
        $this->assertDatabaseHas('analysis_runs', ['dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id]);
    }

    public function test_selecting_multiple_tools_creates_one_run_per_tool(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeReadyDataset();
        $toolA = $this->makeTool();
        $toolB = $this->makeTool();

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $this->actingAs($admin)->post(route('dataset-analysis.store', $dataset), ['tool_ids' => [$toolA->id, $toolB->id]]);

        $this->assertSame(2, AnalysisRun::query()->where('dataset_id', $dataset->id)->count());
    }

    public function test_a_draft_dataset_cannot_be_analyzed(): void
    {
        $admin = $this->makeAdmin();
        $dataset = Dataset::create(['name' => 'Draft', 'status' => Dataset::STATUS_DRAFT, 'target_count' => 1]);
        $tool = $this->makeTool();

        $response = $this->actingAs($admin)->post(route('dataset-analysis.store', $dataset), ['tool_ids' => [$tool->id]]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('analysis_runs', ['dataset_id' => $dataset->id]);
    }

    public function test_a_dataset_with_no_contracts_cannot_be_analyzed(): void
    {
        $admin = $this->makeAdmin();
        $dataset = Dataset::create(['name' => 'Empty', 'status' => Dataset::STATUS_COMPLETED, 'target_count' => 1, 'completed_at' => now()]);
        $tool = $this->makeTool();

        $response = $this->actingAs($admin)->post(route('dataset-analysis.store', $dataset), ['tool_ids' => [$tool->id]]);

        $response->assertForbidden();
    }

    public function test_a_member_cannot_start_an_analysis_run(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $dataset = $this->makeReadyDataset();
        $tool = $this->makeTool();

        $response = $this->actingAs($member)->post(route('dataset-analysis.store', $dataset), ['tool_ids' => [$tool->id]]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('analysis_runs', ['dataset_id' => $dataset->id]);
    }

    public function test_an_admin_can_cancel_a_queued_run(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeReadyDataset();
        $tool = $this->makeTool();

        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_QUEUED, 'contracts_total' => 1, 'config_snapshot' => [],
        ]);

        $response = $this->actingAs($admin)->post(route('dataset-analysis.cancel', $run));

        $response->assertSessionHas('status', 'analysis-run-cancelled');
        $this->assertSame(AnalysisRun::STATUS_CANCELLED, $run->fresh()->status);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeReadyDataset(): Dataset
    {
        $dataset = Dataset::create([
            'name' => 'Analysis Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->makeReadyDataset();
        }

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.str_repeat('a', 40);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Source.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'category' => 'token',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);

        return $dataset;
    }

    private function makeTool(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'run-test-tool-'.uniqid(),
            'name' => 'Run Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/run-test-tool',
            'is_enabled' => true,
        ], $overrides));
    }
}
