<?php

namespace App\Services\Imports;

use Illuminate\Support\Facades\File;

/**
 * Discovers a contract's actual source/abi/bytecode files by scanning
 * $basePath/contracts/{address}/ directly — never by trusting a path
 * string taken from an uploaded dataset.json/dataset.csv. Used identically
 * against the session's staging folder (during preview/classification) and
 * against a batch's final dataset storage folder (after copying), since
 * both preserve the same contracts/{address}/... layout.
 */
class ContractFileDiscovery
{
    /**
     * @return list<string>
     */
    public function sourceFiles(string $basePath, string $address): array
    {
        $sourcesDir = $basePath.'/contracts/'.$address.'/sources';

        if (! is_dir($sourcesDir)) {
            return [];
        }

        $files = [];

        foreach (File::allFiles($sourcesDir) as $file) {
            if (strtolower($file->getExtension()) !== 'sol') {
                continue;
            }

            $absolute = $file->getPathname();
            $relative = str_replace('\\', '/', substr($absolute, strlen($sourcesDir) + 1));
            $files[] = 'contracts/'.$address.'/sources/'.$relative;
        }

        sort($files);

        return $files;
    }

    public function abiFile(string $basePath, string $address): ?string
    {
        return is_file($basePath.'/contracts/'.$address.'/abi.json')
            ? 'contracts/'.$address.'/abi.json'
            : null;
    }

    public function bytecodeFile(string $basePath, string $address): ?string
    {
        return is_file($basePath.'/contracts/'.$address.'/bytecode.hex')
            ? 'contracts/'.$address.'/bytecode.hex'
            : null;
    }

    public function abiIsValidJson(string $basePath, string $address): bool
    {
        $path = $basePath.'/contracts/'.$address.'/abi.json';

        if (! is_file($path)) {
            return false;
        }

        $decoded = json_decode((string) File::get($path), true);

        return is_array($decoded);
    }
}
