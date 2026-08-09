<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class TeamJoinLink extends Model
{
    public const LIFETIME_HOURS = 24;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'token_hash',
        'expires_at',
        'revoked_at',
        'created_by',
    ];

    /**
     * The raw token is never persisted, so there is nothing to hide from
     * serialization beyond the hash itself — hiding it anyway means the
     * hash can never accidentally leak into a JSON response either.
     */
    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public function status(): string
    {
        if ($this->isRevoked()) {
            return self::STATUS_REVOKED;
        }

        if ($this->isExpired()) {
            return self::STATUS_EXPIRED;
        }

        return self::STATUS_ACTIVE;
    }

    /**
     * Generate a brand-new join link: a cryptographically-random 32-byte
     * token (64 hex characters), valid for LIFETIME_HOURS from now (using
     * the application's configured timezone via Carbon::now()). Any
     * previously active link is revoked first, so at most one link is ever
     * usable at a time. Only the SHA-256 hash is stored; the raw token is
     * returned here once and must be shown to the admin immediately — it
     * cannot be recovered afterwards.
     *
     * @return array{0: self, 1: string} [$link, $rawToken]
     */
    public static function generate(int $createdBy): array
    {
        static::query()
            ->whereNull('revoked_at')
            ->where('expires_at', '>', Carbon::now())
            ->update(['revoked_at' => Carbon::now()]);

        $rawToken = bin2hex(random_bytes(32));

        $link = static::create([
            'token_hash' => hash('sha256', $rawToken),
            'expires_at' => Carbon::now()->addHours(self::LIFETIME_HOURS),
            'created_by' => $createdBy,
        ]);

        return [$link, $rawToken];
    }

    /**
     * Look up a link by its raw (unhashed) token. Returns null for a
     * malformed token, a token with no matching row, or expired/revoked
     * links are still returned here (callers decide the correct HTTP
     * status — 410 vs 404 — based on isActive()); this method only answers
     * "does a row exist for this token", using a timing-safe comparison on
     * top of the (already exact) database lookup.
     */
    public static function findByRawToken(?string $rawToken): ?self
    {
        if (! is_string($rawToken) || ! preg_match('/^[0-9a-f]{64}$/', $rawToken)) {
            return null;
        }

        $hash = hash('sha256', $rawToken);

        $link = static::query()->where('token_hash', $hash)->first();

        if (! $link || ! hash_equals($link->token_hash, $hash)) {
            return null;
        }

        return $link;
    }

    /**
     * The single link that should currently be offered to new team
     * members (may be expired/revoked — the admin UI still needs to show
     * its status), or null if none has ever been created.
     */
    public static function latest(): ?self
    {
        return static::query()->latest('created_at')->first();
    }
}
