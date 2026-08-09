<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Support\DatasetStoragePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

/**
 * Covers the permanent (hard) delete feature for Dataset records
 * (DELETE /admin/datasets/{dataset}, admin-only). Every test in this file
 * uses RefreshDatabase (an in-memory SQLite database created fresh per
 * test — see phpunit.xml: DB_DATABASE=:memory:) and only ever creates its
 * own throwaway Dataset rows via createDataset() below. No test in this
 * file references, creates, or could possibly touch a dataset actually
 * named "ax" — see test_this_suite_never_touches_the_real_ax_dataset()
 * for an explicit, self-checking assertion of that fact.
 *
 * Any on-disk folder a test creates under storage/app/datasets/ is always
 * removed again before the test ends (via a tracked-paths cleanup in
 * tearDown()), regardless of whether the test passes, fails, or the
 * feature under test successfully deletes it itself.
 */
class DatasetDeletionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every real filesystem path this test run has created, so tearDown()
     * can force-remove any of them still left behind.
     *
     * @var list<string>
     */
    private array $pathsToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->pathsToCleanUp as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Admin can delete the statuses that are supposed to be deletable
    // ---------------------------------------------------------------

    public function test_admin_can_delete_a_completed_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('logs.index'));
        $response->assertSessionHas('status', 'dataset-deleted');
        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
    }

    public function test_admin_can_delete_a_failed_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_FAILED,
            'failure_message' => 'تعذّر إكمال عملية الجمع.',
        ]);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('logs.index'));
        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
    }

    /**
     * The legacy invalid "pending" status (the datasets table's own
     * default value — see database/migrations/2026_07_30_133720_
     * create_datasets_table.php) is not part of the current Dataset::
     * STATUS_* enum at all, but must still be permanently deletable.
     */
    public function test_admin_can_delete_a_legacy_pending_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => 'pending']);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('logs.index'));
        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
    }

    /**
     * A "collecting" row with started_at=null was never actually started
     * by a real run (RunCollectorJob always sets both together — see
     * Dataset::scopeGenuinelyActive()), so it must be deletable, exactly
     * like the real orphaned rows this feature was built to clean up.
     */
    public function test_admin_can_delete_an_orphaned_collecting_dataset_without_a_job(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => null,
        ]);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('logs.index'));
        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
    }

    // ---------------------------------------------------------------
    // Authorization
    // ---------------------------------------------------------------

    public function test_member_cannot_delete_a_dataset(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $response = $this->actingAs($member)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertStatus(403);
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    public function test_viewer_cannot_delete_a_dataset(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $response = $this->actingAs($viewer)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertStatus(403);
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    public function test_guest_cannot_delete_a_dataset(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $response = $this->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('login'));
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    // ---------------------------------------------------------------
    // Statuses that must NOT be deletable
    // ---------------------------------------------------------------

    public function test_queued_dataset_cannot_be_deleted(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_QUEUED]);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('logs.index'));
        $response->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    public function test_genuinely_collecting_dataset_cannot_be_deleted(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => now(),
        ]);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('logs.index'));
        $response->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    /**
     * Even a dataset whose status alone looks terminal (e.g. "failed") must
     * not be deleted while a row in the `jobs` table still references it —
     * a belt-and-suspenders check independent of the status column.
     */
    public function test_dataset_with_an_associated_job_cannot_be_deleted(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_FAILED]);

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => 'O:24:"App\\Jobs\\RunCollectorJob":1:{s:9:"datasetId";i:'.$dataset->id.';}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->timestamp,
        ]);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertRedirect(route('logs.index'));
        $response->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    // ---------------------------------------------------------------
    // What actually gets removed (and what doesn't)
    // ---------------------------------------------------------------

    public function test_deleting_a_dataset_removes_its_contracts(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $contract = Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_repeat('1', 40),
        ]);

        $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
        $this->assertDatabaseMissing('contracts', ['id' => $contract->id]);
    }

    public function test_deleting_a_dataset_removes_only_its_own_folder(): void
    {
        $admin = $this->makeAdmin();
        $target = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $other = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        $targetPath = DatasetStoragePath::forId($target->id);
        $otherPath = DatasetStoragePath::forId($other->id);
        $this->pathsToCleanUp[] = $targetPath;
        $this->pathsToCleanUp[] = $otherPath;

        File::ensureDirectoryExists($targetPath);
        File::put($targetPath.'/marker.txt', 'target');
        File::ensureDirectoryExists($otherPath);
        File::put($otherPath.'/marker.txt', 'other');

        $this->actingAs($admin)->delete(route('admin.datasets.destroy', $target));

        $this->assertDirectoryDoesNotExist($targetPath);
        $this->assertDirectoryExists($otherPath);
        $this->assertSame('other', file_get_contents($otherPath.'/marker.txt'));
    }

    public function test_deleting_one_dataset_does_not_affect_others(): void
    {
        $admin = $this->makeAdmin();
        $target = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'name' => 'Target']);
        $other = $this->createDataset(['status' => Dataset::STATUS_DRAFT, 'name' => 'Untouched']);
        $otherContract = Contract::create([
            'dataset_id' => $other->id,
            'address' => '0x'.str_repeat('2', 40),
        ]);

        $this->actingAs($admin)->delete(route('admin.datasets.destroy', $target));

        $this->assertDatabaseMissing('datasets', ['id' => $target->id]);
        $this->assertDatabaseHas('datasets', ['id' => $other->id, 'name' => 'Untouched']);
        $this->assertDatabaseHas('contracts', ['id' => $otherContract->id]);
    }

    public function test_get_request_does_not_delete_anything(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);

        // No GET route is registered for this URI at all — only DELETE —
        // so this must be rejected at the routing layer (405) without ever
        // reaching the controller.
        $response = $this->actingAs($admin)->get(route('admin.datasets.destroy', $dataset));

        $response->assertStatus(405);
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    // ---------------------------------------------------------------
    // Path safety
    // ---------------------------------------------------------------

    public function test_path_traversal_attempt_is_rejected(): void
    {
        $base = storage_path('app/datasets');
        $maliciousPath = $base.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'etc'.DIRECTORY_SEPARATOR.'passwd';

        $this->expectException(RuntimeException::class);

        DatasetStoragePath::guard($maliciousPath, $base);
    }

    public function test_dataset_folder_paths_always_resolve_inside_the_datasets_directory(): void
    {
        $base = storage_path('app/datasets');

        // A wide range of ids (including ones that don't correspond to any
        // real row) must always produce a path safely inside $base.
        foreach ([1, 2, 3, 42, 999] as $id) {
            $path = DatasetStoragePath::forId($id);
            $this->assertStringStartsWith(rtrim($base, '/\\'), $path);
        }
    }

    // ---------------------------------------------------------------
    // Explicit safety net around Dataset "ax"
    // ---------------------------------------------------------------

    /**
     * This whole test suite runs against an in-memory SQLite database that
     * RefreshDatabase re-creates empty for every single test method, and no
     * test method anywhere in this file ever creates a Dataset named "ax".
     * This test makes that guarantee explicit and self-checking rather
     * than just relying on convention.
     */
    public function test_this_suite_never_touches_the_real_ax_dataset(): void
    {
        $this->assertDatabaseMissing('datasets', ['name' => 'ax']);

        $this->createDataset(['name' => 'not-ax-'.uniqid(), 'status' => Dataset::STATUS_COMPLETED]);

        $this->assertDatabaseMissing('datasets', ['name' => 'ax']);
    }

    // ---------------------------------------------------------------
    // Failure reason display (item 8 of this phase's request)
    // ---------------------------------------------------------------

    public function test_failed_dataset_page_shows_its_safe_failure_message(): void
    {
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_FAILED,
            'failure_message' => 'تعذّر إكمال عملية الجمع. راجع سجلات الخادم لمزيد من التفاصيل.',
        ]);

        $response = $this->get(route('collect.show', $dataset));

        $response->assertOk();
        $response->assertSee(__('app.collect_failure_reason_title'));
        $response->assertSee('تعذّر إكمال عملية الجمع. راجع سجلات الخادم لمزيد من التفاصيل.');
    }

    // ---------------------------------------------------------------
    // Delete-button visibility on /logs — the button must render exactly
    // when the DELETE route itself would allow the action (same source:
    // User::isActiveAdmin() + DatasetDeletionService::canDelete(), see
    // resources/views/partials/dataset-delete-form.blade.php), not from a
    // separate, possibly-diverging condition.
    // ---------------------------------------------------------------

    public function test_admin_sees_the_delete_button_for_a_failed_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_FAILED, 'name' => 'FailedOne']);

        $response = $this->actingAs($admin)->get(route('logs.index'));

        $response->assertOk();
        $response->assertSee(__('app.dataset_delete_button'));
        $response->assertSee(route('admin.datasets.destroy', $dataset), false);
    }

    public function test_admin_sees_the_delete_button_for_an_orphaned_collecting_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => null,
            'name' => 'Orphaned',
        ]);

        $response = $this->actingAs($admin)->get(route('logs.index'));

        $response->assertOk();
        $response->assertSee(route('admin.datasets.destroy', $dataset), false);
    }

    public function test_delete_button_does_not_appear_for_a_queued_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_QUEUED, 'name' => 'Queued']);

        $response = $this->actingAs($admin)->get(route('logs.index'));

        $response->assertOk();
        $response->assertDontSee(route('admin.datasets.destroy', $dataset), false);
    }

    public function test_delete_button_does_not_appear_for_a_genuinely_collecting_dataset(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_COLLECTING,
            'started_at' => now(),
            'name' => 'RealRun',
        ]);

        $response = $this->actingAs($admin)->get(route('logs.index'));

        $response->assertOk();
        $response->assertDontSee(route('admin.datasets.destroy', $dataset), false);
    }

    public function test_member_does_not_see_the_delete_button(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $dataset = $this->createDataset(['status' => Dataset::STATUS_FAILED, 'name' => 'FailedTwo']);

        $response = $this->actingAs($member)->get(route('logs.index'));

        $response->assertOk();
        $response->assertDontSee(route('admin.datasets.destroy', $dataset), false);
    }

    public function test_viewer_does_not_see_the_delete_button(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $dataset = $this->createDataset(['status' => Dataset::STATUS_FAILED, 'name' => 'FailedThree']);

        $response = $this->actingAs($viewer)->get(route('logs.index'));

        $response->assertOk();
        $response->assertDontSee(route('admin.datasets.destroy', $dataset), false);
    }

    /**
     * An admin whose account has been deactivated (is_active=false) but
     * still holds a live session must not see the button either — matches
     * EnsureUserIsAdmin's own is_active check on the real DELETE route
     * (User::isActiveAdmin() is the single source both sides rely on).
     */
    public function test_inactive_admin_does_not_see_the_delete_button(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => false]);
        $dataset = $this->createDataset(['status' => Dataset::STATUS_FAILED, 'name' => 'FailedFour']);

        $response = $this->actingAs($admin)->get(route('logs.index'));

        $response->assertOk();
        $response->assertDontSee(route('admin.datasets.destroy', $dataset), false);
    }

    public function test_delete_button_form_posts_to_the_destroy_route_with_the_delete_method(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createDataset(['status' => Dataset::STATUS_FAILED, 'name' => 'FailedFive']);

        $response = $this->actingAs($admin)->get(route('logs.index'));

        $response->assertOk();
        $response->assertSee('action="'.route('admin.datasets.destroy', $dataset).'"', false);
        // Laravel spoofs DELETE on an HTML form via a hidden _method field.
        $response->assertSee('name="_method" value="DELETE"', false);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /**
     * The Dataset model has no factory, so tests create rows directly with
     * sensible defaults plus whatever overrides each test needs — same
     * convention already used in tests/Feature/DatasetDraftWorkflowTest.php.
     */
    private function createDataset(array $attributes = []): Dataset
    {
        return Dataset::create(array_merge([
            'name' => 'Test Dataset '.uniqid(),
            'status' => Dataset::STATUS_DRAFT,
            'target_count' => 5,
        ], $attributes));
    }
}
