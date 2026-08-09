@extends('layouts.app')

@section('title', __('app.collect_progress_title'))

@section('content')
    @if ($errors->any())
        <div class="collect-error-banner">
            @foreach ($errors->all() as $message)
                <p>{{ $message }}</p>
            @endforeach
        </div>
    @endif

    @if (session('status') === 'draft-created')
        <p class="form-success">{{ __('app.collect_flash_draft_created') }}</p>
    @elseif (session('status') === 'draft-updated')
        <p class="form-success">{{ __('app.collect_flash_draft_updated') }}</p>
    @elseif (session('status') === 'cancelled')
        <p class="form-success">{{ __('app.collect_flash_cancelled') }}</p>
    @elseif (session('status') === 'collection-started')
        <p class="form-success">{{ __('app.collect_flash_collection_started') }}</p>
    @elseif (session('status') === 'quality-report-regenerated')
        <p class="form-success">{{ __('app.quality_report_regenerated_flash') }}</p>
    @elseif (session('status') === 'release-build-started')
        <p class="form-success">{{ __('app.release_build_started_flash') }}</p>
    @elseif (session('status') === 'analysis-run-started')
        <p class="form-success">{{ __('app.dataset_analysis_started_flash') }}</p>
    @elseif (session('status') === 'analysis-run-cancelled')
        <p class="form-success">{{ __('app.dataset_analysis_cancelled_flash') }}</p>
    @elseif (session('status') === 'analysis-run-retried')
        <p class="form-success">{{ __('app.dataset_analysis_retried_flash') }}</p>
    @elseif (session('status') === 'analysis-run-resumed')
        <p class="form-success">{{ __('app.dataset_analysis_resumed_flash') }}</p>
    @elseif (session('status') === 'analysis-release-build-started')
        <p class="form-success">{{ __('app.analysis_release_build_started_flash') }}</p>
    @endif

    @if ($dataset->status === 'draft')
        <div class="page-head">
            <div>
                <h2>{{ __('app.collect_draft_title') }}</h2>
                <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
            </div>
            <span class="status-badge" data-status="draft">{{ __('app.status_draft') }}</span>
        </div>

        <div class="placeholder-card active-collection-card">
            <div class="active-collection-row">
                <span>{{ __('app.collect_target_label') }}</span>
                <span>{{ (int) $dataset->target_count }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_created_at_label') }}</span>
                <span>{{ optional($dataset->created_at)->format('Y-m-d H:i') }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_start_mode_label') }}</span>
                <span>{{ __('app.collect_start_mode_'.$dataset->start_mode) }}</span>
            </div>
            @if ($dataset->start_mode === 'custom' && $dataset->requested_start_block !== null)
                <div class="active-collection-row">
                    <span>{{ __('app.collect_custom_block_label') }}</span>
                    <span>{{ $dataset->requested_start_block }}</span>
                </div>
            @elseif ($startBlockPreview !== null)
                <div class="active-collection-row">
                    <span>{{ __('app.collect_expected_start_block_label') }}</span>
                    <span>{{ $startBlockPreview }}</span>
                </div>
            @endif

            <div class="draft-detail-actions">
                <a href="{{ route('collect.edit', $dataset) }}" class="btn-secondary">{{ __('app.collect_edit_button') }}</a>

                <form method="POST" action="{{ route('collect.destroy', $dataset) }}"
                      data-confirm="{{ __('app.collect_delete_confirm') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn-danger">{{ __('app.collect_delete_button') }}</button>
                </form>

                <form method="POST" action="{{ route('collect.start', $dataset) }}">
                    @csrf
                    <button type="submit" class="btn-primary">{{ __('app.collect_form_submit') }}</button>
                </form>

                @include('partials.dataset-delete-form', ['dataset' => $dataset])
            </div>
        </div>

        <script>
            document.addEventListener('submit', function (event) {
                var form = event.target;
                if (form.matches('form[data-confirm]')) {
                    if (!window.confirm(form.getAttribute('data-confirm'))) {
                        event.preventDefault();
                    }
                }
            });
        </script>

    @elseif ($dataset->status === 'collecting' && is_null($dataset->started_at))
        {{--
            A "collecting" row with no started_at was never actually started
            by a real run — RunCollectorJob always sets both together (see
            Dataset::scopeGenuinelyActive() and docs/PROGRESS_LOG.md entry
            #35). This is a stale/leftover row, not a live process, so it
            gets a simple static card instead of the live-polling UI below
            (which would otherwise poll forever against a run that will
            never update).
        --}}
        <div class="page-head">
            <div>
                <h2>{{ __('app.collect_progress_title') }}</h2>
                <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
            </div>
            <span class="status-badge" data-status="collecting">{{ __('app.status_collecting') }}</span>
        </div>

        <div class="placeholder-card active-collection-card">
            <p class="page-description">{{ __('app.dataset_orphaned_notice') }}</p>

            <div class="active-collection-row">
                <span>{{ __('app.collect_target_label') }}</span>
                <span>{{ (int) $dataset->target_count }}</span>
            </div>

            @include('partials.dataset-delete-form', ['dataset' => $dataset])
        </div>

    @elseif (in_array($dataset->status, ['queued', 'collecting']))
        <div class="progress-page"
             data-status-url="{{ route('collect.status', $dataset) }}"
             data-progress-template="{{ __('app.collect_progress_of') }}"
             data-never-updated="{{ __('app.collect_last_update_never') }}"
             data-status-label-queued="{{ __('app.status_queued') }}"
             data-status-label-collecting="{{ __('app.status_collecting') }}"
             data-status-label-completed="{{ __('app.status_completed') }}"
             data-status-label-failed="{{ __('app.status_failed') }}"
             data-status-label-cancelled="{{ __('app.status_cancelled') }}"
             data-error-generic="{{ __('app.collect_error_generic') }}">

            <div class="page-head">
                <div>
                    <h2>{{ __('app.collect_progress_title') }}</h2>
                    <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
                </div>
                <span id="progressStatusBadge" class="status-badge" data-status="{{ $dataset->status }}">
                    {{ __('app.status_'.$dataset->status) }}
                </span>
            </div>

            <div class="progress-card">
                <div class="progress-bar-head">
                    <span class="progress-bar-title">{{ __('app.nav_collect') }}</span>
                    <span id="progressPercentLabel" class="progress-percent-label">0%</span>
                </div>
                <div class="progress-bar-track">
                    <div id="progressBarFill" class="progress-bar-fill" style="width: 0%"></div>
                </div>
                <p id="progressOfLabel" class="progress-of-label">&nbsp;</p>

                <div id="progressErrorBanner" class="collect-error-banner" hidden></div>

                <div id="progressResultsAction" class="progress-results-action" hidden>
                    <a href="{{ route('results.index') }}" class="btn-primary">{{ __('app.collect_view_results_button') }}</a>
                </div>

                @if ($dataset->status === 'queued')
                    <form method="POST" action="{{ route('collect.cancel', $dataset) }}" class="progress-cancel-action">
                        @csrf
                        <button type="submit" class="btn-danger">{{ __('app.collect_cancel_button') }}</button>
                    </form>
                @endif
            </div>

            <div class="progress-stats-grid">
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_target_label') }}</span>
                    <span id="statTarget" class="stat-value">{{ (int) $dataset->target_count }}</span>
                </div>
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_collected_label') }}</span>
                    <span id="statCollected" class="stat-value">{{ (int) $dataset->contracts_count }}</span>
                </div>
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_accepted_label') }}</span>
                    <span id="statAccepted" class="stat-value">{{ (int) $dataset->accepted_count }}</span>
                </div>
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_rejected_label') }}</span>
                    <span id="statRejected" class="stat-value">{{ (int) $dataset->rejected_count }}</span>
                </div>
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_duplicate_label') }}</span>
                    <span id="statDuplicate" class="stat-value">{{ (int) $dataset->duplicate_count }}</span>
                </div>
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_current_block_label') }}</span>
                    <span id="statCurrentBlock" class="stat-value">{{ $dataset->current_block ?? '—' }}</span>
                </div>
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_blocks_scanned_label') }}</span>
                    <span id="statBlocksScanned" class="stat-value">{{ (int) $dataset->blocks_scanned }}</span>
                </div>
                <div class="progress-stat">
                    <span class="stat-label">{{ __('app.collect_last_update_label') }}</span>
                    <span id="statLastUpdate" class="stat-value stat-value-small">
                        {{ optional($dataset->updated_at)->format('Y-m-d H:i:s') ?? __('app.collect_last_update_never') }}
                    </span>
                </div>
            </div>
        </div>

        <script>
            (function () {
                var root = document.querySelector('.progress-page');
                if (!root) {
                    return;
                }

                var statusUrl = root.dataset.statusUrl;
                var progressTemplate = root.dataset.progressTemplate || '{collected} / {target}';
                var neverUpdated = root.dataset.neverUpdated || '';
                var errorGeneric = root.dataset.errorGeneric || '';
                var statusLabels = {
                    queued: root.dataset.statusLabelQueued,
                    collecting: root.dataset.statusLabelCollecting,
                    completed: root.dataset.statusLabelCompleted,
                    failed: root.dataset.statusLabelFailed,
                    cancelled: root.dataset.statusLabelCancelled
                };

                var badge = document.getElementById('progressStatusBadge');
                var percentLabel = document.getElementById('progressPercentLabel');
                var barFill = document.getElementById('progressBarFill');
                var ofLabel = document.getElementById('progressOfLabel');
                var errorBanner = document.getElementById('progressErrorBanner');
                var resultsAction = document.getElementById('progressResultsAction');

                var statTarget = document.getElementById('statTarget');
                var statCollected = document.getElementById('statCollected');
                var statAccepted = document.getElementById('statAccepted');
                var statRejected = document.getElementById('statRejected');
                var statDuplicate = document.getElementById('statDuplicate');
                var statCurrentBlock = document.getElementById('statCurrentBlock');
                var statBlocksScanned = document.getElementById('statBlocksScanned');
                var statLastUpdate = document.getElementById('statLastUpdate');

                var pollTimer = null;

                function formatDate(iso) {
                    if (!iso) {
                        return neverUpdated;
                    }
                    var date = new Date(iso);
                    if (isNaN(date.getTime())) {
                        return neverUpdated;
                    }
                    function pad(n) { return n < 10 ? '0' + n : '' + n; }
                    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
                        + ' ' + pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds());
                }

                function render(data) {
                    var percent = Math.max(0, Math.min(100, parseInt(data.percent, 10) || 0));

                    if (badge) {
                        badge.textContent = statusLabels[data.status] || data.status;
                        badge.dataset.status = data.status;
                    }

                    if (percentLabel) percentLabel.textContent = percent + '%';
                    if (barFill) barFill.style.width = percent + '%';
                    if (ofLabel) {
                        ofLabel.textContent = progressTemplate
                            .replace('{collected}', data.contracts_count)
                            .replace('{target}', data.target_count);
                    }

                    if (statTarget) statTarget.textContent = data.target_count;
                    if (statCollected) statCollected.textContent = data.contracts_count;
                    if (statAccepted) statAccepted.textContent = data.accepted_count;
                    if (statRejected) statRejected.textContent = data.rejected_count;
                    if (statDuplicate) statDuplicate.textContent = data.duplicate_count;
                    if (statCurrentBlock) statCurrentBlock.textContent = data.current_block === null || data.current_block === undefined ? '—' : data.current_block;
                    if (statBlocksScanned) statBlocksScanned.textContent = data.blocks_scanned;
                    if (statLastUpdate) statLastUpdate.textContent = formatDate(data.updated_at);

                    if (data.status === 'failed') {
                        if (errorBanner) {
                            errorBanner.hidden = false;
                            errorBanner.textContent = errorGeneric;
                        }
                    } else if (errorBanner) {
                        errorBanner.hidden = true;
                    }

                    if (data.status === 'completed') {
                        if (resultsAction) resultsAction.hidden = false;
                    } else if (resultsAction) {
                        resultsAction.hidden = true;
                    }

                    if (['completed', 'failed', 'cancelled'].indexOf(data.status) !== -1) {
                        if (pollTimer) {
                            clearInterval(pollTimer);
                            pollTimer = null;
                        }
                        // The dataset moved to a terminal state while this
                        // page was open (e.g. it finished, or was cancelled
                        // from another tab) — reload once to show the
                        // correct static view for that state.
                        window.location.reload();
                    }
                }

                function poll() {
                    fetch(statusUrl, { headers: { Accept: 'application/json' } })
                        .then(function (response) { return response.json(); })
                        .then(render)
                        .catch(function () { /* silent: keep last known state, try again next tick */ });
                }

                poll();
                pollTimer = setInterval(poll, 3000);
            })();
        </script>

    @elseif ($dataset->status === 'completed')
        <div class="page-head">
            <div>
                <h2>{{ __('app.collect_progress_title') }}</h2>
                <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
            </div>
            <span class="status-badge" data-status="completed">{{ __('app.status_completed') }}</span>
        </div>

        <div class="placeholder-card active-collection-card">
            <div class="active-collection-row">
                <span>{{ __('app.collect_target_label') }}</span>
                <span>{{ (int) $dataset->target_count }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_collected_label') }}</span>
                <span>{{ (int) $dataset->contracts_count }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_accepted_label') }}</span>
                <span>{{ (int) $dataset->accepted_count }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_duplicate_label') }}</span>
                <span>{{ (int) $dataset->duplicate_count }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_completed_at_label') }}</span>
                <span>{{ optional($dataset->completed_at)->format('Y-m-d H:i:s') ?? '—' }}</span>
            </div>

            <a href="{{ route('results.index') }}" class="btn-primary">{{ __('app.collect_view_results_button') }}</a>

            @include('partials.dataset-delete-form', ['dataset' => $dataset])
        </div>

        @include('partials.quality-report-section', ['dataset' => $dataset, 'qualityReport' => $qualityReport])

        @include('partials.dataset-documentation-section', ['dataset' => $dataset])

        @include('partials.dataset-releases-section', ['dataset' => $dataset])

        @include('partials.dataset-analysis-section', ['dataset' => $dataset])

        @include('partials.analysis-releases-section', ['dataset' => $dataset])

    @elseif ($dataset->status === 'failed')
        <div class="page-head">
            <div>
                <h2>{{ __('app.collect_progress_title') }}</h2>
                <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
            </div>
            <span class="status-badge" data-status="failed">{{ __('app.status_failed') }}</span>
        </div>

        <div class="placeholder-card active-collection-card">
            <h3>{{ __('app.collect_failure_reason_title') }}</h3>
            <div class="collect-error-banner">{{ $dataset->failure_message ?: __('app.collect_error_generic') }}</div>

            <div class="active-collection-row">
                <span>{{ __('app.collect_target_label') }}</span>
                <span>{{ (int) $dataset->target_count }}</span>
            </div>
            <div class="active-collection-row">
                <span>{{ __('app.collect_failed_at_label') }}</span>
                <span>{{ optional($dataset->failed_at)->format('Y-m-d H:i:s') ?? '—' }}</span>
            </div>

            <form method="POST" action="{{ route('collect.start', $dataset) }}">
                @csrf
                <button type="submit" class="btn-primary">{{ __('app.collect_retry_button') }}</button>
            </form>

            @include('partials.dataset-delete-form', ['dataset' => $dataset])
        </div>

    @elseif ($dataset->status === 'cancelled')
        <div class="page-head">
            <div>
                <h2>{{ __('app.collect_progress_title') }}</h2>
                <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
            </div>
            <span class="status-badge" data-status="cancelled">{{ __('app.status_cancelled') }}</span>
        </div>

        <div class="placeholder-card active-collection-card">
            <p class="page-description">{{ __('app.collect_cancelled_notice') }}</p>

            <div class="active-collection-row">
                <span>{{ __('app.collect_target_label') }}</span>
                <span>{{ (int) $dataset->target_count }}</span>
            </div>

            <form method="POST" action="{{ route('collect.start', $dataset) }}">
                @csrf
                <button type="submit" class="btn-primary">{{ __('app.collect_retry_button') }}</button>
            </form>

            @include('partials.dataset-delete-form', ['dataset' => $dataset])
        </div>

    @else
        {{--
            Fallback for any status value outside the current lifecycle
            enum (e.g. the legacy invalid "pending" value some old rows
            still carry — see docs/AUDIT_REPORT_2026-07-31.md). Previously
            this fell through every @elseif above and rendered an
            almost-blank page; it now at least shows the record's identity
            and, if it qualifies, a permanent-delete option.
        --}}
        <div class="page-head">
            <div>
                <h2>{{ __('app.collect_progress_title') }}</h2>
                <p class="page-description">{{ $dataset->name }} &middot; #{{ $dataset->id }}</p>
            </div>
            <span class="status-badge">{{ $dataset->status }}</span>
        </div>

        <div class="placeholder-card active-collection-card">
            <div class="active-collection-row">
                <span>{{ __('app.collect_target_label') }}</span>
                <span>{{ (int) $dataset->target_count }}</span>
            </div>

            @include('partials.dataset-delete-form', ['dataset' => $dataset])
        </div>
    @endif
@endsection
