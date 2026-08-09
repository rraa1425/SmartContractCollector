{{--
    "الإصدارات التحليلية" section — Phase 2 batch 7's own release type
    (App\Models\AnalysisRelease / App\Services\Analysis\
    AnalysisReleaseService). Deliberately separate from
    partials.dataset-releases-section (Phase 1's own, unrelated package).
    Non-admins only ever see `released` rows; creating/building/retrying is
    admin-only, matching the server-side authorization on the routes
    themselves.

    Usage: @include('partials.analysis-releases-section', ['dataset' => $dataset])
--}}
@php
    $isActiveAdmin = auth()->check() && auth()->user()->isActiveAdmin();
    $visibleAnalysisReleases = $dataset->analysisReleases()
        ->with('releasedByUser')
        ->when(! $isActiveAdmin, fn ($query) => $query->where('status', \App\Models\AnalysisRelease::STATUS_RELEASED))
        ->latest('id')
        ->get();
@endphp
<div class="summary-card" data-analysis-releases-section>
    <h3>{{ __('app.analysis_release_title') }}</h3>
    <p class="page-description">{{ __('app.analysis_release_description') }}</p>

    @if ($visibleAnalysisReleases->isEmpty())
        <p class="contract-empty-note">{{ __('app.analysis_release_empty_note') }}</p>
    @else
        @foreach ($visibleAnalysisReleases as $release)
            <div class="summary-card" data-analysis-release-row data-release-status="{{ $release->status }}">
                <ul class="summary-list">
                    <li><span>{{ __('app.analysis_release_version_label') }}</span><span>{{ $release->version }}</span></li>
                    <li><span>{{ __('app.analysis_release_status_label') }}</span><span>{{ __('app.dataset_release_status_'.$release->status) }}</span></li>
                    <li><span>{{ __('app.analysis_release_taxonomy_version_label') }}</span><span>{{ $release->taxonomy_version }}</span></li>
                    <li><span>{{ __('app.analysis_release_fingerprint_label') }}</span><span class="contract-hash-value">{{ $release->fingerprint_sha256 ?? __('app.dataset_release_not_available') }}</span></li>
                    <li><span>{{ __('app.analysis_release_contracts_count_label') }}</span><span>{{ $release->contracts_count }}</span></li>
                    <li><span>{{ __('app.analysis_release_findings_count_label') }}</span><span>{{ $release->findings_count }}</span></li>
                    <li><span>{{ __('app.analysis_release_labels_count_label') }}</span><span>{{ $release->labels_count }}</span></li>
                    <li><span>{{ __('app.analysis_release_unresolved_conflicts_label') }}</span><span>{{ $release->unresolved_conflicts_count }}</span></li>
                    <li><span>{{ __('app.dataset_release_released_by_label') }}</span><span>{{ $release->releasedByUser?->name ?? __('app.dataset_release_not_available') }}</span></li>
                    <li><span>{{ __('app.dataset_release_released_at_label') }}</span><span>{{ $release->released_at?->format('Y-m-d H:i') ?? __('app.dataset_release_not_available') }}</span></li>
                    <li><span>{{ __('app.dataset_release_package_sha256_label') }}</span><span class="contract-hash-value">{{ $release->package_sha256 ?? __('app.dataset_release_not_available') }}</span></li>
                </ul>

                <div class="contract-download-row">
                    @if ($release->status === \App\Models\AnalysisRelease::STATUS_RELEASED)
                        <a href="{{ route('analysis-releases.download', $release) }}" class="btn-secondary">
                            {{ __('app.dataset_release_download_button') }}
                        </a>
                    @endif

                    @if ($isActiveAdmin && $release->status === \App\Models\AnalysisRelease::STATUS_FAILED)
                        <form method="POST" action="{{ route('analysis-releases.retry', $release) }}">
                            @csrf
                            <button type="submit" class="btn-secondary">{{ __('app.dataset_release_retry_button') }}</button>
                        </form>
                    @endif
                </div>
            </div>
        @endforeach
    @endif

    @if ($isActiveAdmin)
        <h4>{{ __('app.analysis_release_create_title') }}</h4>
        <form method="POST" action="{{ route('analysis-releases.store', $dataset) }}" class="release-create-form">
            @csrf
            <input type="text" name="version" placeholder="{{ __('app.dataset_release_version_placeholder') }}" required>
            <select name="taxonomy">
                <option value="swc">SWC</option>
                <option value="dasp">DASP</option>
            </select>
            <label class="analysis-release-allow-issues">
                <input type="checkbox" name="allow_open_issues" value="1">
                {{ __('app.analysis_release_allow_open_issues_label') }}
            </label>
            <button type="submit" class="btn-primary">{{ __('app.analysis_release_create_button') }}</button>
        </form>
    @endif
</div>
