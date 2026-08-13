@extends('layouts.app')

@section('title', __('app.contract_analysis_title'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.contract_analysis_title') }}</h2>
            <p class="page-description">
                <a href="{{ route('contracts.show', $contract) }}">&larr; {{ __('app.contract_analysis_back') }}</a>
            </p>
        </div>
    </div>

    @if ($errors->any())
        <p class="form-error">{{ $errors->first('analysis') }}</p>
    @endif

    <div class="summary-card">
        <h3>{{ __('app.contract_analysis_section_contract') }}</h3>
        <ul class="summary-list">
            <li>
                <span>{{ __('app.col_contract_name') }}</span>
                <span>{{ $contract->contract_name ?: '—' }}</span>
            </li>
            <li>
                <span>{{ __('app.col_contract_address') }}</span>
                <span class="cell-address">{{ $contract->address }}</span>
            </li>
            <li>
                <span>{{ __('app.contract_analysis_field_network') }}</span>
                <span>{{ $contract->network ?: '—' }}</span>
            </li>
            <li>
                <span>{{ __('app.contract_analysis_field_dataset') }}</span>
                <span>
                    <a href="{{ route('collect.show', $contract->dataset) }}">{{ $contract->dataset->name }} (#{{ $contract->dataset->id }})</a>
                </span>
            </li>
            <li>
                <span>{{ __('app.contract_analysis_field_verification') }}</span>
                <span>{{ $contract->verification_status ?: '—' }}</span>
            </li>
        </ul>
    </div>

    <div class="summary-card">
        <h3>{{ __('app.contract_analysis_section_tool') }}</h3>

        @if ($tools->isEmpty())
            <p class="contract-empty-note">{{ __('app.dataset_analysis_no_enabled_tools') }}</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.contract_analysis_col_tool') }}</th>
                        <th>{{ __('app.contract_analysis_col_version') }}</th>
                        <th>{{ __('app.contract_analysis_col_status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($tools as $tool)
                        @php
                            $isReady = $tool->is_enabled && $tool->last_checked_status === \App\Models\AnalysisTool::STATUS_AVAILABLE;
                        @endphp
                        <tr>
                            <td>{{ $tool->name }}</td>
                            <td>{{ $tool->last_checked_version ?: '—' }}</td>
                            <td>
                                <span class="status-badge" data-status="{{ $isReady ? 'available' : 'missing' }}">
                                    {{ $isReady ? __('app.contract_analysis_tool_ready') : __('app.contract_analysis_tool_not_ready') }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <p>
            {{ __('app.contract_analysis_worker_status_label') }}:
            <span class="status-badge" data-status="{{ $workerStatus }}">{{ $workerStatus }}</span>
        </p>

        @if ($workerStatus !== 'healthy')
            <p class="verify-report-notice">{{ __('app.contract_analysis_worker_warning') }}</p>
        @endif
    </div>

    <div class="summary-card">
        @if ($activeRun)
            <p class="verify-report-notice">{{ __('app.contract_analysis_active_run_notice') }}</p>
            <a href="{{ route('analysis-runs.show', $activeRun) }}" class="btn-secondary">
                {{ __('app.contract_analysis_view_active_run') }}
            </a>
        @elseif (! $eligibility['eligible'])
            <p class="verify-report-notice">
                {{ __('app.contract_analysis_ineligible_'.$eligibility['reason']) }}
            </p>
            @if ($latestRun)
                <a href="{{ route('analysis-runs.show', $latestRun) }}" class="btn-secondary">
                    {{ __('app.contract_analysis_view_latest_run') }}
                </a>
            @endif
        @else
            <form method="POST" action="{{ route('admin.contract-analysis.store', $contract) }}">
                @csrf
                <input type="hidden" name="tool_key" value="{{ $eligibility['tool']->key }}">
                <button type="submit" class="btn-primary" data-submit-once>
                    {{ __('app.contract_analysis_start_button') }}
                </button>
            </form>
            @if ($latestRun)
                <p>
                    <a href="{{ route('analysis-runs.show', $latestRun) }}">
                        {{ __('app.contract_analysis_view_latest_run') }}
                    </a>
                </p>
            @endif
        @endif
    </div>

    <script>
        // Prevents a repeated double submission client-side only — the
        // authoritative guard is server-side (App\Services\Analysis\
        // AnalysisRunService::assertNoActiveRun()), not this script.
        document.querySelectorAll('[data-submit-once]').forEach(function (button) {
            button.closest('form')?.addEventListener('submit', function () {
                button.disabled = true;
            });
        });
    </script>

@endsection
