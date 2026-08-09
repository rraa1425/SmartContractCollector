<?php

namespace App\Http\Controllers;

use App\Exceptions\DatasetReleaseException;
use App\Jobs\BuildDatasetReleaseJob;
use App\Models\Dataset;
use App\Models\DatasetRelease;
use App\Services\DatasetReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Creating/building a release and retrying a failed one are admin-only
 * (see the `admin` middleware group in routes/web.php); downloading an
 * already-`released` package is available at the same access level as
 * /export (no auth required) — see App\Services\DatasetReleaseService for
 * the actual build logic, which this Controller never duplicates.
 */
class DatasetReleaseController extends Controller
{
    public function __construct(private readonly DatasetReleaseService $releases)
    {
    }

    /**
     * Creates a draft release row and immediately dispatches the build job
     * — a single admin action covers both "إنشاء إصدار" and "بناء
     * الإصدار" from the request (see docs/PROGRESS_LOG.md). A genuinely
     * failed release gets its own separate retry() action below.
     */
    public function store(Request $request, Dataset $dataset): RedirectResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'release_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        try {
            $release = $this->releases->createDraft($dataset, $validated['version'], $validated['release_notes'] ?? null, $request->user());
        } catch (DatasetReleaseException $exception) {
            return redirect()->route('collect.show', $dataset)->withErrors(['release' => $exception->getMessage()]);
        }

        BuildDatasetReleaseJob::dispatch($release->id);

        return redirect()->route('collect.show', $dataset)->with('status', 'release-build-started');
    }

    public function retry(DatasetRelease $release): RedirectResponse
    {
        if ($release->status !== DatasetRelease::STATUS_FAILED) {
            return redirect()->route('collect.show', $release->dataset)
                ->withErrors(['release' => __('app.dataset_release_error_not_retryable')]);
        }

        BuildDatasetReleaseJob::dispatch($release->id);

        return redirect()->route('collect.show', $release->dataset)->with('status', 'release-build-started');
    }

    public function download(DatasetRelease $release): BinaryFileResponse
    {
        abort_unless($release->status === DatasetRelease::STATUS_RELEASED, 404);

        $path = $this->releases->packagePath($release);

        abort_if($path === null || ! is_file($path), 404);

        return response()->download($path, sprintf('dataset_%d_v%s.zip', $release->dataset_id, $release->version));
    }
}
