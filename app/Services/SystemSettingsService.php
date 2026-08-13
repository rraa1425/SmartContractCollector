<?php

namespace App\Services;

use App\Models\SystemSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SystemSettingsService
{
    /**
     * The only keys this service will ever read or write. Any other key
     * throws immediately — this is what prevents a controller or request
     * from ever persisting an arbitrary, user-supplied setting name.
     */
    public const ALLOWED_KEYS = ['collector_python', 'collector_path', 'etherscan_api_key', 'PYTHONUSERBASE'];

    /**
     * Keys whose value is encrypted at rest via Crypt::encryptString().
     */
    private const ENCRYPTED_KEYS = ['etherscan_api_key'];

    /**
     * Read and, if needed, decrypt a setting's value. Decryption happens
     * here on the server only — callers (including Blade views) only ever
     * receive the final plain value, and views must not print it directly;
     * use maskedTail() for anything shown in the UI.
     */
    public function get(string $key): ?string
    {
        $this->assertAllowedKey($key);

        $setting = SystemSetting::query()->where('key', $key)->first();

        if (! $setting || $setting->value === null || $setting->value === '') {
            return null;
        }

        if ($setting->is_encrypted) {
            try {
                return Crypt::decryptString($setting->value);
            } catch (Throwable $e) {
                Log::warning('SystemSettingsService: failed to decrypt a stored setting', ['key' => $key]);

                return null;
            }
        }

        return $setting->value;
    }

    public function has(string $key): bool
    {
        $value = $this->get($key);

        return $value !== null && $value !== '';
    }

    /**
     * @return array<string, string|null>
     */
    public function all(): array
    {
        return collect(self::ALLOWED_KEYS)
            ->mapWithKeys(fn (string $key) => [$key => $this->get($key)])
            ->all();
    }

    /**
     * Store (or clear, when $value is null) a setting. Sensitive keys are
     * transparently encrypted before being written to the database.
     */
    public function set(string $key, ?string $value): void
    {
        $this->assertAllowedKey($key);

        $shouldEncrypt = in_array($key, self::ENCRYPTED_KEYS, true) && $value !== null && $value !== '';

        $stored = match (true) {
            $value === null || $value === '' => null,
            $shouldEncrypt => Crypt::encryptString($value),
            default => $value,
        };

        SystemSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $stored, 'is_encrypted' => $shouldEncrypt]
        );
    }

    public function forget(string $key): void
    {
        $this->assertAllowedKey($key);

        SystemSetting::query()->where('key', $key)->delete();
    }

    /**
     * Safe-for-display representation: 8 mask dots followed by the last
     * few real characters only. Never returns anything close to the full
     * value. Returns null when nothing is stored.
     */
    public function maskedTail(string $key, int $visible = 4): ?string
    {
        $value = $this->get($key);

        if ($value === null || $value === '') {
            return null;
        }

        $tail = mb_substr($value, -$visible);

        return str_repeat('•', 8).$tail;
    }

    private function assertAllowedKey(string $key): void
    {
        if (! in_array($key, self::ALLOWED_KEYS, true)) {
            throw new RuntimeException("Unknown system setting key: {$key}");
        }
    }
}
