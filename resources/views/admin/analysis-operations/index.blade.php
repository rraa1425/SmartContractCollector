@extends('layouts.app')

@section('title', __('app.analysis_operations_title'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_operations_title') }}</h2>
            <p class="page-description">{{ __('app.analysis_operations_description') }}</p>
        </div>
    </div>

    @include('admin.analysis-operations.partials.tabs', ['activeTab' => 'new'])

    @if ($errors->any())
        <div class="collect-error-banner">{{ $errors->first('analysis') }}</div>
    @endif

    @if ($summary)
        <div class="summary-card">
            <h3>{{ __('app.analysis_operations_summary_title') }}</h3>
            <ul class="summary-list">
                <li>
                    <span>{{ __('app.analysis_operations_summary_scope') }}</span>
                    <span>{{ __('app.analysis_operations_scope_'.($summary['scope'] ?? 'missing_only')) }}</span>
                </li>
                <li>
                    <span>{{ __('app.analysis_operations_summary_selected') }}</span>
                    <span>{{ $summary['contracts_selected'] }}</span>
                </li>
                <li>
                    <span>{{ __('app.analysis_operations_summary_tools') }}</span>
                    <span>{{ implode('، ', $summary['tools_selected']) }}</span>
                </li>
                <li>
                    <span>{{ __('app.analysis_operations_summary_queued') }}</span>
                    <span>{{ $summary['queued'] }}</span>
                </li>
                <li>
                    <span>{{ __('app.analysis_operations_summary_skipped') }}</span>
                    <span>{{ $summary['skipped'] }}</span>
                </li>
                <li>
                    <span>{{ __('app.analysis_operations_summary_rejected') }}</span>
                    <span>{{ $summary['rejected'] }}</span>
                </li>
                @if (($summary['dropped_contract_ids'] ?? 0) > 0 || ($summary['dropped_tool_ids'] ?? 0) > 0)
                    <li>
                        <span>{{ __('app.analysis_operations_summary_dropped') }}</span>
                        <span>{{ $summary['dropped_contract_ids'] + $summary['dropped_tool_ids'] }}</span>
                    </li>
                @endif
            </ul>

            @if (! empty($summary['created_run_ids']))
                <p class="form-label-note">{{ __('app.analysis_operations_summary_runs_title') }}</p>
                <p class="analysis-action-group">
                    @foreach (array_slice($summary['created_run_ids'], 0, 15) as $runId)
                        <a href="{{ route('analysis-runs.show', $runId) }}" class="btn-secondary">#{{ $runId }}</a>
                    @endforeach
                    @if (count($summary['created_run_ids']) > 15)
                        <span class="cell-muted">{{ __('app.analysis_operations_summary_more', ['count' => count($summary['created_run_ids']) - 15]) }}</span>
                    @endif
                </p>
            @endif

            @if (! empty($summary['batch_id']))
                <p>
                    <a href="{{ route('admin.analysis-operations.batches.show', $summary['batch_id']) }}" class="btn-secondary">
                        {{ __('app.analysis_operations_summary_view_batch') }}
                    </a>
                </p>
            @endif
        </div>
    @endif

    {{-- ==================== Dataset table (always visible — never an
    empty canvas before a Dataset is picked) ==================== --}}
    @if (! $hasAnyDataset)
        <div class="empty-state">
            <h4>{{ __('app.analysis_operations_empty_no_datasets_title') }}</h4>
            <p>{{ __('app.analysis_operations_empty_no_datasets_description') }}</p>
            @if (Route::has('collect.index'))
                <a href="{{ route('collect.index') }}" class="btn-primary">{{ __('app.analysis_operations_empty_no_datasets_button') }}</a>
            @endif
        </div>
    @else
        <div class="table-card" id="analysisOperationsDatasetTable">
            <h3>{{ __('app.analysis_operations_dataset_table_title') }}</h3>

            <form method="GET" action="{{ route('admin.analysis-operations.index') }}" class="results-filter-form" id="datasetFilterForm">
                @if ($selectedDataset)
                    <input type="hidden" name="dataset_id" value="{{ $selectedDataset->id }}">
                @endif
                <div class="results-filter-row results-filter-row-search">
                    <div class="form-field results-search-field">
                        <label for="dataset-search">{{ __('app.analysis_operations_dataset_search_label') }}</label>
                        <input type="text" id="dataset-search" name="dataset_search" value="{{ $datasetSearch }}"
                               placeholder="{{ __('app.analysis_operations_dataset_search_placeholder') }}">
                    </div>
                    <div class="results-filter-actions">
                        <button type="submit" class="btn-primary">{{ __('app.analysis_operations_filter_apply') }}</button>
                        <a href="{{ route('admin.analysis-operations.index', $selectedDataset ? ['dataset_id' => $selectedDataset->id] : []) }}" class="btn-secondary">
                            {{ __('app.analysis_operations_filter_clear') }}
                        </a>
                    </div>
                </div>

                <div class="filter-pill-row" role="tablist">
                    @foreach (['all', 'completed', 'running', 'partially_completed', 'failed', 'not_started'] as $statusOption)
                        @php
                            $pillParams = array_filter([
                                'dataset_search' => $datasetSearch ?: null,
                                'dataset_status' => $statusOption === 'all' ? null : $statusOption,
                                'dataset_id' => $selectedDataset?->id,
                            ]);
                        @endphp
                        <a href="{{ route('admin.analysis-operations.index', $pillParams) }}"
                           class="filter-pill @if($datasetStatusFilter === $statusOption) is-active @endif">
                            {{ __('app.analysis_operations_dataset_status_filter_'.$statusOption) }}
                        </a>
                    @endforeach
                </div>
            </form>

            <div class="table-scroll">
                <table class="results-table">
                    <thead>
                        <tr>
                            <th>{{ __('app.analysis_operations_col_dataset') }}</th>
                            <th>{{ __('app.analysis_operations_col_network') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_category') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_ready') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_completed') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_partial') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_active') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_failed') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_not_started') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_progress') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_status') }}</th>
                            <th>{{ __('app.analysis_operations_col_dataset_action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($datasets as $dataset)
                            @php
                                $datasetSummaryRow = $datasetSummaries[$dataset->id] ?? null;
                            @endphp
                            <tr @if($selectedDataset && $selectedDataset->id === $dataset->id) class="is-selected-row" @endif>
                                <td>
                                    <strong>{{ $dataset->name }}</strong>
                                    <div class="cell-muted">#{{ $dataset->id }}</div>
                                </td>
                                <td>{{ $dataset->network ?: '—' }}</td>
                                <td>{{ $dataset->quality_status ?: '—' }}</td>
                                <td>{{ $datasetSummaryRow['total_ready_contracts'] ?? 0 }}</td>
                                <td>{{ $datasetSummaryRow['completed_contracts'] ?? 0 }}</td>
                                <td>{{ $datasetSummaryRow['partially_completed_contracts'] ?? 0 }}</td>
                                <td>{{ ($datasetSummaryRow['running_contracts'] ?? 0) + ($datasetSummaryRow['queued_contracts'] ?? 0) }}</td>
                                <td>{{ $datasetSummaryRow['failed_contracts'] ?? 0 }}</td>
                                <td>{{ $datasetSummaryRow['not_started_contracts'] ?? 0 }}</td>
                                <td>
                                    <div class="dashboard-progress">
                                        <div class="progress-bar-track-batch">
                                            <div class="progress-bar-fill-batch" style="width: {{ $datasetSummaryRow['percent'] ?? 0 }}%;"></div>
                                        </div>
                                        <span class="cell-muted">{{ $datasetSummaryRow['percent'] ?? 0 }}%</span>
                                    </div>
                                </td>
                                <td>
                                    <span class="status-badge" data-analysis-status="{{ $datasetSummaryRow['status'] ?? 'not_started' }}">
                                        {{ __('app.analysis_operations_dataset_status_'.($datasetSummaryRow['status'] ?? 'not_started')) }}
                                    </span>
                                </td>
                                <td>
                                    <a href="{{ route('admin.analysis-operations.index', array_filter([
                                        'dataset_id' => $dataset->id,
                                        'dataset_search' => $datasetSearch ?: null,
                                        'dataset_status' => $datasetStatusFilter === 'all' ? null : $datasetStatusFilter,
                                    ])) }}#analysisOperationsDetail" class="btn-secondary">
                                        {{ __('app.analysis_operations_open_dataset_button') }}
                                    </a>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="12">
                                    <div class="empty-state">
                                        <h4>{{ __('app.analysis_operations_empty_filtered_title') }}</h4>
                                        <p>{{ __('app.analysis_operations_empty_filtered_description') }}</p>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{ $datasets->links() }}
        </div>
    @endif

    {{-- ==================== Opened-dataset detail section ==================== --}}
    @if ($selectedDataset && $detail)
        <div class="summary-card" id="analysisOperationsDetail">
            <div class="page-head">
                <div>
                    <h3>{{ $selectedDataset->name }} — #{{ $selectedDataset->id }}</h3>
                    <p class="page-description">
                        {{ __('app.analysis_operations_detail_network') }}: {{ $selectedDataset->network ?: '—' }}
                        &middot;
                        {{ __('app.analysis_operations_detail_category') }}: {{ $selectedDataset->quality_status ?: '—' }}
                        &middot;
                        {{ __('app.analysis_operations_detail_total_contracts') }}: {{ (int) $selectedDataset->contracts_count }}
                    </p>
                </div>
                <div>
                    <span class="status-badge" data-analysis-status="{{ $detail['summary']['status'] }}">
                        {{ __('app.analysis_operations_dataset_status_'.$detail['summary']['status']) }}
                    </span>
                    <a href="{{ route('admin.analysis-operations.index', array_filter([
                        'dataset_search' => $datasetSearch ?: null,
                        'dataset_status' => $datasetStatusFilter === 'all' ? null : $datasetStatusFilter,
                    ])) }}" class="btn-secondary">
                        {{ __('app.analysis_operations_close_detail_button') }}
                    </a>
                    <a href="{{ route('admin.analysis-operations.index', array_filter([
                        'dataset_id' => $selectedDataset->id,
                        'dataset_search' => $datasetSearch ?: null,
                        'dataset_status' => $datasetStatusFilter === 'all' ? null : $datasetStatusFilter,
                        'contract_search' => $detail['contractSearch'] ?: null,
                        'contract_status' => $detail['contractStatusFilter'] === 'all' ? null : $detail['contractStatusFilter'],
                    ])) }}#analysisOperationsDetail" class="btn-secondary">
                        {{ __('app.analysis_operations_refresh_button') }}
                    </a>
                </div>
            </div>

            {{-- ==================== Live "تقدم تحليل العقود" card — the
            current operation (this Dataset's own most recent
            App\Models\AnalysisBatch, resolved server-side in
            AnalysisOperationsController::buildDatasetDetail()). Polls
            App\Http\Controllers\Admin\AnalysisOperationsController::
            progress() every 3s only while queued/running — see the script
            just below this block. Never shown before any analysis has
            ever run for this Dataset (no batch yet exists). ==================== --}}
            <div id="analysisProgressPanel"
                 data-progress-url="{{ route('admin.analysis-operations.progress', ['dataset_id' => $selectedDataset->id]) }}"
                 data-initial-active="{{ $detail['progress'] && in_array($detail['progress']['status'], ['queued', 'running'], true) ? '1' : '0' }}"
                 data-of-template="{{ __('app.analysis_operations_progress_of') }}"
                 data-never-updated="{{ __('app.analysis_operations_progress_never_updated') }}"
                 data-no-tool="{{ __('app.analysis_operations_progress_no_current_tool') }}"
                 data-warning-stale="{{ __('app.analysis_operations_progress_warning_stale') }}"
                 data-status-label-queued="{{ __('app.analysis_operations_progress_status_queued') }}"
                 data-status-label-running="{{ __('app.analysis_operations_progress_status_running') }}"
                 data-status-label-completed="{{ __('app.analysis_operations_progress_status_completed') }}"
                 data-status-label-partially-completed="{{ __('app.analysis_operations_progress_status_partially_completed') }}"
                 data-status-label-failed="{{ __('app.analysis_operations_progress_status_failed') }}">

                @if ($detail['progress'] === null)
                    <div class="progress-card">
                        <p class="cell-muted">{{ __('app.analysis_operations_progress_not_started_notice') }}</p>
                    </div>
                @else
                    @php
                        $progress = $detail['progress'];
                    @endphp
                    <div class="progress-card">
                        <div class="progress-bar-head">
                            <span class="progress-bar-title">{{ __('app.analysis_operations_progress_title') }}</span>
                            <span id="analysisProgressPercentLabel" class="progress-percent-label">{{ $progress['percent'] }}%</span>
                        </div>
                        <div class="progress-bar-track">
                            <div id="analysisProgressBarFill" class="progress-bar-fill" style="width: {{ $progress['percent'] }}%"></div>
                        </div>
                        <p id="analysisProgressOfLabel" class="progress-of-label">
                            {{ str_replace(['{processed}', '{total}'], [$progress['processed'], $progress['total']], __('app.analysis_operations_progress_of')) }}
                        </p>

                        <p>
                            <span id="analysisProgressStatusBadge" class="status-badge" data-analysis-status="{{ $progress['status'] }}">
                                {{ __('app.analysis_operations_progress_status_'.$progress['status']) }}
                            </span>
                        </p>

                        <div id="analysisProgressWarning" class="collect-error-banner" hidden></div>

                        <div class="progress-cancel-action">
                            <button type="button" id="analysisProgressRefreshButton" class="btn-secondary">
                                {{ __('app.analysis_operations_progress_refresh_button') }}
                            </button>
                        </div>
                    </div>

                    <div class="progress-stats-grid">
                        <div class="progress-stat">
                            <span class="stat-label">{{ __('app.analysis_operations_progress_stat_completed') }}</span>
                            <span id="analysisProgressStatCompleted" class="stat-value">{{ $progress['completed'] }}</span>
                        </div>
                        <div class="progress-stat">
                            <span class="stat-label">{{ __('app.analysis_operations_progress_stat_queued') }}</span>
                            <span id="analysisProgressStatQueued" class="stat-value">{{ $progress['queued'] }}</span>
                        </div>
                        <div class="progress-stat">
                            <span class="stat-label">{{ __('app.analysis_operations_progress_stat_running') }}</span>
                            <span id="analysisProgressStatRunning" class="stat-value">{{ $progress['running'] }}</span>
                        </div>
                        <div class="progress-stat">
                            <span class="stat-label">{{ __('app.analysis_operations_progress_stat_failed') }}</span>
                            <span id="analysisProgressStatFailed" class="stat-value">{{ $progress['failed'] }}</span>
                        </div>
                        <div class="progress-stat">
                            <span class="stat-label">{{ __('app.analysis_operations_progress_stat_remaining') }}</span>
                            <span id="analysisProgressStatRemaining" class="stat-value">{{ $progress['remaining'] }}</span>
                        </div>
                        <div class="progress-stat">
                            <span class="stat-label">{{ __('app.analysis_operations_progress_stat_current_tool') }}</span>
                            <span id="analysisProgressStatTool" class="stat-value stat-value-small">{{ $progress['current_tool'] ?? __('app.analysis_operations_progress_no_current_tool') }}</span>
                        </div>
                        <div class="progress-stat">
                            <span class="stat-label">{{ __('app.analysis_operations_progress_stat_last_update') }}</span>
                            <span id="analysisProgressStatUpdated" class="stat-value stat-value-small">{{ $progress['updated_at'] ?? __('app.analysis_operations_progress_never_updated') }}</span>
                        </div>
                    </div>
                @endif
            </div>

            <script>
                (function () {
                    var panel = document.getElementById('analysisProgressPanel');
                    if (!panel) {
                        return;
                    }

                    var refreshButton = document.getElementById('analysisProgressRefreshButton');

                    // Compact "لم يبدأ التحليل" state (no batch yet) — no
                    // ids to poll against, no script needed at all.
                    if (!document.getElementById('analysisProgressPercentLabel')) {
                        return;
                    }

                    var progressUrl = panel.dataset.progressUrl;
                    var ofTemplate = panel.dataset.ofTemplate || '{processed} / {total}';
                    var neverUpdated = panel.dataset.neverUpdated || '';
                    var noTool = panel.dataset.noTool || '—';
                    var warningStale = panel.dataset.warningStale || '';
                    var statusLabels = {
                        queued: panel.dataset.statusLabelQueued,
                        running: panel.dataset.statusLabelRunning,
                        completed: panel.dataset.statusLabelCompleted,
                        partially_completed: panel.dataset.statusLabelPartiallyCompleted,
                        failed: panel.dataset.statusLabelFailed
                    };

                    var percentLabel = document.getElementById('analysisProgressPercentLabel');
                    var barFill = document.getElementById('analysisProgressBarFill');
                    var ofLabel = document.getElementById('analysisProgressOfLabel');
                    var statusBadge = document.getElementById('analysisProgressStatusBadge');
                    var warningBanner = document.getElementById('analysisProgressWarning');
                    var statCompleted = document.getElementById('analysisProgressStatCompleted');
                    var statQueued = document.getElementById('analysisProgressStatQueued');
                    var statRunning = document.getElementById('analysisProgressStatRunning');
                    var statFailed = document.getElementById('analysisProgressStatFailed');
                    var statRemaining = document.getElementById('analysisProgressStatRemaining');
                    var statTool = document.getElementById('analysisProgressStatTool');
                    var statUpdated = document.getElementById('analysisProgressStatUpdated');

                    var active = panel.dataset.initialActive === '1';
                    var pollTimer = null;
                    var inFlight = false;
                    var consecutiveFailures = 0;

                    function render(data) {
                        var percent = Math.max(0, Math.min(100, parseInt(data.percent, 10) || 0));

                        if (percentLabel) percentLabel.textContent = percent + '%';
                        if (barFill) barFill.style.width = percent + '%';
                        if (ofLabel) {
                            ofLabel.textContent = ofTemplate
                                .replace('{processed}', data.processed)
                                .replace('{total}', data.total);
                        }
                        if (statusBadge) {
                            statusBadge.textContent = statusLabels[data.status] || data.status;
                            statusBadge.dataset.analysisStatus = data.status;
                        }
                        if (statCompleted) statCompleted.textContent = data.completed;
                        if (statQueued) statQueued.textContent = data.queued;
                        if (statRunning) statRunning.textContent = data.running;
                        if (statFailed) statFailed.textContent = data.failed;
                        if (statRemaining) statRemaining.textContent = data.remaining;
                        if (statTool) statTool.textContent = data.current_tool || noTool;
                        if (statUpdated) statUpdated.textContent = data.updated_at || neverUpdated;

                        consecutiveFailures = 0;
                        if (warningBanner) warningBanner.hidden = true;

                        var wasActive = active;
                        active = !!data.active;

                        if (wasActive && !active) {
                            // The operation just reached a terminal state
                            // while this page was open — one final update
                            // already happened above; now stop polling and
                            // refresh the Dataset summary counts + contract
                            // table once via a normal reload, exactly like
                            // /collect's own progress page does. Never
                            // reloads if the card *started* terminal (see
                            // the early-return above driven by
                            // data-initial-active).
                            stopPolling();
                            window.location.reload();

                            return;
                        }

                        if (!active) {
                            stopPolling();
                        }
                    }

                    function poll() {
                        if (inFlight || document.hidden) {
                            return;
                        }

                        inFlight = true;

                        fetch(progressUrl, { headers: { Accept: 'application/json' } })
                            .then(function (response) {
                                if (!response.ok) {
                                    throw new Error('bad status');
                                }

                                return response.json();
                            })
                            .then(function (data) {
                                inFlight = false;
                                render(data);
                            })
                            .catch(function () {
                                inFlight = false;
                                consecutiveFailures++;

                                if (consecutiveFailures >= 3) {
                                    // Quietly retain the last known values —
                                    // stop the aggressive 3s loop, but the
                                    // manual button below keeps working.
                                    stopPolling();

                                    if (warningBanner) {
                                        warningBanner.hidden = false;
                                        warningBanner.textContent = warningStale;
                                    }
                                }
                            });
                    }

                    function startPolling() {
                        if (pollTimer) {
                            return;
                        }

                        pollTimer = setInterval(poll, 3000);
                    }

                    function stopPolling() {
                        if (pollTimer) {
                            clearInterval(pollTimer);
                            pollTimer = null;
                        }
                    }

                    document.addEventListener('visibilitychange', function () {
                        if (document.hidden) {
                            stopPolling();
                        } else if (active) {
                            poll();
                            startPolling();
                        }
                    });

                    if (refreshButton) {
                        refreshButton.addEventListener('click', function () {
                            consecutiveFailures = 0;
                            poll();

                            if (active) {
                                startPolling();
                            }
                        });
                    }

                    if (active) {
                        startPolling();
                    }
                })();
            </script>

            <div class="progress-bar-track-batch">
                <div class="progress-bar-fill-batch" style="width: {{ $detail['summary']['percent'] }}%;"></div>
            </div>
            <p class="cell-muted">{{ __('app.analysis_operations_detail_progress_label', ['percent' => $detail['summary']['percent']]) }}</p>

            <div class="stats-grid">
                <div class="stat-card">
                    <span class="stat-label">{{ __('app.analysis_operations_card_completed') }}</span>
                    <span class="stat-value">{{ $detail['summary']['completed_contracts'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('app.analysis_operations_card_partial') }}</span>
                    <span class="stat-value">{{ $detail['summary']['partially_completed_contracts'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('app.analysis_operations_card_queued') }}</span>
                    <span class="stat-value">{{ $detail['summary']['queued_contracts'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('app.analysis_operations_card_running') }}</span>
                    <span class="stat-value">{{ $detail['summary']['running_contracts'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('app.analysis_operations_card_failed') }}</span>
                    <span class="stat-value">{{ $detail['summary']['failed_contracts'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">{{ __('app.analysis_operations_card_not_started') }}</span>
                    <span class="stat-value">{{ $detail['summary']['not_started_contracts'] }}</span>
                </div>
            </div>

            @if ($detail['summary']['total_ready_contracts'] === 0)
                <div class="empty-state">
                    <p>{{ __('app.analysis_operations_no_eligible_notice') }}</p>
                </div>
            @else
                <form method="POST" action="{{ route('admin.analysis-operations.store') }}" id="analysisOperationsForm">
                    @csrf
                    <input type="hidden" name="dataset_id" value="{{ $selectedDataset->id }}">
                    <input type="hidden" name="select_all_eligible" id="selectAllEligibleFlag" value="0">
                    <input type="hidden" name="confirm_redo_all" id="confirmRedoAllFlag" value="0">

                    <div class="summary-card">
                        <h3>{{ __('app.analysis_operations_tools_title') }}</h3>

                        @if ($detail['tools']->isEmpty())
                            <p class="contract-empty-note">{{ __('app.analysis_operations_no_tools_notice') }}</p>
                        @else
                            <fieldset>
                                @foreach ($detail['tools'] as $tool)
                                    @php
                                        $reason = $detail['toolUnavailableReasons'][$tool->id] ?? null;
                                    @endphp
                                    <label class="@if($reason) is-disabled-option @endif">
                                        <input type="checkbox" name="tool_ids[]" value="{{ $tool->id }}"
                                               @checked(! $reason) @disabled($reason)>
                                        {{ $tool->name }}
                                        @if ($reason)
                                            <span class="cell-muted">
                                                — {{ __('app.analysis_operations_tool_unavailable_'.$reason) }}
                                            </span>
                                        @endif
                                    </label>
                                @endforeach
                            </fieldset>
                        @endif
                    </div>

                    <div class="summary-card">
                        <h3>{{ __('app.analysis_operations_scope_title') }}</h3>
                        <fieldset id="analysisOperationsScopeFieldset">
                            <label>
                                <input type="radio" name="scope" value="missing_only" checked>
                                {{ __('app.analysis_operations_scope_missing_only') }}
                                <span class="cell-muted">{{ __('app.analysis_operations_scope_missing_only_hint') }}</span>
                            </label>
                            <label>
                                <input type="radio" name="scope" value="retry_failed">
                                {{ __('app.analysis_operations_scope_retry_failed') }}
                                <span class="cell-muted">{{ __('app.analysis_operations_scope_retry_failed_hint') }}</span>
                            </label>
                            <label>
                                <input type="radio" name="scope" value="selected">
                                {{ __('app.analysis_operations_scope_selected') }}
                                <span class="cell-muted">{{ __('app.analysis_operations_scope_selected_hint') }}</span>
                            </label>
                            <label>
                                <input type="radio" name="scope" value="redo_all">
                                {{ __('app.analysis_operations_scope_redo_all') }}
                                <span class="cell-muted">{{ __('app.analysis_operations_scope_redo_all_hint') }}</span>
                            </label>
                        </fieldset>

                        <label id="analysisOperationsSkipCompletedRow">
                            <input type="hidden" name="skip_completed" value="0">
                            <input type="checkbox" name="skip_completed" value="1" checked>
                            {{ __('app.analysis_operations_skip_completed_label') }}
                        </label>

                        <label id="analysisOperationsConfirmRedoAllRow" hidden>
                            <input type="checkbox" id="confirmRedoAllCheckbox">
                            {{ __('app.analysis_operations_confirm_redo_all_label') }}
                        </label>
                    </div>

                    <div class="table-card">
                        <h3>{{ __('app.analysis_operations_contracts_title') }}</h3>

                        <div class="filter-pill-row" role="tablist">
                            @foreach (['all', 'completed', 'partially_completed', 'running', 'queued', 'failed', 'not_started'] as $cStatus)
                                @php
                                    $cPillParams = array_filter([
                                        'dataset_id' => $selectedDataset->id,
                                        'dataset_search' => $datasetSearch ?: null,
                                        'dataset_status' => $datasetStatusFilter === 'all' ? null : $datasetStatusFilter,
                                        'contract_search' => $detail['contractSearch'] ?: null,
                                        'contract_status' => $cStatus === 'all' ? null : $cStatus,
                                    ]);
                                @endphp
                                <a href="{{ route('admin.analysis-operations.index', $cPillParams) }}#analysisOperationsDetail"
                                   class="filter-pill @if($detail['contractStatusFilter'] === $cStatus) is-active @endif">
                                    {{ __('app.analysis_operations_contract_status_filter_'.$cStatus) }}
                                </a>
                            @endforeach
                        </div>

                        <div class="merge-action-bar-row">
                            <input type="text" name="contract_search_display" id="contractSearchDisplay" value="{{ $detail['contractSearch'] }}"
                                   placeholder="{{ __('app.analysis_operations_contract_search_placeholder') }}" form="contractSearchForm">
                            <button type="button" class="btn-secondary" id="selectPageButton">{{ __('app.analysis_operations_select_page_button') }}</button>
                            <button type="button" class="btn-secondary" id="deselectPageButton">{{ __('app.analysis_operations_deselect_page_button') }}</button>
                            <button type="button" class="btn-secondary" id="selectAllEligibleButton"
                                    data-url="{{ route('admin.analysis-operations.eligible-contract-ids', ['dataset_id' => $selectedDataset->id]) }}">
                                {{ __('app.analysis_operations_select_all_eligible_button') }}
                            </button>
                            <span>{{ __('app.analysis_operations_selected_count_label') }}: <strong id="analysisOperationsSelectedCount">0</strong></span>
                        </div>

                        <div class="table-scroll">
                            <table class="results-table">
                                <thead>
                                    <tr>
                                        <th></th>
                                        <th>{{ __('app.analysis_operations_col_contract') }}</th>
                                        <th>{{ __('app.analysis_operations_col_address') }}</th>
                                        <th>{{ __('app.analysis_operations_col_contract_status') }}</th>
                                        <th>{{ __('app.analysis_operations_col_contract_completed') }}</th>
                                        <th>{{ __('app.analysis_operations_col_contract_remaining') }}</th>
                                        <th>{{ __('app.analysis_operations_col_contract_failed') }}</th>
                                        <th>{{ __('app.analysis_operations_col_contract_running_tool') }}</th>
                                        <th>{{ __('app.analysis_operations_col_history') }}</th>
                                        <th>{{ __('app.analysis_operations_col_run_action') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($detail['contracts'] as $contract)
                                        @php
                                            $state = $detail['contractStates'][$contract->id] ?? null;
                                            $addr = (string) $contract->address;
                                            $shortAddr = strlen($addr) > 14 ? substr($addr, 0, 8).'…'.substr($addr, -6) : $addr;
                                            $remaining = $state ? max(0, $state['required_count'] - $state['succeeded_count']) : 0;
                                        @endphp
                                        <tr>
                                            <td>
                                                <input type="checkbox" class="analysis-operations-checkbox" name="contract_ids[]" value="{{ $contract->id }}">
                                            </td>
                                            <td>{{ $contract->contract_name ?: '—' }}</td>
                                            <td class="cell-address" title="{{ $addr }}">{{ $shortAddr }}</td>
                                            <td>
                                                <span class="status-badge" data-analysis-status="{{ $state['status'] ?? 'not_started' }}">
                                                    {{ __('app.analysis_operations_contract_status_'.($state['status'] ?? 'not_started')) }}
                                                </span>
                                            </td>
                                            <td>{{ $state['succeeded_count'] ?? 0 }}/{{ $state['required_count'] ?? 0 }}</td>
                                            <td>{{ $remaining }}</td>
                                            <td>{{ $state['failed_count'] ?? 0 }}</td>
                                            <td>{{ $state['running_tool_name'] ?? '—' }}</td>
                                            <td>
                                                <a href="{{ route('contracts.show', $contract) }}">{{ __('app.analysis_operations_action_view_contract') }}</a>
                                            </td>
                                            <td>
                                                @if (($state['status'] ?? null) === 'completed')
                                                    <a href="{{ route('contract-analysis-reports.show', $contract) }}" class="btn-secondary">
                                                        {{ __('app.contract_action_view_result') }}
                                                    </a>
                                                @elseif (($state['status'] ?? null) === 'running' && ! empty($state['running_run_id']))
                                                    <a href="{{ route('analysis-runs.show', $state['running_run_id']) }}" class="btn-secondary">
                                                        {{ __('app.analysis_operations_action_view_status') }}
                                                    </a>
                                                @elseif (($state['status'] ?? null) === 'failed')
                                                    <form method="POST" action="{{ route('admin.analysis-operations.store') }}" class="analysis-operations-row-form">
                                                        @csrf
                                                        <input type="hidden" name="dataset_id" value="{{ $selectedDataset->id }}">
                                                        <input type="hidden" name="scope" value="retry_failed">
                                                        <input type="hidden" name="contract_ids[]" value="{{ $contract->id }}">
                                                        @foreach ($detail['requiredToolIds'] as $requiredToolId)
                                                            <input type="hidden" name="tool_ids[]" value="{{ $requiredToolId }}">
                                                        @endforeach
                                                        <button type="submit" class="btn-secondary">{{ __('app.analysis_operations_action_retry') }}</button>
                                                    </form>
                                                @else
                                                    <form method="POST" action="{{ route('admin.analysis-operations.store') }}" class="analysis-operations-row-form">
                                                        @csrf
                                                        <input type="hidden" name="dataset_id" value="{{ $selectedDataset->id }}">
                                                        <input type="hidden" name="scope" value="missing_only">
                                                        <input type="hidden" name="contract_ids[]" value="{{ $contract->id }}">
                                                        @foreach ($detail['requiredToolIds'] as $requiredToolId)
                                                            <input type="hidden" name="tool_ids[]" value="{{ $requiredToolId }}">
                                                        @endforeach
                                                        <button type="submit" class="btn-secondary" @if(empty($detail['requiredToolIds'])) disabled @endif>
                                                            {{ __('app.analysis_operations_action_resume') }}
                                                        </button>
                                                    </form>
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="10">
                                                <div class="empty-state">
                                                    <h4>{{ __('app.analysis_operations_empty_filtered_title') }}</h4>
                                                    <p>{{ __('app.analysis_operations_empty_filtered_description') }}</p>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        {{ $detail['contracts']->links() }}
                    </div>

                    <button type="submit" class="btn-primary" id="analysisOperationsSubmit" data-submit-once
                            @if ($detail['tools']->isEmpty()) disabled @endif>
                        {{ __('app.analysis_operations_start_button') }}
                    </button>
                </form>

                <form method="GET" action="{{ route('admin.analysis-operations.index') }}" id="contractSearchForm">
                    <input type="hidden" name="dataset_id" value="{{ $selectedDataset->id }}">
                    @if ($datasetSearch !== '')
                        <input type="hidden" name="dataset_search" value="{{ $datasetSearch }}">
                    @endif
                    @if ($datasetStatusFilter !== 'all')
                        <input type="hidden" name="dataset_status" value="{{ $datasetStatusFilter }}">
                    @endif
                    @if ($detail['contractStatusFilter'] !== 'all')
                        <input type="hidden" name="contract_status" value="{{ $detail['contractStatusFilter'] }}">
                    @endif
                    <input type="hidden" name="contract_search" id="contractSearchHidden" value="{{ $detail['contractSearch'] }}">
                </form>
            @endif
        </div>
    @endif

    <script>
        (function () {
            // ---- Contract search mini-form: mirrors the hidden field on
            // submit so the visible input (which must live inside the
            // action form's own markup for layout reasons) actually
            // drives the separate GET search form. ----
            var searchDisplay = document.getElementById('contractSearchDisplay');
            var searchHidden = document.getElementById('contractSearchHidden');
            var searchForm = document.getElementById('contractSearchForm');
            if (searchDisplay && searchHidden && searchForm) {
                searchForm.addEventListener('submit', function () {
                    searchHidden.value = searchDisplay.value;
                });
                searchDisplay.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        searchHidden.value = searchDisplay.value;
                        searchForm.submit();
                    }
                });
            }

            // ---- Redo-all confirmation gate ----
            var scopeFieldset = document.getElementById('analysisOperationsScopeFieldset');
            var skipCompletedRow = document.getElementById('analysisOperationsSkipCompletedRow');
            var confirmRow = document.getElementById('analysisOperationsConfirmRedoAllRow');
            var confirmCheckbox = document.getElementById('confirmRedoAllCheckbox');
            var confirmFlag = document.getElementById('confirmRedoAllFlag');

            function onScopeChange() {
                var scopeInputs = scopeFieldset ? scopeFieldset.querySelectorAll('input[name="scope"]') : [];
                var scope = 'missing_only';
                Array.prototype.forEach.call(scopeInputs, function (input) {
                    if (input.checked) scope = input.value;
                });

                if (skipCompletedRow) skipCompletedRow.hidden = scope !== 'selected';
                if (confirmRow) confirmRow.hidden = scope !== 'redo_all';
                if (confirmFlag) confirmFlag.value = (scope === 'redo_all' && confirmCheckbox && confirmCheckbox.checked) ? '1' : '0';
            }

            if (scopeFieldset) {
                Array.prototype.forEach.call(scopeFieldset.querySelectorAll('input[name="scope"]'), function (input) {
                    input.addEventListener('change', onScopeChange);
                });
            }
            if (confirmCheckbox) {
                confirmCheckbox.addEventListener('change', function () {
                    if (confirmFlag) confirmFlag.value = confirmCheckbox.checked ? '1' : '0';
                });
            }
            onScopeChange();

            // ---- Contract selection form (unchanged behavior from before
            // this dashboard rework — checkbox counting, select page,
            // select all eligible, submit guard). ----
            var form = document.getElementById('analysisOperationsForm');
            if (!form) {
                return;
            }

            var checkboxes = Array.prototype.slice.call(document.querySelectorAll('.analysis-operations-checkbox'));
            var selectedCountEl = document.getElementById('analysisOperationsSelectedCount');
            var selectPageButton = document.getElementById('selectPageButton');
            var deselectPageButton = document.getElementById('deselectPageButton');
            var selectAllEligibleButton = document.getElementById('selectAllEligibleButton');
            var selectAllFlag = document.getElementById('selectAllEligibleFlag');
            var submitButton = document.getElementById('analysisOperationsSubmit');
            var noSelectionMessage = @json(__('app.analysis_operations_error_no_selection'));
            var confirmRedoAllMessage = @json(__('app.analysis_operations_confirm_redo_all_dialog'));

            function updateCount() {
                var selected = checkboxes.filter(function (cb) { return cb.checked; });
                if (selectedCountEl) selectedCountEl.textContent = selected.length;
            }

            checkboxes.forEach(function (cb) {
                cb.addEventListener('change', function () {
                    selectAllFlag.value = '0';
                    updateCount();
                });
            });

            if (selectPageButton) {
                selectPageButton.addEventListener('click', function () {
                    selectAllFlag.value = '0';
                    checkboxes.forEach(function (cb) { cb.checked = true; });
                    updateCount();
                });
            }

            if (deselectPageButton) {
                deselectPageButton.addEventListener('click', function () {
                    selectAllFlag.value = '0';
                    checkboxes.forEach(function (cb) { cb.checked = false; });
                    updateCount();
                });
            }

            function selectAllEligible() {
                if (!selectAllEligibleButton) return;
                var url = selectAllEligibleButton.getAttribute('data-url');

                selectAllEligibleButton.disabled = true;

                fetch(url, { headers: { Accept: 'application/json' } })
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        var idsOnThisPage = (data.contract_ids || []).map(String);
                        checkboxes.forEach(function (cb) {
                            cb.checked = idsOnThisPage.indexOf(cb.value) !== -1;
                        });
                        selectAllFlag.value = '1';
                        if (selectedCountEl) selectedCountEl.textContent = data.total_eligible;
                    })
                    .finally(function () {
                        selectAllEligibleButton.disabled = false;
                    });
            }

            if (selectAllEligibleButton) {
                selectAllEligibleButton.addEventListener('click', selectAllEligible);
            }

            form.addEventListener('submit', function (event) {
                var scopeInputs = scopeFieldset ? scopeFieldset.querySelectorAll('input[name="scope"]') : [];
                var scope = 'missing_only';
                Array.prototype.forEach.call(scopeInputs, function (input) {
                    if (input.checked) scope = input.value;
                });

                var needsSelection = scope === 'selected' || scope === 'redo_all';
                var anyChecked = checkboxes.some(function (cb) { return cb.checked; });

                if (needsSelection && selectAllFlag.value !== '1' && !anyChecked) {
                    event.preventDefault();
                    window.alert(noSelectionMessage);

                    return;
                }

                if (scope === 'redo_all') {
                    if (!confirmCheckbox || !confirmCheckbox.checked) {
                        event.preventDefault();
                        window.alert(confirmRedoAllMessage);

                        return;
                    }

                    if (!window.confirm(confirmRedoAllMessage)) {
                        event.preventDefault();

                        return;
                    }
                }

                if (submitButton && !submitButton.disabled) {
                    submitButton.disabled = true;
                }
            });

            updateCount();
        })();
    </script>

@endsection
