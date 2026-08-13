<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\ContractAnalysisStateResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers App\Services\Analysis\ContractAnalysisStateResolver — the single
 * place resolving which analysis action ("تحليل العقد" / "عرض حالة
 * التحليل" / "متابعة التحليل" / "عرض نتيجة التحليل" / "عرض تفاصيل الفشل")
 * a contract's row/card should show. Every run here is created via
 * AnalysisRunService::createRun() and then driven by hand (model
 * ->update()) — never ->dispatch() — so no real (or faked) job ever runs;
 * this file only exercises the resolver's own read-only projection.
 */
class ContractAnalysisStateResolverTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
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

    public function test_a_never_analyzed_eligible_contract_resolves_to_start(): void
    {
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_START, $state['action']);
        $this->assertTrue($state['eligible']);
        $this->assertNull($state['run']);
    }

    public function test_an_unverified_contract_with_no_history_resolves_to_ineligible(): void
    {
        $contract = $this->makeEligibleContract(['verification_status' => 'Needs Review']);
        $this->makeReadySlither();

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_INELIGIBLE, $state['action']);
        $this->assertFalse($state['eligible']);
        $this->assertSame('not_verified', $state['ineligible_reason']);
    }

    public function test_a_queued_run_resolves_to_view_status(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeReadySlither();
        $run = $this->createRunFor($tool, $contract);
        // createRun() already leaves status=queued — asserted explicitly
        // so this test documents the real status name, never assumed.
        $this->assertSame(AnalysisRun::STATUS_QUEUED, $run->fresh()->status);

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_VIEW_STATUS, $state['action']);
        $this->assertSame($run->id, $state['run']->id);
    }

    public function test_a_running_run_resolves_to_continue(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeReadySlither();
        $run = $this->createRunFor($tool, $contract);
        $run->update(['status' => AnalysisRun::STATUS_RUNNING, 'started_at' => now()]);

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_CONTINUE, $state['action']);
        $this->assertSame($run->id, $state['run']->id);
    }

    public function test_a_succeeded_run_resolves_to_view_result(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeReadySlither();
        $run = $this->createRunFor($tool, $contract);
        $this->markContractRunSucceeded($run);
        $run->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_VIEW_RESULT, $state['action']);
        $this->assertSame($run->id, $state['run']->id);
        $this->assertSame(1, $state['completed_result_count']);
    }

    public function test_a_failed_run_resolves_to_view_failure(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeReadySlither();
        $run = $this->createRunFor($tool, $contract);
        AnalysisContractRun::query()->where('analysis_run_id', $run->id)
            ->update(['status' => AnalysisContractRun::STATUS_FAILED, 'failure_category' => 'tool_error']);
        $run->update(['status' => AnalysisRun::STATUS_FAILED, 'failed_at' => now()]);

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_VIEW_FAILURE, $state['action']);
        $this->assertSame($run->id, $state['run']->id);
    }

    public function test_a_newer_active_run_takes_priority_over_an_older_completed_result(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeReadySlither();

        $olderRun = $this->createRunFor($tool, $contract);
        $this->markContractRunSucceeded($olderRun);
        $olderRun->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()->subHour()]);

        // A fresh re-analysis was started after that completed result.
        $newerRun = $this->createRunFor($tool, $contract);

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_VIEW_STATUS, $state['action']);
        $this->assertSame($newerRun->id, $state['run']->id);
        // The older completed result must still be reachable, never hidden.
        $this->assertNotNull($state['secondary_run']);
        $this->assertSame($olderRun->id, $state['secondary_run']->id);
    }

    public function test_a_newer_failed_run_surfaces_the_older_completed_result_as_secondary(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeReadySlither();

        $olderRun = $this->createRunFor($tool, $contract);
        $this->markContractRunSucceeded($olderRun);
        $olderRun->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()->subHour()]);

        $newerRun = $this->createRunFor($tool, $contract);
        AnalysisContractRun::query()->where('analysis_run_id', $newerRun->id)
            ->update(['status' => AnalysisContractRun::STATUS_FAILED, 'failure_category' => 'tool_error']);
        $newerRun->update(['status' => AnalysisRun::STATUS_FAILED, 'failed_at' => now()]);

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_VIEW_FAILURE, $state['action']);
        $this->assertSame($newerRun->id, $state['run']->id);
        $this->assertNotNull($state['secondary_run']);
        $this->assertSame($olderRun->id, $state['secondary_run']->id);
    }

    public function test_a_result_for_a_previous_source_fingerprint_is_not_presented_as_current(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeReadySlither();
        $run = $this->createRunFor($tool, $contract);
        $this->markContractRunSucceeded($run);
        $run->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);
        $contract->update(['source_hash' => hash('sha256', 'contract UpdatedFixture {}')]);

        $state = app(ContractAnalysisStateResolver::class)->resolveOne($contract->fresh());

        $this->assertSame(ContractAnalysisStateResolver::ACTION_START, $state['action']);
        $this->assertSame(0, $state['completed_result_count']);
    }

    public function test_resolve_many_matches_resolve_one_for_every_contract_without_n_plus_one(): void
    {
        $tool = $this->makeReadySlither();
        $contracts = collect();

        for ($i = 0; $i < 5; $i++) {
            $contracts->push($this->makeEligibleContract());
        }

        // Give two of them real history (one queued, one succeeded) so the
        // batch resolution exercises more than the trivial "never
        // analyzed" branch.
        $run1 = $this->createRunFor($tool, $contracts[0]);
        $run2 = $this->createRunFor($tool, $contracts[1]);
        $this->markContractRunSucceeded($run2);
        $run2->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        DB::enableQueryLog();
        $states = app(ContractAnalysisStateResolver::class)->resolveMany($contracts, $tool);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // One query for every AnalysisContractRun row touching these
        // contracts (plus its eager-loaded run) — never one query per
        // contract. A generous ceiling (well under 5, the contract count)
        // proves this isn't N+1 without pinning an exact brittle number.
        $this->assertLessThan(5, $queryCount);

        $this->assertSame(ContractAnalysisStateResolver::ACTION_VIEW_STATUS, $states[$contracts[0]->id]['action']);
        $this->assertSame(ContractAnalysisStateResolver::ACTION_VIEW_RESULT, $states[$contracts[1]->id]['action']);
        $this->assertSame(ContractAnalysisStateResolver::ACTION_START, $states[$contracts[2]->id]['action']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createRunFor(AnalysisTool $tool, Contract $contract): AnalysisRun
    {
        return app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $contract->dataset, null, null, null, $contract
        );
    }

    private function markContractRunSucceeded(AnalysisRun $run): void
    {
        AnalysisContractRun::query()->where('analysis_run_id', $run->id)
            ->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
    }

    private function makeReadySlither(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/slither', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => 'Slither 0.11.6',
        ]);
    }

    private function makeEligibleContract(array $overrides = []): Contract
    {
        $dataset = Dataset::create([
            'name' => 'Resolver Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Source.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => ['Source.sol'],
            'source_hash' => hash('sha256', 'contract Fixture {}'),
            'collected_at_utc' => now(),
        ], $overrides));
    }
}
