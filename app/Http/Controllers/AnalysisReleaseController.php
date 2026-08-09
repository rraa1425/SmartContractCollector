<?php

namespace App\Http\Controllers;

use App\Exceptions\Analysis\AnalysisReleaseException;
use App\Jobs\Analysis\BuildAnalysisReleaseJob;
use App\Models\AnalysisRelease;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Creating/building an analysis release and retrying a failed one are
 * admin-only (see the `admin` middleware group in routes/web.php);
 * downloading an already-`released` package is public, same access level
 * as /dataset-releases/{release}/download — see
 * App\Services\Analysis\AnalysisReleaseService for the actual build logic.
 */
class AnalysisReleaseController extends Controller
{
    public function __construct(private readonly AnalysisReleaseService $releases)
    {
    }

    public function store(Request $request, Dataset $dataset): RedirectResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'taxonomy' => ['nullable', 'string', 'in:swc,dasp'],
            'allow_open_issues' => ['nullable', 'boolean'],
        ]);

        $taxonomy = $validated['taxonomy'] ?? 'swc';

        try {
            $release = $this->releases->createDraft(
                $dataset,
                $validated['version'],
                $taxonomy,
                $request->user(),
                (bool) ($validated['allow_open_issues'] ?? false),
            );
        } catch (AnalysisReleaseException $exception) {
            return redirect()->route('collect.show', $dataset)->withErrors(['analysis_release' => $exception->getMessage()]);
        }

        BuildAnalysisReleaseJob::dispatch($release->id, $taxonomy);

        return redirect()->route('collect.show', $dataset)->with('status', 'analysis-release-build-started');
    }

    public function retry(AnalysisRelease $release): RedirectResponse
    {
        if ($release->status !== AnalysisRelease::STATUS_FAILED) {
            return redirect()->route('collect.show', $release->dataset)
                ->withErrors(['analysis_release' => __('app.analysis_release_error_not_retryable')]);
        }

        BuildAnalysisReleaseJob::dispatch($release->id);

        return redirect()->route('collect.show', $release->dataset)->with('status', 'analysis-release-build-started');
    }

    public function download(AnalysisRelease $release): BinaryFileResponse
    {
        abort_unless($release->status === AnalysisRelease::STATUS_RELEASED, 404);

        $path = $this->releases->packagePath($release);

        abort_if($path === null || ! is_file($path), 404);

        return response()->download($path, sprintf('analysis_%d_v%s.zip', $release->dataset_id, $release->version));
    }
}
