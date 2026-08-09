<?php

namespace Tests\Feature;

use App\Jobs\RunCollectorJob;
use App\Models\Dataset;
use App\Models\NetworkStartPoint;
use App\Services\CollectorService;
use App\Services\ContractImportService;
use App\Services\VerificationReportService;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Covers the block-scan starting-point feature (continue / restart /
 * custom — App\Services\CollectorStartPointService, wired into
 * App\Http\Controllers\CollectorController::start() and
 * App\Jobs\RunCollectorJob). No test here ever runs the real
 * collector/collect_etherscan.py process (Bus::fake() intercepts every
 * RunCollectorJob dispatch) or makes a real Etherscan API call
 * (CollectorService is mocked wherever latestBlockNumber() would otherwise
 * be reached) — and every dataset is a throwaway row on the in-memory
 * SQLite database (RefreshDatabase), so none of this can ever touch the
 * real Dataset #7 or any other real dataset.
 */
class CollectorStartPointTest extends TestCase
{
    use RefreshDatabase;

    // -----------------------------------------------------------------
    // 1-2. initial_start_block is captured once and never changes
    // -----------------------------------------------------------------

    public function test_the_first_real_start_for_a_network_saves_initial_start_block(): void
    {
        Bus::fake();
        $this->fakeCollector(latestBlock: 21_000_000);

        $draft = $this->createDraft(['start_mode' => Dataset::START_MODE_RESTART]);

        $this->post(route('collect.start', $draft));

        $this->assertDatabaseHas('network_start_points', [
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'initial_start_block' => 21_000_000,
        ]);
        $this->assertSame(21_000_000, $draft->fresh()->resolved_start_block);
    }

    public function test_initial_start_block_does_not_change_on_a_later_dataset(): void
    {
        Bus::fake();
        NetworkStartPoint::create([
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'initial_start_block' => 20_000_000,
        ]);
        // latestBlockNumber() must never be consulted — the stored value is
        // reused as-is.
        $this->fakeCollector(latestBlock: null, expectLatestBlockCall: false);

        $draft = $this->createDraft(['start_mode' => Dataset::START_MODE_RESTART]);

        $this->post(route('collect.start', $draft));

        $this->assertSame(20_000_000, $draft->fresh()->resolved_start_block);
        $this->assertDatabaseCount('network_start_points', 1);
        $this->assertDatabaseHas('network_start_points', ['initial_start_block' => 20_000_000]);
    }

    // -----------------------------------------------------------------
    // 3. continue starts from the last valid block
    // -----------------------------------------------------------------

    public function test_continue_starts_from_the_last_valid_block_minus_one(): void
    {
        Bus::fake();
        $this->fakeCollector(latestBlock: null, expectLatestBlockCall: false);

        $this->createDataset([
            'status' => Dataset::STATUS_COMPLETED,
            'started_at' => now()->subHour(),
            'current_block' => 19_500_000,
            'blocks_scanned' => 500,
        ]);

        $draft = $this->createDraft(['start_mode' => Dataset::START_MODE_CONTINUE]);

        $this->post(route('collect.start', $draft));

        $this->assertSame(19_499_999, $draft->fresh()->resolved_start_block);
    }

    // -----------------------------------------------------------------
    // 4-5. restart always returns to initial_start_block, never refetches
    // -----------------------------------------------------------------

    public function test_restart_returns_to_initial_start_block(): void
    {
        Bus::fake();
        NetworkStartPoint::create([
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'initial_start_block' => 18_000_000,
        ]);
        $this->fakeCollector(latestBlock: null, expectLatestBlockCall: false);

        // Even with a "valid" continuation candidate on record, restart
        // must ignore it entirely and go straight to initial_start_block.
        $this->createDataset([
            'status' => Dataset::STATUS_COMPLETED,
            'started_at' => now()->subHour(),
            'current_block' => 17_000_000,
            'blocks_scanned' => 100,
        ]);

        $draft = $this->createDraft(['start_mode' => Dataset::START_MODE_RESTART]);

        $this->post(route('collect.start', $draft));

        $this->assertSame(18_000_000, $draft->fresh()->resolved_start_block);
    }

    public function test_restart_never_fetches_a_fresh_latest_block_when_one_is_already_recorded(): void
    {
        Bus::fake();
        NetworkStartPoint::create([
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'initial_start_block' => 18_000_000,
        ]);
        // The mock's "never()" expectation (see fakeCollector()) is itself
        // the assertion here — Mockery fails the test if latestBlockNumber()
        // is called at all.
        $this->fakeCollector(latestBlock: null, expectLatestBlockCall: false);

        $draft = $this->createDraft(['start_mode' => Dataset::START_MODE_RESTART]);

        $response = $this->post(route('collect.start', $draft));

        $response->assertRedirect(route('collect.show', $draft));
    }

