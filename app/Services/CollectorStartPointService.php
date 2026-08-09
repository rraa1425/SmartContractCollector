<?php

namespace App\Services;

use App\Exceptions\InvalidStartPointException;
use App\Models\Dataset;
use App\Models\NetworkStartPoint;

/**
 * Resolves the block a NEW dataset's collection run should actually start
 * scanning from, for exactly one of the three modes a user can choose at
 * draft-creation time:
 *
 *   - continue: resume from the last genuinely-scanned block of any
 *     previous dataset on the same network (minus one — scanning is
 *     descending). Falls back to the network's original starting point if
 *     no valid previous dataset exists; never fails outright.
 *   - restart: always the network's original starting point
 *     (initial_start_block) — never a freshly-fetched latest block.
 *   - custom: the user's own block number, validated against the real
 *     current chain tip.
 *
 * Only ever called once per dataset, by CollectorController::start(), and
 * only for a dataset's first-ever start (resolved_start_block still null).
 * A retry of the same dataset resumes from that dataset's own state.json
 * instead — see App\Jobs\RunCollectorJob — and never calls this again.
 */
class CollectorStartPointService
{
    public function __construct(private readonly CollectorService $collector)
    {
    }

    /**
     * @return array{start_mode: string, requested_start_block: ?int, resolved_start_block: int}
     *
     * @throws InvalidStartPointException
     */
    public function resolve(string $network, string $mode, ?int $requestedBlock): array
    {
        $resolved = match ($mode) {
            Dataset::START_MODE_RESTART => $this->resolveRestart($network),
            Dataset::START_MODE_CUSTOM => $this->resolveCustom($network, $requestedBlock),
            default => $this->resolveContinue($network),
        };

        return [
            'start_mode' => $mode,
            'requested_start_block' => $mode === Dataset::START_MODE_CUSTOM ? $requestedBlock : null,
            'resolved_start_block' => $resolved,
        ];
    }

    /**
     * A cheap, read-only preview of what resolve() would currently return —
     * used by the draft "show" page to display an expected block number
     * before the user presses Start (never makes a network call, so it is
     * safe to compute on every page view; returns null when nothing is
     * knowable yet without one, e.g. "restart" on a network that has never
     * really started).
     */
    public function preview(string $network, string $mode, ?int $requestedBlock): ?int
    {
        return match ($mode) {
            Dataset::START_MODE_RESTART => $this->existingInitialStartBlock($network),
            Dataset::START_MODE_CUSTOM => ($requestedBlock !== null && $requestedBlock > 0) ? $requestedBlock : null,
            default => $this->lastValidContinuationBlock($network) ?? $this->existingInitialStartBlock($network),
        };
    }

    /**
     * @throws InvalidStartPointException
     */
    private function resolveContinue(string $network): int
    {
        $fromLastRun = $this->lastValidContinuationBlock($network);

        if ($fromLastRun !== null) {
            return $fromLastRun;
        }

        // No valid continuation point anywhere for this network — never
        // fails the operation; falls back to the original starting point
        // (establishing it now if this is genuinely the network's first
        // real run of any kind).
        return $this->initialStartBlock($network);
    }

    /**
     * The last genuinely-scanned block across every dataset on this
     * network, minus one (scanning is descending), or null if no dataset
     * qualifies. A dataset only qualifies when it actually started
     * scanning: started_at is set, current_block is set, and at least one
     * block was scanned — this naturally excludes drafts that never ran,
     * queued datasets that never got picked up, and datasets that failed
     * before scanning a single block.
     */
    private function lastValidContinuationBlock(string $network): ?int
    {
        $last = Dataset::query()
            ->where('network', $network)
            ->whereNotNull('started_at')
            ->whereNotNull('current_block')
            ->where('blocks_scanned', '>', 0)
            ->orderByDesc('updated_at')
            ->first();

        if ($last === null) {
            return null;
        }

        return max(1, (int) $last->current_block - 1);
    }

    /**
     * @throws InvalidStartPointException
     */
    private function resolveRestart(string $network): int
    {
        return $this->initialStartBlock($network);
    }

    /**
     * @throws InvalidStartPointException
     */
    private function resolveCustom(string $network, ?int $requestedBlock): int
    {
        if ($requestedBlock === null || $requestedBlock < 1) {
            throw new InvalidStartPointException(__('app.collect_start_block_invalid'));
        }

        $latest = $this->collector->latestBlockNumber();

        if ($latest === null) {
            throw new InvalidStartPointException(__('app.collect_start_block_verify_failed'));
        }

        if ($requestedBlock > $latest) {
            throw new InvalidStartPointException(__('app.collect_start_block_exceeds_latest'));
        }

        // If this network has never really started before, its first real
        // run — whatever mode it uses — establishes initial_start_block.
        // A no-op if the row already exists (see ensureInitialStartPoint()).
        $this->ensureInitialStartPoint($network, $requestedBlock);

        return $requestedBlock;
    }

    /**
     * The network's original starting point: returns the existing stored
     * value if one exists, otherwise establishes it now from the real
     * current chain tip (this is necessarily the network's first-ever real
     * run, since any later run would already find a row here).
     *
     * @throws InvalidStartPointException
     */
    private function initialStartBlock(string $network): int
    {
        $existing = $this->existingInitialStartBlock($network);

        if ($existing !== null) {
            return $existing;
        }

        $latest = $this->collector->latestBlockNumber();

        if ($latest === null) {
            throw new InvalidStartPointException(__('app.collect_start_block_verify_failed'));
        }

        return $this->ensureInitialStartPoint($network, $latest);
    }

    private function existingInitialStartBlock(string $network): ?int
    {
        $point = NetworkStartPoint::query()->where('network', $network)->first();

        return $point?->initial_start_block;
    }

    /**
     * Persists initial_start_block for a network exactly once. Safe under
     * concurrent first-runs (firstOrCreate + the unique index on `network`
     * from the 2026_08_02_000001 migration) — whichever request wins keeps
     * its value, and every other caller reads that same value back.
     */
    private function ensureInitialStartPoint(string $network, int $block): int
    {
        $point = NetworkStartPoint::query()->firstOrCreate(
            ['network' => $network],
            ['initial_start_block' => $block]
        );

        return (int) $point->initial_start_block;
    }
}
