<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Writes a file "atomically": content goes to a temp file in the same
 * directory first, then a single rename() puts it at the final path — so a
 * concurrent reader can never observe a partially-written file there. Used
 * for every generated dataset artifact where a half-written file would be
 * worse than a stale one (quality_report.json, schema.json, datasheet.md,
 * release manifests/packages).
 */
class AtomicFile
{
    public static function put(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($path));

        $tmp = $path.'.tmp-'.bin2hex(random_bytes(6));

        File::put($tmp, $contents);
        rename($tmp, $path);
    }
}