    // -----------------------------------------------------------------
    // 6-7. custom mode
    // -----------------------------------------------------------------

    public function test_custom_mode_uses_the_specified_block(): void
    {
        Bus::fake();
        $this->fakeCollector(latestBlock: 21_000_000);

        $draft = $this->createDraft([
            'start_mode' => Dataset::START_MODE_CUSTOM,
            'requested_start_block' => 15_000_000,
        ]);

        $response = $this->post(route('collect.start', $draft));

        $response->assertRedirect(route('collect.show', $draft));
        $this->assertSame(15_000_000, $draft->fresh()->resolved_start_block);
    }

    public function test_custom_block_greater_than_latest_is_rejected(): void
    {
        Bus::fake();
        $this->fakeCollector(latestBlock: 10_000_000);

        $draft = $this->createDraft([
            'start_mode' => Dataset::START_MODE_CUSTOM,
            'requested_start_block' => 10_000_001,
        ]);

        $response = $this->post(route('collect.start', $draft));

        $response->assertSessionHasErrors('start');
        $this->assertSame(Dataset::STATUS_DRAFT, $draft->fresh()->status);
        $this->assertNull($draft->fresh()->resolved_start_block);
        Bus::assertNotDispatched(RunCollectorJob::class);
    }

    // -----------------------------------------------------------------
    // 8. A dataset that failed before scanning any block is not a valid
    // continuation point.
    // -----------------------------------------------------------------

    public function test_a_dataset_that_failed_before_scanning_is_not_used_as_a_continuation_point(): void
    {
        Bus::fake();
        NetworkStartPoint::create([
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'initial_start_block' => 16_000_000,
        ]);
        $this->fakeCollector(latestBlock: null, expectLatestBlockCall: false);

        $this->createDataset([
            'status' => Dataset::STATUS_FAILED,
            'started_at' => now()->subHour(),
            'current_block' => null,
            'blocks_scanned' => 0,
        ]);

        $draft = $this->createDraft(['start_mode' => Dataset::START_MODE_CONTINUE]);

        $this->post(route('collect.start', $draft));

        // Falls back to initial_start_block since the failed dataset above
        // does not qualify.
        $this->assertSame(16_000_000, $draft->fresh()->resolved_start_block);
    }

    // -----------------------------------------------------------------
    // 9. A dataset on a different network never influences resolution.
    // -----------------------------------------------------------------

    public function test_a_dataset_from_another_network_does_not_affect_continuation(): void
    {
        Bus::fake();
        $this->fakeCollector(latestBlock: null, expectLatestBlockCall: false);

        NetworkStartPoint::create(['network' => Dataset::NETWORK_ETHEREUM_MAINNET, 'initial_start_block' => 12_000_000]);

        $this->createDataset([
            'network' => 'some-other-network',
            'status' => Dataset::STATUS_COMPLETED,
            'started_at' => now()->subHour(),
            'current_block' => 99_000_000,
            'blocks_scanned' => 1000,
        ]);

        $draft = $this->createDraft(['start_mode' => Dataset::START_MODE_CONTINUE]);

        $this->post(route('collect.start', $draft));

        $this->assertSame(12_000_000, $draft->fresh()->resolved_start_block);
    }

    // -----------------------------------------------------------------
    // 10. state is never shared between datasets — each has its own
    // resolved_start_block, independently computed.
    // -----------------------------------------------------------------

    public function test_resolved_start_block_does_not_leak_between_datasets(): void
    {
        Bus::fake();
        $this->fakeCollector(latestBlock: 5_000_000);

        $first = $this->createDraft([
            'start_mode' => Dataset::START_MODE_CUSTOM,
            'requested_start_block' => 1_000_000,
        ]);
        $second = $this->createDraft([
            'start_mode' => Dataset::START_MODE_CUSTOM,
            'requested_start_block' => 2_000_000,
        ]);

        $this->post(route('collect.start', $first));
        // $first is now "queued", not restartable — start the second
        // independently once it is the only active-eligible draft. Cancel
        // the first so the "one active run" guard does not block the
        // second start in this test.
        $first->fresh()->update(['status' => Dataset::STATUS_CANCELLED]);

        $this->post(route('collect.start', $second));

        $this->assertSame(1_000_000, $first->fresh()->resolved_start_block);
        $this->assertSame(2_000_000, $second->fresh()->resolved_start_block);
    }

