<?php

namespace App\Jobs;

use App\Models\DatasetRelease;
use App\Services\DatasetReleaseService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs App\Services\DatasetReleaseService::build() for one release in the
 * background — the same queue worker already required for
 * App\Jobs\RunCollectorJob (QUEUE_CONNECTION=database in production,
 * `sync` in tests, so this runs inline there — see App\Http\Controllers\
 * DatasetReleaseController). WithoutOverlapping on the release id so a
 * double-submitted "build"/"retry" click can never run two builds for the
 * same release concurrently.
 */
class BuildDatasetReleaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $releaseId)
    {
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping('dataset-release-'.$this->releaseId)];
    }

    public function handle(DatasetReleaseService $releases): void
    {
        $release = DatasetRelease::find($this->releaseId);

        if (! $release) {
            Log::warning('BuildDatasetReleaseJob: release not found', ['release_id' => $this->releaseId]);

            return;
        }

        $releases->build($release);
    }

    /**
     * Ensures a release can never get stuck on "building" forever if the
     * job itself fails at the queue level (e.g. it timed out).
     */
    public function failed(?Throwable $exception): void
    {
        DatasetRelease::where('id', $this->releaseId)
            ->where('status', DatasetRelease::STATUS_BUILDING)
            ->update([
                'status' => DatasetRelease::STATUS_FAILED,
                'failure_message' => __('app.dataset_release_build_failed_message'),
            ]);
    }
}
