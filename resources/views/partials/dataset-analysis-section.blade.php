{{--
    "التحليل الأمني" section — admin-only (see the `admin` middleware group
    on the routes this form posts to; App\Services\Analysis\AnalysisRunService
    is the single place that actually creates/dispatches a run). Shown only
    for completed datasets with contracts (see collect/show.blade.php).

    Usage: @include('partials.dataset-analysis-section', ['dataset' => $dataset])
--}}
@php
    $isActiveAdmin = auth()->check() && auth()->user()->isActiveAdmin();
@endphp
@if ($isActiveAdmin)
    @php
        $enabledTools = \App\Models\AnalysisTool::query()->where('is_enabled', true)->orderBy('group_key')->orderBy('name')->get();
        $runs = $dataset->analysisRuns()->with('tool')->latest('id')->get();
    @endphp
    <div class="summary-card" data-dataset-analysis-section>
        <h3>{{ __('app.dataset_analysis_title') }}</h3>

        <h4>{{ __('app.dataset_analysis_start_title') }}</h4>

        @if ($enabledTools->isEmpty())
            <p class="contract-empty-note">{{ __('app.dataset_analysis_no_enabled_tools') }}</p>
        @else
            <form method="POST" action="{{ route('dataset-analysis.store', $dataset) }}" class="release-create-form">
                @csrf
                <fieldset>
                    <legend>{{ __('app.dataset_analysis_tools_label') }}</legend>
                    @foreach ($enabledTools as $tool)
                        <label>
                            <input type="checkbox" name="tool_ids[]" value="{{ $tool->id }}">
                            {{ $tool->name }} ({{ __('app.analysis_tools_group_'.$tool->group_key) }})
                        </label>
                    @endforeach
                </fieldset>
                <label>
                    {{ __('app.dataset_analysis_timeout_label') }}
                    <input type="number" name="timeout_seconds" min="1" max="7200">
                </label>
                <button type="submit" class="btn-primary">{{ __('app.dataset_analysis_start_button') }}</button>
            </form>
        @endif

        @if ($runs->isEmpty())
            <p class="contract-empty-note">{{ __('app.dataset_analysis_no_runs_yet') }}</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.dataset_analysis_col_tool') }}</th>
                        <th>{{ __('app.dataset_analysis_col_status') }}</th>
                        <th>{{ __('app.dataset_analysis_col_progress') }}</th>
                        <th>{{ __('app.dataset_analysis_col_succeeded') }}</th>
                        <th>{{ __('app.dataset_analysis_col_failed') }}</th>
                        <th>{{ __('app.dataset_analysis_col_skipped') }}</th>
                        <th>{{ __('app.dataset_analysis_col_findings') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($runs as $run)
                        <tr data-analysis-run-row data-run-status="{{ $run->status }}">
                            <td>{{ $run->tool->name }}</td>
                            <td><span class="status-badge" data-status="{{ $run->status }}">{{ __('app.dataset_analysis_status_'.$run->status) }}</span></td>
                            <td>{{ $run->contracts_processed }} / {{ $run->contracts_total }}</td>
                            <td>{{ $run->contracts_succeeded }}</td>
                            <td>{{ $run->contracts_failed }}</td>
                            <td>{{ $run->contracts_processed - $run->contracts_succeeded - $run->contracts_failed }}</td>
                            <td>{{ $run->findings_count }}</td>
                            <td>
                                @if (in_array($run->status, ['queued', 'running']))
                                    <form method="POST" action="{{ route('dataset-analysis.cancel', $run) }}">
                                        @csrf
                                        <button type="submit" class="btn-secondary">{{ __('app.dataset_analysis_cancel_button') }}</button>
                                    </form>
                                @endif
                                @if ($run->contracts_failed > 0)
                                    <form method="POST" action="{{ route('dataset-analysis.retry', $run) }}">
                                        @csrf
                                        <button type="submit" class="btn-secondary">{{ __('app.dataset_analysis_retry_button') }}</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endif
