<?php

namespace App\Services;

use App\Exceptions\DatasetNotDeletableException;
use App\Models\Dataset;
use App\Models\DatasetRelease;
use App\Support\DatasetStoragePath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Permanently (hard) deletes a Dataset and everything that belongs to it:
 * its contracts rows and its on-disk output folder. No soft delete, no
 * archive — this is irreversible by design, per explicit project
 * requirements. Admin-only authorization is enforced by the route's
 * middleware (see routes/web.php + App\Http\Middleware\EnsureUserIsAdmin),
 * not by this service.
 */
class DatasetDeletionService
{
    /**
     * Whether $dataset currently qualifies for permanent deletion. Safe to
     * call from views (e.g. to decide whether to render a delete button) —
     * performs no writes.
     */
    public function canDelete(Dataset $dataset): bool
    {
        try {
            $this->assertDeletable($dataset);

            return true;
        } catch (DatasetNotDeletableException) {
            return false;
        }
    }

    /**
     * Throws DatasetNotDeletableException (with a safe, translated message)
     * if $dataset must not be deleted right now. A dataset qualifies only
     * when:
     *   - it has no `released` row in dataset_releases (Phase 1 batch 4 —
     *     a published, checksummed snapshot must never be able to silently
     *     disappear along with the data it describes; a `draft`/`building`/
     *     `failed` release does NOT block deletion — only `released` does),
     *     AND
     *   - its status is not "queued" (queued can never be deleted directly
     *     — it must be cancelled first), AND
     *   - it is not genuinely "collecting" (status=collecting with a
     *     non-null started_at — see Dataset::scopeGenuinelyActive() for why
     *     started_at is the airtight liveness signal for that status), AND
     *   - it has no matching row left in the jobs table (belt-and-suspenders
     *     check: even a dataset that looks terminal on the status column
     *     alone must not be deleted while a queue job could still act on
     *     it).
     * Every other status — including the legacy invalid "pending" value
     * and a "collecting" row with started_at=null (an orphaned/leftover
     * row, never a real run — see docs/PROGRESS_LOG.md entry #35) — is
     * deletable.
     */
    public function assertDeletable(Dataset $dataset): void
    {
        if (DatasetRelease::query()->where('dataset_id', $dataset->id)->where('status', DatasetRelease::STATUS_RELEASED)->exists()) {
            throw new DatasetNotDeletableException(__('app.dataset_delete_forbidden_released'));
        }

        if ($dataset->status === Dataset::STATUS_QUEUED) {
            throw new DatasetNotDeletableException(__('app.dataset_delete_forbidden_active'));
        }

        if ($dataset->status === Dataset::STATUS_COLLECTING && $dataset->started_at !== null) {
            throw new DatasetNotDeletableException(__('app.dataset_delete_forbidden_active'));
        }

        if ($this->hasAssociatedJob($dataset->id)) {
            throw new DatasetNotDeletableException(__('app.dataset_delete_forbidden_active'));
        }
    }

    /**
     * Permanently delete $dataset: its contracts, its database row, and its
     * on-disk output folder (if any). Sequence, inside a DB transaction
     * with the row locked:
     *   1. Re-fetch + lockForUpdate, re-check deletability (protects
     *      against a race between the page loading and the delete request
     *      landing — e.g. the dataset started collecting for real in the
     *      meantime).
     *   2. If an output folder exists, move it into storage/app/datasets/
     *      .deleting/ first (not deleted yet).
     *   3. Delete the dataset's contracts, then the dataset row itself.
     *   4. Commit.
     *   5. Only after a successful commit, permanently remove the staged
     *      folder from .deleting/.
     * If anything in steps 1-3 throws, the DB transaction rolls back
     * automatically and the moved folder (if any) is restored to its
     * original location before the exception is re-thrown — so the
     * database and filesystem can never end up disagreeing about whether
     * the dataset still exists. A dataset that never produced an output
     * folder (e.g. it never actually started collecting) is not an error —
     * there is simply nothing to move.
     */
    public function delete(Dataset $dataset): void
    {
        $originalPath = null;
        $stagedPath = null;
        $moved = false;

        try {
            DB::transaction(function () use ($dataset, &$originalPath, &$stagedPath, &$moved) {
                $locked = Dataset::query()->lockForUpdate()->find($dataset->id);

                if (! $locked) {
                    // Already gone (e.g. a duplicate double-submitted delete
                    // request) — nothing left to do, and nothing to
                    // roll back.
                    return;
                }

                $this->assertDeletable($locked);

                $originalPath = DatasetStoragePath::forId($locked->id);
                $stagedPath = DatasetStoragePath::deletingSlotForId($locked->id);

                if (is_dir($originalPath)) {
                    File::ensureDirectoryExists(dirname($stagedPath));

                    // Clear out any stale leftover from a previous attempt
                    // that failed after moving but is being retried.
                    if (is_dir($stagedPath)) {
                        File::deleteDirectory($stagedPath);
                    }

                    if (! File::moveDirectory($originalPath, $stagedPath)) {
                        throw new \RuntimeException('Failed to move the dataset output folder prior to deletion.');
                    }

                    $moved = true;
                }

                $locked->contracts()->delete();
                $locked->delete();
            });
        } catch (Throwable $exception) {
            // The DB transaction has already been rolled back automatically
            // by DB::transaction(). Undo the filesystem side too, so the
            // (still-intact) database row keeps matching its files.
            if ($moved && $stagedPath !== null && $originalPath !== null && is_dir($stagedPath)) {
                File::ensureDirectoryExists(dirname($originalPath));
                File::moveDirectory($stagedPath, $originalPath);
            }

            throw $exception;
        }

        if ($moved && $stagedPath !== null && is_dir($stagedPath)) {
            File::deleteDirectory($stagedPath);
        }
    }

    /**
     * Whether a row in the `jobs` table still references this dataset. The
     * default queue payload format serializes RunCollectorJob's public
     * $datasetId property as `"datasetId";i:{id};` — matching that exact
     * substring (including the trailing semicolon) avoids false positives
     * between ids that share a common prefix (e.g. 2 vs 20).
     */
    private function hasAssociatedJob(int $datasetId): bool
    {
        return DB::table('jobs')
            ->where('payload', 'like', '%"datasetId";i:'.$datasetId.';%')
            ->exists();
    }
}
