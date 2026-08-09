<?php

namespace App\Support;

use RuntimeException;

/**
 * Builds the on-disk paths used for an ImportSession's uploaded ZIP and its
 * extracted staging folder — storage/app/imports/sessions/{id}/... Same
 * "build from a numeric id only, verify it resolves inside the base
 * directory" discipline as App\Support\DatasetStoragePath.
 */
class ImportSessionStoragePath
{
    public static function root(): string
    {
        return storage_path('app/imports/sessions');
    }

    public static function forId(int $id): string
    {
        $base = self::root();
        $path = $base.DIRECTORY_SEPARATOR.self::folderName($id);

        return DatasetStoragePath::guard($path, $base);
    }

    public static function zipFileForId(int $id): string
    {
        return self::forId($id).DIRECTORY_SEPARATOR.'source.zip';
    }

    public static function stagingForId(int $id): string
    {
        return self::forId($id).DIRECTORY_SEPARATOR.'staging';
    }

    private static function folderName(int $id): string
    {
        return sprintf('session_%05d', $id);
    }
}
