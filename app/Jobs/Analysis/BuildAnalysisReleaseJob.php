<?php

namespace App\Jobs\Analysis;

use App\Models\AnalysisRelease;
use App\Services\Analysis\AnalysisReleaseService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs App\Services\Analysis\AnalysisReleaseService::build() for one
 * release in the background — mirrors App\Jobs\BuildDatasetReleaseJob
 * exactly (same queue worker, same WithoutOverlapping-by-id safety, same
 * failed() fallback so a release can never get stuck on "building"
 * forever if the job itself fails at the queue level).
 */
class BuildAnalysisReleaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $releaseId, public string $taxonomy = 'swc')
    {
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping('analysis-release-'.$this->releaseId)];
    }

    public function handle(AnalysisReleaseService $releases): void
    {
        $release = AnalysisRelease::find($this->releaseId);

        if (! $release) {
            Log::warning('BuildAnalysisReleaseJob: release not found', ['release_id' => $this->releaseId]);

            return;
        }

        $releases->build($release, $this->taxonomy);
    }

    public function failed(?Throwable $exception): void
    {
        AnalysisRelease::where('id', $this->releaseId)
            ->where('status', AnalysisRelease::STATUS_BUILDING)
            ->update([
                'status' => AnalysisRelease::STATUS_FAILED,
                'failure_message' => __('app.dataset_release_build_failed_message'),
            ]);
    }
}
