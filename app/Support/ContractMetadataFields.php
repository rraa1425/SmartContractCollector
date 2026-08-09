<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * The single place that turns a raw contract record (from a freshly
 * collected dataset.json, an older exported dataset.json/dataset.csv, or a
 * ZIP re-import) into the normalized `contracts` columns added for Phase 1
 * metadata persistence: balance_wei, transaction_count, creation_date_utc
 * (batch 1), and optimization_used, proxy_status, implementation_address
 * (batch-1 addendum — see docs/PROGRESS_LOG.md entry #73). Every path that
 * creates/updates a Contract row from a raw record —
 * App\Services\ContractImportService,
 * App\Services\Imports\ImportSessionClassifier, the backfill command — goes
 * through extract() so alias handling and validation exist in one place
 * only.
 *
 * A malformed value (negative number, non-numeric string, unparsable date,
 * unrecognized boolean token, malformed address) never throws and never
 * fabricates a value — it simply normalizes to null, exactly like a
 * genuinely missing field. In particular, a genuinely absent
 * optimization_used/proxy_status must stay null and must never be coerced
 * to false — false is only ever returned when the source record explicitly
 * says so.
 */
class ContractMetadataFields
{
    /**
     * @var list<string>
     */
    private const BALANCE_WEI_KEYS = ['balance_wei', 'Balance Wei', 'balance'];

    /**
     * @var list<string>
     */
    private const TRANSACTION_COUNT_KEYS = ['transaction_count', 'Transaction Count'];

    /**
     * @var list<string>
     */
    private const CREATION_DATE_KEYS = ['creation_date_utc', 'Creation Date UTC', 'creation_date'];

    /**
     * @var list<string>
     */
    private const OPTIMIZATION_USED_KEYS = ['optimization_used', 'Optimization Used', 'optimization'];

    /**
     * @var list<string>
     */
    private const PROXY_STATUS_KEYS = ['proxy_status', 'Proxy Status', 'is_proxy', 'proxy'];

    /**
     * @var list<string>
     */
    private const IMPLEMENTATION_ADDRESS_KEYS = ['implementation_address', 'Implementation Address', 'implementation'];

    /**
     * @param  array<string, mixed>  $record
     * @return array{balance_wei: ?string, transaction_count: ?int, creation_date_utc: ?string, optimization_used: ?bool, proxy_status: ?bool, implementation_address: ?string}
     */
    public static function extract(array $record): array
    {
        return [
            'balance_wei' => self::balanceWei(self::firstPresent($record, self::BALANCE_WEI_KEYS)),
            'transaction_count' => self::nonNegativeInt(self::firstPresent($record, self::TRANSACTION_COUNT_KEYS)),
            'creation_date_utc' => self::utcDate(self::firstPresent($record, self::CREATION_DATE_KEYS)),
            'optimization_used' => self::parseBoolean(self::firstPresent($record, self::OPTIMIZATION_USED_KEYS)),
            'proxy_status' => self::parseBoolean(self::firstPresent($record, self::PROXY_STATUS_KEYS)),
            'implementation_address' => self::implementationAddress(self::firstPresent($record, self::IMPLEMENTATION_ADDRESS_KEYS)),
        ];
    }

    /**
     * balance_wei formatted as ETH for display only — bcmath (18-decimal,
     * arbitrary precision), never a float cast, so a uint256-sized balance
     * never loses precision. Trailing zeros (and a bare trailing ".") are
     * trimmed for readability; a whole-ETH amount is returned without a
     * decimal point at all.
     */
    public static function weiToEth(string $weiDigits): string
    {
        $eth = bcdiv($weiDigits, '1000000000000000000', 18);

        if (str_contains($eth, '.')) {
            $eth = rtrim(rtrim($eth, '0'), '.');
        }

        return $eth === '' ? '0' : $eth;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<string>  $keys
     */
    private static function firstPresent(array $record, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $record) && $record[$key] !== null && $record[$key] !== '') {
                return $record[$key];
            }
        }

        return null;
    }

    /**
     * Only a non-negative base-10 integer string of up to 78 digits (the
     * maximum a uint256 can hold) is accepted — anything else (negative,
     * decimal, hex, non-numeric) normalizes to null rather than being
     * guessed at. Leading zeros are stripped (kept as "0" for a zero
     * balance) so the same value always compares equal regardless of how
     * it was originally formatted.
     */
    private static function balanceWei(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        if ($string === '' || preg_match('/^\d{1,78}$/', $string) !== 1) {
            return null;
        }

        $trimmed = ltrim($string, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private static function nonNegativeInt(mixed $value): ?int
    {
        if ($value === null || is_bool($value) || ! is_numeric($value)) {
            return null;
        }

        $number = $value + 0;

        if (is_float($number) && floor($number) !== $number) {
            return null;
        }

        $int = (int) $number;

        return $int >= 0 ? $int : null;
    }

    /**
     * Parses an ISO-8601-ish string (or a numeric unix timestamp) and
     * normalizes it to "Y-m-d H:i:s" in UTC — matches Contract's
     * `creation_date_utc` => 'datetime' cast. An unparsable value normalizes
     * to null rather than throwing.
     */
    private static function utcDate(mixed $value): ?string
    {
        if ($value === null || (! is_string($value) && ! is_numeric($value))) {
            return null;
        }

        try {
            $date = is_numeric($value) && ! str_contains((string) $value, ':')
                ? new DateTimeImmutable('@'.$value)
                : new DateTimeImmutable((string) $value);
        } catch (Throwable) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Accepts a real PHP bool, an int 0/1, or a string among
     * "1"/"0"/"true"/"false"/"yes"/"no" (case-insensitive) — anything else,
     * including an absent value (firstPresent() already returns null for
     * that), normalizes to null rather than being guessed at. A present
     * `false` is returned as `false`, never silently dropped to null, and a
     * genuinely absent value is never coerced to `false`.
     */
    private static function parseBoolean(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true', 'yes' => true,
                '0', 'false', 'no' => false,
                default => null,
            };
        }

        return null;
    }

    /**
     * Only a lowercased, exactly-42-character `0x` + 40-hex-char string is
     * accepted — anything else (wrong length, non-hex, non-string/numeric)
     * normalizes to null rather than being stored malformed. Never throws.
     */
    private static function implementationAddress(mixed $value): ?string
    {
        if ($value === null || (! is_string($value) && ! is_numeric($value))) {
            return null;
        }

        $string = strtolower(trim((string) $value));

        return preg_match('/^0x[a-f0-9]{40}$/', $string) === 1 ? $string : null;
    }
}
