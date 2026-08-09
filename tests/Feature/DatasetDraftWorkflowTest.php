<?php

namespace Tests\Feature;

use App\Jobs\RunCollectorJob;
use App\Models\Dataset;
use App\Models\NetworkStartPoint;
use App\Services\CollectorService;
use App\Services\ContractImportService;
use App\Services\VerificationReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class DatasetDraftWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_creates_a_draft_and_does_not_dispatch_a_job(): void
    {
        Bus::fake();

        $response = $this->post(route('collect.store'), [
            'name' => 'Dataset-2026-001',
            'target_count' => 5,
        ]);

        $dataset = Dataset::query()->firstOrFail();

        $this->assertSame(Dataset::STATUS_DRAFT, $dataset->status);
        $response->assertRedirect(route('collect.show', $dataset));

        Bus::assertNotDispatched(RunCollectorJob::class);
    }

    // -----------------------------------------------------------------
    // B0 — target_count limit is config-driven (config('collector.
    // max_target_count'), default 1000 via COLLECTOR_MAX_TARGET_COUNT),
    // not a hardcoded "5" anywhere in validation or the HTML max
    // attribute. See app/Http/Controllers/CollectorController.php and
    // resources/views/collect/create.blade.php / edit.blade.php.
    // -----------------------------------------------------------------

    public function test_target_count_of_one_is_accepted(): void
    {
        Bus::fake();

        $response = $this->post(route('collect.store'), ['name' => 'One', 'target_count' => 1]);

        $response->assertSessionDoesntHaveErrors('target_count');
        $this->assertDatabaseHas('datasets', ['name' => 'One', 'target_count' => 1]);
    }

    public function test_target_count_of_five_is_accepted(): void
    {
        Bus::fake();

        $response = $this->post(route('collect.store'), ['name' => 'Five', 'target_count' => 5]);

        $response->assertSessionDoesntHaveErrors('target_count');
        $this->assertDatabaseHas('datasets', ['name' => 'Five', 'target_count' => 5]);
    }

    public function test_target_count_above_five_up_to_the_configured_max_is_accepted(): void
    {
        Bus::fake();
        $max = (int) config('collector.max_target_count');

        $response = $this->post(route('collect.store'), ['name' => 'AtMax', 'target_count' => $max]);

        $response->assertSessionDoesntHaveErrors('target_count');
        $this->assertDatabaseHas('datasets', ['name' => 'AtMax', 'target_count' => $max]);
    }

    public function test_target_count_above_the_configured_max_is_rejected(): void
    {
        Bus::fake();
        $max = (int) config('collector.max_target_count');

        $response = $this->post(route('collect.store'), ['name' => 'OverMax', 'target_count' => $max + 1]);

        $response->assertSessionHasErrors('target_count');
        $this->assertDatabaseMissing('datasets', ['name' => 'OverMax']);
    }

    public function test_target_count_of_zero_negative_or_non_numeric_is_rejected(): void
    {
        Bus::fake();

        foreach ([0, -1, 'abc'] as $invalid) {
            $response = $this->post(route('collect.store'), ['name' => 'Invalid', 'target_count' => $invalid]);
            $response->assertSessionHasErrors('target_count');
        }

        $this->assertDatabaseMissing('datasets', ['name' => 'Invalid']);
    }

    public function test_the_create_form_html_max_attribute_matches_config(): void
    {
        $max = (int) config('collector.max_target_count');

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('max="'.$max.'"', false);
        $response->assertDontSee('max="5"', false);
    }

    public function test_the_edit_form_html_max_attribute_matches_config(): void
    {
        $max = (int) config('collector.max_target_count');
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $response = $this->get(route('collect.edit', $dataset));

        $response->assertOk();
        $response->assertSee('max="'.$max.'"', false);
        $response->assertDontSee('max="5"', false);
    }

    // -----------------------------------------------------------------
    // Create-page UI polish: the count field's max is shown next to its
    // label instead of a separate line, and the starting-point section
    // gets a small read-only summary (see resources/views/collect/
    // create.blade.php and App\Services\CollectorStartPointService).
    // -----------------------------------------------------------------

    public function test_the_count_max_note_shows_the_configured_value(): void
    {
        config(['collector.max_target_count' => 777]);

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('(الحد الأقصى: 777)');
        $response->assertDontSee('(الحد الأقصى: 1000)');
    }

    public function test_the_old_full_helper_text_no_longer_appears_below_the_field(): void
    {
        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('الحد الأقصى المسموح');
    }

    public function test_no_hardcoded_max_target_count_literal_in_the_create_view_source(): void
    {
        // Checks the raw .blade.php source, not the rendered response — the
        // rendered page legitimately shows "1000" (today's actual config
        // default); what must never appear is a literal number baked into
        // the template markup itself instead of the $maxTargetCount
        // variable.
        $source = file_get_contents(resource_path('views/collect/create.blade.php'));

        $this->assertStringNotContainsString('1000', $source);
        $this->assertStringNotContainsString('max="5"', $source);
    }

    public function test_the_create_page_has_no_inline_styles_when_there_is_no_active_run(): void
    {
        $response = $this->get(route('collect.index'));

        $response->assertOk();
        // No active dataset exists in this test, so the one pre-existing
        // inline style on this page (the active-run progress bar width)
        // does not render at all — the rest of the page, including the new
        // count-label note and start-point summary, must have none.
        $this->assertStringNotContainsString('style="', $response->getContent());
    }

    public function test_start_point_summary_shows_the_saved_initial_start_block_when_available(): void
    {
        NetworkStartPoint::create([
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'initial_start_block' => 12_345_678,
        ]);

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('12345678');
    }

    public function test_start_point_summary_shows_not_available_for_unknown_values(): void
    {
        // No NetworkStartPoint row exists yet, and the latest-block row is
        // never fetched on this page at all — both must show the same
        // "not available" label.
        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertSeeInOrder([
            __('app.collect_summary_latest_block'),
            __('app.collect_value_not_available'),
        ]);
        $this->assertGreaterThanOrEqual(
            2,
            substr_count($response->getContent(), __('app.collect_value_not_available'))
        );
    }

    public function test_the_start_point_summary_never_triggers_a_network_call_on_page_load(): void
    {
        $this->mock(CollectorService::class, function ($mock) {
            $mock->shouldReceive('latestBlockNumber')->never();
            $mock->shouldReceive('isConfigured')->never();
        });

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        // The "will start from" value is switched client-side (see the
        // inline <script> in create.blade.php) between these two
        // already-rendered data attributes — never via a new request.
        $response->assertSee('id="startSummaryWillStartFrom"', false);
        $response->assertSee('data-continue=', false);
        $response->assertSee('data-restart=', false);
    }

    public function test_a_draft_can_be_edited(): void
    {
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_DRAFT,
            'name' => 'Old Name',
            'target_count' => 3,
        ]);

        $response = $this->put(route('collect.update', $dataset), [
            'name' => 'New Name',
            'target_count' => 4,
        ]);

        $response->assertRedirect(route('collect.show', $dataset));
        $dataset->refresh();

        $this->assertSame('New Name', $dataset->name);
        $this->assertSame(4, $dataset->target_count);
    }

    public function test_a_draft_can_be_deleted(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $response = $this->delete(route('collect.destroy', $dataset));

        $response->assertRedirect(route('collect.index'));
        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
    }

    public function test_a_collecting_dataset_cannot_be_edited(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COLLECTING]);

        $response = $this->put(route('collect.update', $dataset), [
            'name' => 'Should Not Apply',
            'target_count' => 5,
        ]);

        $response->assertStatus(403);
        $this->assertNotSame('Should Not Apply', $dataset->fresh()->name);
    }

    public function test_a_completed_dataset_cannot_be_deleted(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $response = $this->delete(route('collect.destroy', $dataset));

        $response->assertStatus(403);
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    public function test_start_moves_a_draft_to_queued_and_dispatches_the_job(): void
    {
        Bus::fake();
        $this->fakeCollectorAsConfigured();

        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $response = $this->post(route('collect.start', $dataset));

        $dataset->refresh();

        $response->assertRedirect(route('collect.show', $dataset));
        $this->assertSame(Dataset::STATUS_QUEUED, $dataset->status);

        Bus::assertDispatched(RunCollectorJob::class, function (RunCollectorJob $job) use ($dataset) {
            return $job->datasetId === $dataset->id;
        });
    }

    public function test_a_dataset_cannot_be_started_while_another_is_active(): void
    {
        Bus::fake();
        $this->fakeCollectorAsConfigured();

        $this->createDataset(['status' => Dataset::STATUS_QUEUED]);
        $draft = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $response = $this->post(route('collect.start', $draft));

        // Asserted against the specific message (not just "any 'start'
        // error") so this test actually proves the concurrency guard fired
        // — not some unrelated precondition failing first.
        $response->assertSessionHasErrors(['start' => __('app.collect_active_exists_error')]);
        $this->assertSame(Dataset::STATUS_DRAFT, $draft->fresh()->status);

        Bus::assertNotDispatched(RunCollectorJob::class);
    }

    /**
     * A dataset left at status=collecting with started_at=null is an
     * orphaned/leftover row (RunCollectorJob always sets both together —
     * see Dataset::scopeGenuinelyActive()) and must not block new starts.
     */
    public function test_start_succeeds_when_another_dataset_is_orphaned_collecting_without_started_at(): void
    {
        Bus::fake();
        $this->fakeCollectorAsConfigured();

        $this->createDataset([
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => null,
        ]);
        $draft = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $response = $this->post(route('collect.start', $draft));

        $draft->refresh();

        $response->assertRedirect(route('collect.show', $draft));
        $this->assertSame(Dataset::STATUS_QUEUED, $draft->status);

        Bus::assertDispatched(RunCollectorJob::class, function (RunCollectorJob $job) use ($draft) {
            return $job->datasetId === $draft->id;
        });
    }

    /**
     * A dataset that is genuinely collecting (started_at set) must still
     * block new starts exactly as before — the fix must not weaken this.
     */
    public function test_start_is_blocked_when_another_dataset_is_genuinely_collecting(): void
    {
        Bus::fake();
        $this->fakeCollectorAsConfigured();

        $this->createDataset([
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => now(),
        ]);
        $draft = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $response = $this->post(route('collect.start', $draft));

        $response->assertSessionHasErrors(['start' => __('app.collect_active_exists_error')]);
        $this->assertSame(Dataset::STATUS_DRAFT, $draft->fresh()->status);

        Bus::assertNotDispatched(RunCollectorJob::class);
    }

    /**
     * The /collect page's "active collection" banner must not present an
     * orphaned collecting row as if it were a real, currently running
     * collection — but must still show a genuinely active one.
     */
    public function test_create_page_does_not_present_orphaned_collection_as_active(): void
    {
        $orphan = $this->createDataset([
            'name' => 'Orphaned Collection',
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => null,
        ]);

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('Orphaned Collection');
    }

    /**
     * The redesigned /collect page presents drafts in a compact table
     * instead of the old row list — this proves the table still actually
     * renders each draft's name.
     */
    public function test_create_page_lists_existing_drafts(): void
    {
        $this->createDataset([
            'name' => 'Draft Awaiting Start',
            'status' => Dataset::STATUS_DRAFT,
        ]);

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('Draft Awaiting Start');
    }

    public function test_create_page_presents_a_genuinely_active_collection(): void
    {
        $active = $this->createDataset([
            'name' => 'Real Collection',
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => now(),
        ]);

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('Real Collection');
    }

    public function test_run_collector_job_does_not_run_when_dataset_is_cancelled(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_CANCELLED]);

        $job = new RunCollectorJob($dataset->id);
        $job->handle(app(CollectorService::class), app(ContractImportService::class), app(VerificationReportService::class));

        $dataset->refresh();

        // Status must be left exactly as it was — the job must not have
        // touched it, let alone attempted to run Python.
        $this->assertSame(Dataset::STATUS_CANCELLED, $dataset->status);
    }

    public function test_logs_page_renders_datasets(): void
    {
        $this->createDataset(['name' => 'Visible In Logs']);

        $response = $this->get(route('logs.index'));

        $response->assertOk();
        $response->assertSee('Visible In Logs');
    }

    public function test_new_draft_form_includes_csrf_token(): void
    {
        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('_token', false);
    }

    public function test_edit_draft_form_includes_csrf_token(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $response = $this->get(route('collect.edit', $dataset));

        $response->assertOk();
        $response->assertSee('_token', false);
    }

    /**
     * The Dataset model has no factory (none was needed before this
     * phase), so tests create rows directly with sensible defaults plus
     * whatever overrides each test needs.
     */
    private function createDataset(array $attributes = []): Dataset
    {
        return Dataset::create(array_merge([
            'name' => 'Test Dataset '.uniqid(),
            'status' => Dataset::STATUS_DRAFT,
            'target_count' => 5,
        ], $attributes));
    }

    /**
     * CollectorController::start() correctly refuses to move a dataset to
     * "queued" while Collector is not configured (no Python path, no
     * script path, no Etherscan API key) — see
     * CollectorService::isConfigured(). The test environment has none of
     * those (no system_settings rows, no COLLECTOR_PYTHON/COLLECTOR_PATH/
     * ETHERSCAN_API_KEY), so start() would otherwise always bail out at
     * that check before ever reaching the transaction being tested here.
     *
     * This swaps CollectorService for a mock that reports "configured"
     * without touching the filesystem or Process — it does NOT run Python,
     * does NOT read/write real settings, and RunCollectorJob itself is
     * never actually executed in these tests (Bus::fake() intercepts the
     * dispatch), so this has no effect beyond the isConfigured() check.
     */
    private function fakeCollectorAsConfigured(): void
    {
        $this->mock(CollectorService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            // A draft's default start_mode is "continue", which — with no
            // prior dataset to continue from — falls back to establishing
            // initial_start_block from the real chain tip (see
            // CollectorStartPointService). These tests are not about the
            // starting-point feature itself (see CollectorStartPointTest),
            // so a fixed value keeps them independent of any real network
            // call.
            $mock->shouldReceive('latestBlockNumber')->andReturn(21_000_000);
        });
    }
}
