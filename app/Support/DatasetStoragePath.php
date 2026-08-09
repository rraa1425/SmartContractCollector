<?php

namespace App\Support;

use RuntimeException;

/**
 * Builds the on-disk paths used for a dataset's collected files, and for
 * the temporary "staging" location used while permanently deleting a
 * dataset (see App\Services\DatasetDeletionService).
 *
 * Every path is built from a numeric dataset ID only — never from the
 * dataset's name or any other user-supplied string — and is defensively
 * verified to resolve inside storage/app/datasets before being returned.
 * This class has no side effects (it never touches the filesystem); it
 * only computes and validates strings, which makes the path-safety logic
 * itself independently unit-testable (see guard()).
 */
class DatasetStoragePath
{
    /**
     * storage/app/datasets/dataset_XXX — same zero-padded, 3-digit naming
     * convention already used by App\Jobs\RunCollectorJob.
     */
    public static function forId(int $id): string
    {
        $base = storage_path('app/datasets');
        $path = $base.DIRECTORY_SEPARATOR.self::folderName($id);

        return self::guard($path, $base);
    }

    /**
     * storage/app/datasets/.deleting/dataset_XXX — a temporary staging slot
     * a dataset's folder is moved into during the delete transaction, so it
     * can be restored if the database part of the deletion fails, and only
     * permanently removed after the transaction commits successfully.
     */
    public static function deletingSlotForId(int $id): string
    {
        $datasetsBase = storage_path('app/datasets');
        $stagingBase = $datasetsBase.DIRECTORY_SEPARATOR.'.deleting';
        $path = $stagingBase.DIRECTORY_SEPARATOR.self::folderName($id);

        // The staging root itself must also resolve inside storage/app/datasets.
        self::guard($stagingBase, $datasetsBase);

        return self::guard($path, $datasetsBase);
    }

    private static function folderName(int $id): string
    {
        return sprintf('dataset_%03d', $id);
    }

    /**
     * Verify that $path resolves inside $base — no ".." traversal
     * segments, and the normalized path must literally start with the
     * normalized base. Works without requiring either path to exist on
     * disk yet (unlike realpath(), which returns false for a path that has
     * not been created), so it is safe to call before a folder is moved or
     * created. Returns $path unchanged when it passes, throws otherwise.
     */
    public static function guard(string $path, string $base): string
    {
        $normalizedBase = rtrim(str_replace('\\', '/', $base), '/');
        $normalizedPath = str_replace('\\', '/', $path);

        if (str_contains($normalizedPath, '..')) {
            throw new RuntimeException('Refusing to use a dataset storage path containing traversal segments.');
        }

        if (! str_starts_with($normalizedPath.'/', $normalizedBase.'/')) {
            throw new RuntimeException('Refusing to use a dataset storage path outside storage/app/datasets.');
        }

        return $path;
    }
}
