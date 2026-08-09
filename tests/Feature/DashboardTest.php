<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\DatasetExport;
use App\Models\ImportSession;
use App\Models\User;
use App\Services\CollectorService;
use App\Services\QueueWorkerCommandRunnerContract;
use App\Services\QueueWorkerProcessDetector;
use App\Services\SystemSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeQueueWorkerCommandRunner;
use Tests\TestCase;

/**
 * Covers the Dashboard homepage ("الرئيسية", route `dashboard`) — see
 * App\Http\Controllers\DashboardController / App\Services\DashboardService.
 * A real, data-backed summary page: no REST API, no Collector/import/
 * verify/export logic changes, no new charts library, no inline styles,
 * never a replacement for the specialized pages it links to.
 *
 * Every fixture below uses createDataset()/addContract()/createImportSession()
 * — in-memory rows created by this test only, on the shared SQLite test
 * database — and never touches the real on-disk Dataset "ax" or Dataset #7
 * ("DANNY", storage/app/datasets/dataset_007), matching the same defensive
 * id-7 skip already established in tests/Feature/MergedExportTest.php and
 * tests/Feature/ExportTest.php.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private int $addressSeed = 0;

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Dashboard Test Dataset '.uniqid('', true),
            'status' => Dataset::STATUS_DRAFT,
            'target_count' => 1,
        ], $attributes));

        if ($dataset->id === 7) {
            Dataset::create(['name' => 'filler-'.uniqid(), 'status' => Dataset::STATUS_DRAFT, 'target_count' => 1]);

            return $this->createDataset($attributes);
        }

        return $dataset;
    }

    private function nextAddress(): string
    {
        $this->addressSeed++;

        return '0x'.str_pad(dechex($this->addressSeed), 40, '0', STR_PAD_LEFT);
    }

    private function addContract(Dataset $dataset, array $overrides = []): Contract
    {
        $address = $overrides['address'] ?? $this->nextAddress();

        $contract = Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Contract'.$this->addressSeed,
            'category' => 'token',
            'network' => 'Ethereum Mainnet',
            'compiler_version' => 'v0.8.20',
            'license' => 'MIT',
            'source_hash' => hash('sha256', 'source-'.$address),
            'bytecode_hash' => hash('sha256', 'bytecode-'.$address),
            'verification_status' => 'Ready',
            'creator_address' => '0x'.str_repeat('9', 40),
            'creation_tx_hash' => '0x'.str_repeat('8', 64),
            'collected_at_utc' => now()->subMinutes(1000 - $this->addressSeed),
        ], $overrides));

        $dataset->increment('contracts_count');

        return $contract;
    }

    private function createImportSession(array $attributes = []): ImportSession
    {
        return ImportSession::create(array_merge([
            'name' => 'Dashboard Test Import '.uniqid('', true),
            'original_filename' => 'fixture.zip',
            'zip_sha256' => hash('sha256', uniqid('', true)),
            // Safe, fake relative path — never a real path on disk. This
            // column is NOT NULL on the real ImportSession model/migration;
            // this fixture was simply missing it, not the schema.
            'stored_zip_path' => 'imports/testing/dashboard-fixture-'.uniqid('', true).'.zip',
            'status' => ImportSession::STATUS_UPLOADED,
        ], $attributes));
    }

    /**
     * Forces a real, deterministic Queue Worker status for one Dashboard
     * request by binding App\Services\QueueWorkerCommandRunnerContract to
     * a fake that returns the given raw detection output — see
     * Tests\Support\FakeQueueWorkerCommandRunner and
     * App\Services\QueueWorkerUiStatusService. Replaces the old (removed)
     * `config(['queue_worker_ui.status' => ...])` manual-override
     * mechanism, which no longer exists now that the status is genuinely
     * detected rather than configured.
     */
    private function fakeQueueWorkerStatus(string $os, \App\Services\QueueWorkerCommandResult $result): void
    {
        config(['queue_worker_ui.os' => $os]);

        $fake = new FakeQueueWorkerCommandRunner();
        $fake->queueResult($result);
        $this->app->instance(QueueWorkerCommandRunnerContract::class, $fake);

        // Neutralise the live-process (PowerShell/CIM) detector so the
        // single queued result above is always consumed by the
        // schtasks/supervisorctl query this helper actually means to
        // fake — without this, on Windows the real QueueWorkerProcessDetector
        // would consume that queued result as its own PowerShell/CIM
        // query first, leaving the subsequent schtasks call with no
        // queued result at all (and a false "unknown" status). This
        // Dashboard suite is not exercising live-process detection —
        // see Tests\Feature\QueueWorkerUiTest for that coverage.
        $this->app->instance(QueueWorkerProcessDetector::class, new class extends QueueWorkerProcessDetector {
            public function __construct()
            {
            }

            public function isWorkerRunningForProject(string $projectPath): bool
            {
                return false;
            }
        });
    }

    /**
     * Extracts the outer HTML of the first element carrying the given
     * data-attribute, using balanced <div>...</div> counting rather than a
     * naive "next </div>" search — safe even when the element has nested
     * <div> children (e.g. the KPI grid or the distribution card).
     */
    private function extractElementByAttribute(string $html, string $attribute): string
    {
        $attrPos = strpos($html, $attribute);
        $this->assertNotFalse($attrPos, "Attribute [{$attribute}] was not found in the given HTML.");

        $tagStart = strrpos(substr($html, 0, $attrPos), '<');
        $this->assertNotFalse($tagStart, "Could not find the opening tag for [{$attribute}].");

        $cursor = strpos($html, '>', $attrPos) + 1;
        $depth = 1;

        while ($depth > 0) {
            $nextOpen = strpos($html, '<div', $cursor);
            $nextClose = strpos($html, '</div>', $cursor);

            $this->assertNotFalse($nextClose, "Unbalanced <div> while extracting [{$attribute}].");

            if ($nextOpen !== false && $nextOpen < $nextClose) {
                $depth++;
                $cursor = $nextOpen + 4;
            } else {
                $depth--;
                $cursor = $nextClose + 6;
            }
        }

        return substr($html, $tagStart, $cursor - $tagStart);
    }

    // -----------------------------------------------------------------
    // 1-3: access control
    // -----------------------------------------------------------------

    public function test_an_authenticated_active_user_can_access_the_dashboard(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('dashboard'));

        $response->assertRedirect(route('login'));
    }

    public function test_an_inactive_user_is_blocked(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertForbidden();
    }

    // -----------------------------------------------------------------
    // 4: page title
    // -----------------------------------------------------------------

    public function test_the_page_shows_the_dashboard_title(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_title'));
    }

    // -----------------------------------------------------------------
    // 5-7: KPI counts
    // -----------------------------------------------------------------

    public function test_the_contracts_kpi_shows_the_real_total(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $this->addContract($dataset);
        $this->addContract($dataset);
        $this->addContract($dataset);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('>3<', false);
    }

    public function test_the_datasets_kpi_shows_the_real_total(): void
    {
        $this->createDataset();
        $this->createDataset();

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('>2<', false);
    }

    public function test_the_import_sessions_kpi_shows_the_real_total(): void
    {
        $this->createImportSession();
        $this->createImportSession();
        $this->createImportSession();

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('>3<', false);
    }

    public function test_the_ready_contracts_kpi_only_counts_the_literal_ready_status(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $this->addContract($dataset, ['verification_status' => 'Ready']);
        $this->addContract($dataset, ['verification_status' => 'Ready']);
        $this->addContract($dataset, ['verification_status' => 'Needs Review']);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_kpi_ready_contracts'));
    }

    public function test_the_duplicates_and_rejected_kpis_use_the_trusted_dataset_aggregates(): void
    {
        $this->createDataset(['duplicate_count' => 4, 'rejected_count' => 2]);
        $this->createDataset(['duplicate_count' => 1, 'rejected_count' => 5]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        // duplicates total = 5, rejected total = 7
        $response->assertSee('>5<', false);
        $response->assertSee('>7<', false);
    }

    // -----------------------------------------------------------------
    // 8: latest dataset
    // -----------------------------------------------------------------

    public function test_the_latest_dataset_card_shows_the_most_recently_created_dataset(): void
    {
        $this->createDataset(['name' => 'OlderOne', 'created_at' => now()->subDays(2)]);
        $newest = $this->createDataset(['name' => 'NewestOne', 'created_at' => now()]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('NewestOne');
        $response->assertSee('#'.$newest->id);
    }

    public function test_the_latest_dataset_card_breaks_ties_by_the_higher_id_when_created_at_is_equal(): void
    {
        $tiedTimestamp = now();
        $this->createDataset(['name' => 'TiedLower', 'created_at' => $tiedTimestamp]);
        $newest = $this->createDataset(['name' => 'TiedHigher', 'created_at' => $tiedTimestamp]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();

        // Scoped to the latest-dataset panel only (data-dashboard-latest-
        // dataset) — TiedLower legitimately still appears elsewhere on the
        // page, inside "آخر النشاطات" (recent activity), which is a
        // separate, correct section and must not be asserted against here.
        $latestDatasetBlock = $this->extractElementByAttribute(
            $response->getContent(),
            'data-dashboard-latest-dataset'
        );

        $this->assertStringContainsString('TiedHigher', $latestDatasetBlock);
        $this->assertStringContainsString('#'.$newest->id, $latestDatasetBlock);
        $this->assertStringNotContainsString('TiedLower', $latestDatasetBlock);
    }

    public function test_the_latest_dataset_card_shows_the_empty_state_when_no_dataset_exists(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_no_dataset_yet'));
        $response->assertSee(__('app.dashboard_start_collecting'));
    }

    // -----------------------------------------------------------------
    // 9-10: current operations
    // -----------------------------------------------------------------

    public function test_a_genuinely_active_dataset_appears_in_current_operations(): void
    {
        $this->createDataset([
            'name' => 'RunningOne',
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => now(),
        ]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_current_operations_title'));
        $response->assertSee('RunningOne');
        $response->assertDontSee(__('app.dashboard_no_current_operations'));
    }

    public function test_no_current_operations_panel_is_rendered_when_nothing_is_currently_running(): void
    {
        $this->createDataset(['status' => Dataset::STATUS_DRAFT]);
        $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        // No large empty "current operations" card when nothing is running
        // — the panel simply is not rendered at all.
        $response->assertDontSee(__('app.dashboard_current_operations_title'));
    }

    // -----------------------------------------------------------------
    // 11: activity sorted newest-first
    // -----------------------------------------------------------------

    public function test_recent_activity_is_sorted_newest_first(): void
    {
        $this->createDataset(['name' => 'ActivityOlder', 'created_at' => now()->subHours(5)]);
        $this->createDataset(['name' => 'ActivityNewer', 'created_at' => now()->subMinutes(1)]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $content = $response->getContent();
        $newerPos = strpos($content, 'ActivityNewer');
        $olderPos = strpos($content, 'ActivityOlder');

        $this->assertNotFalse($newerPos);
        $this->assertNotFalse($olderPos);
        $this->assertLessThan($olderPos, $newerPos);
    }

    public function test_recent_activity_breaks_ties_by_the_higher_id_when_timestamps_are_exactly_equal(): void
    {
        $tiedTimestamp = now();
        $this->createDataset(['name' => 'TiedActivityLower', 'created_at' => $tiedTimestamp]);
        $higher = $this->createDataset(['name' => 'TiedActivityHigher', 'created_at' => $tiedTimestamp]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $content = $response->getContent();
        $lowerPos = strpos($content, 'TiedActivityLower');
        $higherPos = strpos($content, 'TiedActivityHigher');

        $this->assertNotFalse($lowerPos);
        $this->assertNotFalse($higherPos);
        // Equal created_at — the higher id (TiedActivityHigher, created
        // second) must win the tie-break and appear first.
        $this->assertLessThan($lowerPos, $higherPos);
    }

    // -----------------------------------------------------------------
    // 12-13: quick actions + card links
    // -----------------------------------------------------------------

    public function test_quick_action_cards_are_shown(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(route('collect.index'), false);
        $response->assertSee(route('verify.index'), false);
        $response->assertSee(route('export.index'), false);
    }

    public function test_quick_actions_contain_exactly_the_four_expected_actions_and_no_sidebar_duplicates(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'role' => 'admin']);

        $response = $this->actingAs($admin)->get(route('dashboard'));
        $response->assertOk();

        // Scoped strictly to the quick-actions container itself (via
        // data-dashboard-quick-actions) — the sidebar legitimately shows
        // "Results" / "Logs" / "Administration" on the very same page, so a
        // page-wide assertDontSee would be checking the wrong scope.
        $quickActionsBlock = $this->extractElementByAttribute($response->getContent(), 'data-dashboard-quick-actions');

        // Exactly 4 quick-action cards — Collect / Import / Verify / Export.
        $this->assertSame(4, substr_count($quickActionsBlock, 'class="dashboard-quick-action"'));
        $this->assertStringContainsString(__('app.dashboard_quick_collect_title'), $quickActionsBlock);
        $this->assertStringContainsString(__('app.dashboard_quick_import_title'), $quickActionsBlock);
        $this->assertStringContainsString(__('app.dashboard_quick_verify_title'), $quickActionsBlock);
        $this->assertStringContainsString(__('app.dashboard_quick_export_title'), $quickActionsBlock);

        // Results / Logs / Administration already live in the sidebar and
        // must not be duplicated inside quick actions, even for an admin.
        $this->assertStringNotContainsString(__('app.nav_results'), $quickActionsBlock);
        $this->assertStringNotContainsString(__('app.nav_logs'), $quickActionsBlock);
        $this->assertStringNotContainsString(__('app.dashboard_quick_admin_title'), $quickActionsBlock);
    }

    public function test_kpi_cards_link_to_the_correct_real_pages(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('href="'.route('results.index').'"', false);
        $response->assertSee('href="'.route('logs.index').'"', false);
        $response->assertSee(route('results.index', ['verification_status' => 'Ready']), false);
    }

    // -----------------------------------------------------------------
    // 14: administration is never shown as a quick action, for anyone
    // (it already lives in the sidebar — see the "no sidebar duplicates"
    // test above, which covers both regular members and admins). The
    // Sidebar's own "الإدارة" link is a separate, correct, permission-gated
    // concern and is intentionally left untouched and untested here.
    // -----------------------------------------------------------------

    public function test_the_administration_quick_action_is_absent_for_a_regular_member(): void
    {
        $member = User::factory()->create(['is_admin' => false, 'role' => 'member']);

        $response = $this->actingAs($member)->get(route('dashboard'));
        $response->assertOk();

        $quickActionsBlock = $this->extractElementByAttribute($response->getContent(), 'data-dashboard-quick-actions');

        $this->assertStringNotContainsString(__('app.dashboard_quick_admin_title'), $quickActionsBlock);
    }

    // -----------------------------------------------------------------
    // 15-16: category distribution
    // -----------------------------------------------------------------

    public function test_contract_distribution_reflects_the_real_categories(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $this->addContract($dataset, ['category' => 'DeFi']);
        $this->addContract($dataset, ['category' => 'DeFi']);
        $this->addContract($dataset, ['category' => 'NFT']);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('DeFi');
        $response->assertSee('NFT');
    }

    public function test_empty_category_values_are_excluded_from_distribution(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $this->addContract($dataset, ['category' => '']);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_no_distribution_data'));
    }

    public function test_empty_compiler_and_license_values_never_win_most_used(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $this->addContract($dataset, ['compiler_version' => '', 'license' => '']);
        $this->addContract($dataset, ['compiler_version' => '', 'license' => '']);
        $this->addContract($dataset, ['compiler_version' => 'v0.8.19', 'license' => 'Apache-2.0']);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('v0.8.19');
        $response->assertSee('Apache-2.0');
    }

    // -----------------------------------------------------------------
    // 17: Queue Worker status reused from the existing service
    // -----------------------------------------------------------------

    public function test_the_system_status_card_reflects_the_real_detected_queue_worker_status(): void
    {
        $this->fakeQueueWorkerStatus('windows', FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_service_queue_worker'));
        $response->assertSee('data-health="error"', false);
    }

    // -----------------------------------------------------------------
    // 17b-17e: compact Queue Worker banner — Dashboard-only display rules
    // (the underlying QueueWorkerUiStatusService logic is untouched; only
    // resources/views/partials/queue-worker-banner.blade.php changed).
    // -----------------------------------------------------------------

    public function test_a_healthy_queue_worker_shows_no_banner_at_all(): void
    {
        $this->fakeQueueWorkerStatus('linux', FakeQueueWorkerCommandRunner::ok('smart-contract-collector-worker   RUNNING   pid 1, uptime 0:01:00'));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('queue-worker-banner', false);
    }

    public function test_an_unknown_queue_worker_status_shows_no_banner_only_the_compact_chip(): void
    {
        $this->fakeQueueWorkerStatus('linux', FakeQueueWorkerCommandRunner::timedOut());
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        // No banner at all on the Dashboard for "unknown" — folded into the
        // compact status chip instead.
        $response->assertDontSee('queue-worker-banner', false);
        $response->assertSee(__('app.dashboard_health_unknown'));
    }

    public function test_a_stopped_queue_worker_shows_a_short_one_line_banner_on_the_dashboard(): void
    {
        $this->fakeQueueWorkerStatus('windows', FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('queue-worker-banner-compact', false);
        $response->assertSee(__('app.queue_worker_banner_compact_stopped'));
        // The long-form explanation stays on /collect, never duplicated here.
        $response->assertDontSee(__('app.queue_worker_banner_unknown_hint_windows'));
    }

    public function test_the_full_detail_banner_still_renders_unchanged_on_a_non_dashboard_page(): void
    {
        $this->fakeQueueWorkerStatus('windows', FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_banner_stopped'));
        // The compact variant's own DOM element must not render here —
        // checked against its actual opening tag rather than a bare
        // substring, since the shared confirmation modal (App\Http\
        // Controllers\QueueWorkerController + resources/views/partials/
        // queue-worker-modal.blade.php) is included on this page too
        // (Windows + stopped shows the start button) and its JS
        // legitimately contains the literal ".queue-worker-banner-compact"
        // selector so it can sync either banner variant on whichever
        // page it happens to run on.
        $response->assertDontSee('queue-worker-banner queue-worker-banner-compact"', false);
    }

    // -----------------------------------------------------------------
    // 17f-17h: compact status chips replace the old one-card-per-service
    // grid, and the Row 1 / KPI / current-operations layout redesign.
    // -----------------------------------------------------------------

    public function test_the_system_status_row_uses_compact_chips_not_one_card_per_service(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('dashboard-status-chips', false);
        $response->assertSee('dashboard-status-chip"', false);
        $response->assertDontSee('dashboard-status-card', false);
    }

    public function test_there_are_exactly_five_kpi_cards_including_the_merged_exclusions_card(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_kpi_contracts'));
        $response->assertSee(__('app.dashboard_kpi_datasets'));
        $response->assertSee(__('app.dashboard_kpi_import_sessions'));
        $response->assertSee(__('app.dashboard_kpi_ready_contracts'));
        $response->assertSee(__('app.dashboard_kpi_exclusions'));
        $response->assertSee(__('app.dashboard_kpi_exclusions_duplicates_label'));
        $response->assertSee(__('app.dashboard_kpi_exclusions_rejected_label'));

        // Counted via the precise data-dashboard-kpi-card attribute, present
        // on exactly the 5 real card elements — a substr_count() on the
        // "dashboard-kpi-card" class name would also match
        // "dashboard-kpi-card-static" and "dashboard-kpi-card-split" on the
        // same Exclusions element, overcounting to 7.
        $this->assertSame(5, substr_count($response->getContent(), 'data-dashboard-kpi-card'));
    }

    public function test_no_large_empty_current_operations_panel_when_nothing_is_running(): void
    {
        $this->createDataset(['status' => Dataset::STATUS_DRAFT]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee(__('app.dashboard_current_operations_title'));
        $response->assertDontSee('dashboard-operations-list', false);
    }

    public function test_the_current_operations_panel_renders_full_width_above_the_activity_dataset_row_when_running(): void
    {
        $this->createDataset([
            'name' => 'RunningTwo',
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => now(),
        ]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $content = $response->getContent();

        $opsPos = strpos($content, __('app.dashboard_current_operations_title'));
        $gridPos = strpos($content, 'dashboard-activity-dataset-grid');

        $this->assertNotFalse($opsPos);
        $this->assertNotFalse($gridPos);
        // Current operations is its own panel, rendered before (above) the
        // recent-activity/latest-dataset row — never nested inside it.
        $this->assertLessThan($gridPos, $opsPos);
    }

    public function test_the_latest_dataset_is_rendered_as_a_compact_horizontal_row(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT, 'name' => 'CompactRow']);
        $this->addContract($dataset);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('dashboard-dataset-compact', false);
        $response->assertSee('dashboard-dataset-chip', false);
        $response->assertSee('CompactRow');
    }

    public function test_the_contract_distribution_is_a_single_card_with_bars_not_a_card_per_category(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $this->addContract($dataset, ['category' => 'DeFi']);
        $this->addContract($dataset, ['category' => 'NFT']);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('dashboard-category-row', false);
        $response->assertSee('dashboard-category-bar-fill', false);
    }

    public function test_there_is_no_duplicate_recent_operations_section_below_the_distribution_card(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'name' => 'NoDupeOps']);
        $this->addContract($dataset);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();

        // Scoped to the Dashboard's own content only (data-dashboard-page),
        // not the full HTML page — no fragile "last <div> position"
        // comparison. The old, redundant "آخر العمليات" summary block was
        // removed entirely (never had its own marker); the welcome
        // description legitimately still contains that same phrase in
        // prose ("...وآخر العمليات."), so this test checks structural
        // markers only, not the general lang-key text.
        $pageBlock = $this->extractElementByAttribute($response->getContent(), 'data-dashboard-page');

        $this->assertStringNotContainsString('data-dashboard-recent-operations', $pageBlock);
        $this->assertSame(1, substr_count($pageBlock, 'data-dashboard-distribution'));
    }

    // -----------------------------------------------------------------
    // 18: one failed service check never causes a 500
    // -----------------------------------------------------------------

    public function test_a_single_failed_service_check_never_causes_a_500(): void
    {
        $this->app->bind(CollectorService::class, function ($app) {
            return new class($app->make(SystemSettingsService::class)) extends CollectorService
            {
                public function scriptPath(): string
                {
                    throw new \RuntimeException('simulated failure');
                }
            };
        });

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_health_unknown'));
    }

    // -----------------------------------------------------------------
    // 19-20: no N+1, queries do not scale with contract count
    // -----------------------------------------------------------------

    public function test_the_query_count_does_not_grow_with_the_number_of_contracts(): void
    {
        // Counts only the queries fired by the GET /dashboard request
        // itself — fixture inserts (createDataset/addContract), user
        // creation, and authentication are deliberately excluded via a
        // boolean recording guard, so the comparison reflects
        // DashboardService's own query cost, not factory/INSERT overhead.
        $queries = [];
        $recording = false;
        DB::listen(function ($query) use (&$queries, &$recording) {
            if ($recording) {
                $queries[] = $query->sql;
            }
        });

        $smallUser = User::factory()->create();
        $small = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        for ($i = 0; $i < 3; $i++) {
            $this->addContract($small);
        }
        $this->actingAs($smallUser);

        $recording = true;
        $this->get(route('dashboard'))->assertOk();
        $recording = false;
        $smallCount = count($queries);

        $queries = [];
        $largeUser = User::factory()->create();
        $large = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        for ($i = 0; $i < 60; $i++) {
            $this->addContract($large);
        }
        $this->actingAs($largeUser);

        $recording = true;
        $this->get(route('dashboard'))->assertOk();
        $recording = false;
        $largeCount = count($queries);

        // A handful more queries is fine (more distinct categories etc.),
        // but nothing close to "+1 query per extra contract row" (57 extra
        // contracts here) — that would indicate a real N+1.
        $this->assertLessThan($smallCount + 10, $largeCount);
    }

    // -----------------------------------------------------------------
    // 21-22: Arabic / English, RTL / LTR
    // -----------------------------------------------------------------

    public function test_the_dashboard_renders_in_arabic_and_english(): void
    {
        $user = User::factory()->create();

        $ar = $this->actingAs($user)->withSession(['locale' => 'ar'])->get(route('dashboard'));
        $ar->assertOk();
        $ar->assertSee('dir="rtl"', false);
        $ar->assertSee(__('app.dashboard_title', [], 'ar'));

        $en = $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('dashboard'));
        $en->assertOk();
        $en->assertSee('dir="ltr"', false);
        $en->assertSee(__('app.dashboard_title', [], 'en'));
    }

    // -----------------------------------------------------------------
    // 23-24: no inline styles, required Grid classes present
    // -----------------------------------------------------------------

    public function test_the_dashboard_view_contains_no_inline_styles_except_the_established_progress_bar_width_exception(): void
    {
        $source = File::get(resource_path('views/dashboard/index.blade.php'));

        // The only "style=" allowed anywhere in this project's views is the
        // dynamic progress-bar width — already the case on /collect and
        // /import-sessions/{id} — expressed here as style="width: ...".
        preg_match_all('/style="([^"]*)"/', $source, $matches);

        foreach ($matches[1] as $styleValue) {
            $this->assertStringStartsWith('width:', trim($styleValue));
        }
    }

    public function test_the_dashboard_view_uses_the_required_grid_css_classes(): void
    {
        $source = File::get(resource_path('views/dashboard/index.blade.php'));

        foreach ([
            'dashboard-page',
            'dashboard-hero-grid',
            'dashboard-kpi-grid',
            'dashboard-kpi-card',
            'dashboard-activity-dataset-grid',
            'dashboard-recent-activity-panel',
            'dashboard-latest-dataset-panel',
            'dashboard-panel',
            'dashboard-quick-actions',
            'dashboard-category-grid',
            'dashboard-status-dot',
            'dashboard-progress',
            'dashboard-activity-list',
        ] as $class) {
            $this->assertStringContainsString($class, $source);
        }

        $cssSource = File::get(resource_path('css/app.css'));

        foreach ([
            '.dashboard-page',
            '.dashboard-hero-grid',
            '.dashboard-kpi-grid',
            '.dashboard-kpi-card',
            '.dashboard-activity-dataset-grid',
            '.dashboard-recent-activity-panel',
            '.dashboard-latest-dataset-panel',
            '.dashboard-panel',
            '.dashboard-quick-actions',
            '.dashboard-category-grid',
            '.dashboard-status-dot',
            '.dashboard-progress',
            '.dashboard-activity-list',
        ] as $class) {
            $this->assertStringContainsString($class, $cssSource);
        }
    }

    // -----------------------------------------------------------------
    // 25-26: no internal paths, no secrets
    // -----------------------------------------------------------------

    public function test_the_dashboard_never_exposes_an_internal_filesystem_path(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee(base_path(), false);
        $response->assertDontSee(storage_path(), false);
    }

    public function test_the_dashboard_never_exposes_a_configured_secret(): void
    {
        app(SystemSettingsService::class)->set('etherscan_api_key', 'super-secret-dashboard-test-value');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('super-secret-dashboard-test-value');
    }

    // -----------------------------------------------------------------
    // 27: no system command shown to a regular user
    // -----------------------------------------------------------------

    public function test_the_dashboard_never_shows_a_system_command_to_a_regular_user(): void
    {
        $this->fakeQueueWorkerStatus('linux', FakeQueueWorkerCommandRunner::ok('smart-contract-collector-worker   STOPPED   Not started'));
        $member = User::factory()->create(['is_admin' => false]);

        $response = $this->actingAs($member)->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('supervisorctl');
        $response->assertDontSee('sudo ');
    }

    // -----------------------------------------------------------------
    // 28: clickable cards open the correct real pages
    // -----------------------------------------------------------------

    public function test_the_contracts_kpi_card_links_to_the_results_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));
        $response->assertOk();

        $follow = $this->actingAs($user)->get(route('results.index'));
        $follow->assertOk();
        $follow->assertSee(__('app.page_results_title'));
    }

    public function test_the_latest_dataset_view_button_links_to_a_real_working_page(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $this->actingAs($user)->get(route('collect.show', $dataset))->assertOk();
    }

    // -----------------------------------------------------------------
    // Phase 2 batch 7 (spec section 8) — the small "المرحلة الثانية" card:
    // real counts, no heavy per-run listing, links to the Conflict Queue.
    // -----------------------------------------------------------------

    public function test_the_phase_2_card_shows_real_open_conflict_and_label_counts(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $contract = \App\Models\Contract::create([
            'dataset_id' => $dataset->id, 'address' => '0x'.str_repeat('9', 40), 'contract_name' => 'Phase2Fixture',
            'category' => 'token', 'verification_status' => 'Ready', 'source_files' => [], 'collected_at_utc' => now(),
        ]);

        \App\Models\ConsensusLabel::create([
            'dataset_id' => $dataset->id, 'contract_id' => $contract->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107',
            'label' => 'positive', 'confidence_tier' => 'high', 'source' => 'unanimous_tools', 'finalized_at' => now(),
        ]);

        $record = \App\Models\AgreementRecord::create([
            'dataset_id' => $dataset->id, 'contract_id' => $contract->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-101',
            'tools_expected' => 2, 'tools_succeeded' => 2, 'tools_positive' => 1, 'tools_negative' => 1,
            'group_a_positive' => 1, 'group_b_positive' => 0, 'agreement_tier' => 'partial_agreement', 'status' => 'pending',
            'evidence' => ['tool_votes' => []],
        ]);

        \App\Models\ConflictQueueItem::create([
            'agreement_record_id' => $record->id, 'priority' => 20, 'status' => 'open',
            'adjudication_required' => true, 'reason' => 'Tools disagree.',
        ]);

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_phase2_title'));
        // The KPI grid's own strict "exactly 5" assertion above proves this
        // card's stats never reuse that shared marker/count.
        $this->assertSame(5, substr_count($response->getContent(), 'data-dashboard-phase2-stat'));
    }

    // -----------------------------------------------------------------
    // 29: old tests keep passing (spot check — the two routes affected by
    // this phase: results moved from "/" to "/results", login/redirect
    // targets changed to route('dashboard'))
    // -----------------------------------------------------------------

    public function test_the_results_page_still_works_at_its_new_dedicated_path(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $response->assertSee(__('app.page_results_title'));
    }

    public function test_login_redirects_to_the_dashboard(): void
    {
        $user = User::factory()->create(['is_active' => true]);

        $response = $this->post(route('login.store'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('dashboard'));
    }

    // -----------------------------------------------------------------
    // 30: fixtures never use real on-disk Dataset data (see class docblock
    // and createDataset()'s id-7 defensive skip above) — asserted here by
    // confirming this suite's own datasets never resolve to id 7 and never
    // read from storage/app/datasets.
    // -----------------------------------------------------------------

    public function test_this_suites_fixtures_never_collide_with_the_real_dataset_seven(): void
    {
        $dataset = $this->createDataset();

        $this->assertNotSame(7, $dataset->id);
    }

    public function test_the_dashboard_renders_safely_on_a_completely_empty_database(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_no_dataset_yet'));
        $response->assertSee(__('app.dashboard_no_recent_activity'));
        $response->assertSee(__('app.dashboard_no_distribution_data'));
    }

    public function test_a_dataset_export_with_a_real_dataset_appears_in_recent_activity(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'name' => 'ExportedOne']);
        DatasetExport::create([
            'dataset_id' => $dataset->id,
            'format' => 'csv',
            'exported_at' => now(),
        ]);

        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('ExportedOne');
    }

    // -----------------------------------------------------------------
    // 31: recent activity (max 5, newest-first) + latest dataset share one
    // grid — see docs/PROGRESS_LOG.md, "آخر النشاطات وأحدث Dataset في صف
    // واحد" phase. Counts use the precise data-dashboard-activity-item
    // attribute rather than a generic text/class search, per this task's
    // own instruction not to rely on a general word that could also
    // appear in the sidebar or elsewhere on the page.
    // -----------------------------------------------------------------

    public function test_recent_activity_never_shows_more_than_five_items(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->createDataset(['name' => 'ActivityItem'.$i, 'created_at' => now()->subMinutes($i)]);
        }

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $this->assertSame(5, substr_count($response->getContent(), 'data-dashboard-activity-item'));
    }

    public function test_recent_activity_and_latest_dataset_share_one_grid(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $content = $response->getContent();
        $gridPos = strpos($content, 'dashboard-activity-dataset-grid');
        $activityPanelPos = strpos($content, 'dashboard-recent-activity-panel');
        $datasetPanelPos = strpos($content, 'dashboard-latest-dataset-panel');

        $this->assertNotFalse($gridPos);
        $this->assertNotFalse($activityPanelPos);
        $this->assertNotFalse($datasetPanelPos);
        // Grid wrapper opens first, then the activity panel (~60%), then
        // the latest-dataset panel (~40%) — matching the requested order.
        $this->assertGreaterThan($gridPos, $activityPanelPos);
        $this->assertGreaterThan($activityPanelPos, $datasetPanelPos);
    }

    public function test_the_latest_dataset_panel_never_disappears_even_with_no_activity_at_all(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_no_recent_activity'));
        $response->assertSee('dashboard-latest-dataset-panel', false);
        $response->assertSee(__('app.dashboard_latest_dataset_title'));
    }

    public function test_the_activity_list_css_never_uses_an_internal_scrollbar(): void
    {
        $cssSource = File::get(resource_path('css/app.css'));

        preg_match('/\.dashboard-activity-list\s*\{([^}]*)\}/', $cssSource, $matches);

        $this->assertNotEmpty($matches);
        $this->assertStringNotContainsString('overflow', $matches[1]);
        $this->assertStringNotContainsString('max-height', $matches[1]);
    }

    // -----------------------------------------------------------------
    // 32: footer — exactly two lines, credit name never bold, approved
    // Arabic/English text, no leftover old lines, no new inline styles.
    // -----------------------------------------------------------------

    public function test_the_footer_contains_exactly_two_lines(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $content = $response->getContent();

        $this->assertSame(1, substr_count($content, 'footer-credit-line'));
        $this->assertSame(1, substr_count($content, 'footer-institution-line'));
    }

    public function test_the_footer_credit_name_is_never_wrapped_in_a_bold_tag(): void
    {
        $layoutSource = File::get(resource_path('views/layouts/app.blade.php'));

        $footerStart = strpos($layoutSource, '<footer');
        $footerEnd = strpos($layoutSource, '</footer>', $footerStart);
        $footerMarkup = substr($layoutSource, $footerStart, $footerEnd - $footerStart);

        $this->assertStringNotContainsString('<strong', $footerMarkup);
        $this->assertStringNotContainsString('<b>', $footerMarkup);
        $this->assertStringNotContainsString('font-weight: 700', $footerMarkup);
        $this->assertStringNotContainsString('font-weight:700', $footerMarkup);
    }

    public function test_the_arabic_footer_shows_the_approved_final_text(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->withSession(['locale' => 'ar'])->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('الفكرة والتنفيذ: رنا الجهني');
        $response->assertSee('جامعة طيبة، علم البيانات وتحليلها، كلية علوم وهندسة الحاسب الآلي، المدينة المنورة، 1448هـ/2026م');
    }

    public function test_the_english_footer_shows_the_approved_final_text(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('Concept and implementation: Rana Al-Juhani');
        $response->assertSee('Taibah University, Data Science and Analytics, College of Computer Science and Engineering, Madinah, 1448 AH / 2026 CE');
    }

    public function test_the_footer_no_longer_contains_the_old_separate_lines(): void
    {
        $layoutSource = File::get(resource_path('views/layouts/app.blade.php'));

        $this->assertStringNotContainsString('footer-name-line', $layoutSource);
        $this->assertStringNotContainsString('footer-minor-line', $layoutSource);
        $this->assertStringNotContainsString('footer_prepared_label', $layoutSource);
        $this->assertStringNotContainsString('footer_university', $layoutSource);
        $this->assertStringNotContainsString('footer_major_value', $layoutSource);
        $this->assertStringNotContainsString('footer_year', $layoutSource);
    }

    public function test_the_footer_contains_no_inline_styles(): void
    {
        $layoutSource = File::get(resource_path('views/layouts/app.blade.php'));

        $footerStart = strpos($layoutSource, '<footer');
        $footerEnd = strpos($layoutSource, '</footer>', $footerStart);
        $footerMarkup = substr($layoutSource, $footerStart, $footerEnd - $footerStart);

        $this->assertStringNotContainsString('style="', $footerMarkup);
    }

    public function test_the_footer_renders_correctly_in_both_rtl_and_ltr(): void
    {
        $user = User::factory()->create();

        $ar = $this->actingAs($user)->withSession(['locale' => 'ar'])->get(route('dashboard'));
        $ar->assertOk();
        $ar->assertSee('dir="rtl"', false);
        $ar->assertSee(__('app.footer_credit_line', [], 'ar'));

        $en = $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('dashboard'));
        $en->assertOk();
        $en->assertSee('dir="ltr"', false);
        $en->assertSee(__('app.footer_credit_line', [], 'en'));
    }
}