    // -----------------------------------------------------------------
    // 11. Retrying the same dataset resumes from its own state.json
    // instead of re-applying continue/restart/custom.
    // -----------------------------------------------------------------

    public function test_retrying_the_same_dataset_resumes_from_its_own_state_file(): void
    {
        $this->fakeCollectorAsConfigured();

        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_FAILED,
            'start_mode' => Dataset::START_MODE_CUSTOM,
            'requested_start_block' => 9_000_000,
            'resolved_start_block' => 9_000_000,
        ]);

        $folder = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        @mkdir($folder, 0755, true);
        file_put_contents($folder.'/state.json', json_encode(['next_block' => 8_999_500, 'records' => []]));

        $result = \Mockery::mock(\Illuminate\Contracts\Process\ProcessResult::class);
        $result->shouldReceive('successful')->andReturn(false);
        $result->shouldReceive('exitCode')->andReturn(1);
        $result->shouldReceive('errorOutput')->andReturn('');
        $result->shouldReceive('output')->andReturn('');

        $invoked = \Mockery::mock(InvokedProcess::class);
        $invoked->shouldReceive('running')->andReturn(false);
        $invoked->shouldReceive('wait')->andReturn($result);

        $this->mock(CollectorService::class, function ($mock) use ($invoked) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('apiKey')->andReturn(null);
            $mock->shouldReceive('start')
                ->once()
                ->withArgs(function ($targetCount, $outputPath, $resume, $timeout, $startBlock) {
                    return $resume === true && $startBlock === null;
                })
                ->andReturn($invoked);
        });

        $dataset->update(['status' => Dataset::STATUS_QUEUED]);
        $job = new RunCollectorJob($dataset->id);
        $job->handle(app(CollectorService::class), app(ContractImportService::class), app(VerificationReportService::class));

        @unlink($folder.'/state.json');
        @rmdir($folder);

        $this->assertTrue(true); // The mock's withArgs() expectation above is the real assertion.
    }

    // -----------------------------------------------------------------
    // 12-13. target_count still respects the config-driven max (B0)
    // -----------------------------------------------------------------

    public function test_target_count_above_five_works_up_to_the_configured_max(): void
    {
        Bus::fake();
        $max = (int) config('collector.max_target_count');

        $response = $this->post(route('collect.store'), ['name' => 'Big', 'target_count' => $max]);

        $response->assertSessionDoesntHaveErrors('target_count');
        $this->assertDatabaseHas('datasets', ['name' => 'Big', 'target_count' => $max]);
    }

    public function test_target_count_above_the_max_is_rejected(): void
    {
        Bus::fake();
        $max = (int) config('collector.max_target_count');

        $response = $this->post(route('collect.store'), ['name' => 'TooBig', 'target_count' => $max + 1]);

        $response->assertSessionHasErrors('target_count');
        $this->assertDatabaseMissing('datasets', ['name' => 'TooBig']);
    }

    // -----------------------------------------------------------------
    // 14. No real dataset is ever touched
    // -----------------------------------------------------------------

    public function test_this_suite_never_references_the_real_dataset_seven(): void
    {
        $this->assertDatabaseCount('datasets', 0);

        $dataset = $this->createDataset();

        $this->assertNotSame(7, $dataset->id);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        return Dataset::create(array_merge([
            'name' => 'Start Point Test '.uniqid(),
            'status' => Dataset::STATUS_DRAFT,
            'target_count' => 5,
        ], $attributes));
    }

    private function createDraft(array $attributes = []): Dataset
    {
        return $this->createDataset(array_merge(['status' => Dataset::STATUS_DRAFT], $attributes));
    }

    /**
     * Mocks CollectorService so no test in this file ever makes a real
     * Etherscan HTTP call. isConfigured() always reports true (so start()
     * gets past its configuration guard); latestBlockNumber() either
     * returns the given value once, or — when $expectLatestBlockCall is
     * false — is asserted to never be called at all (used to prove
     * "restart never fetches a fresh latest block" once one is already on
     * record).
     */
    private function fakeCollector(?int $latestBlock, bool $expectLatestBlockCall = true): void
    {
        $this->mock(CollectorService::class, function ($mock) use ($latestBlock, $expectLatestBlockCall) {
            $mock->shouldReceive('isConfigured')->andReturn(true);

            $expectation = $mock->shouldReceive('latestBlockNumber');

            if ($expectLatestBlockCall) {
                $expectation->andReturn($latestBlock);
            } else {
                $expectation->never();
            }
        });
    }

    private function fakeCollectorAsConfigured(): void
    {
        $this->mock(CollectorService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
        });
    }
}
