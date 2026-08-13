@extends('layouts.app')

@section('title', __('app.verify_report_title'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.verify_report_title') }} — {{ $dataset->name }} (#{{ $dataset->id }})</h2>
            <p class="page-description">
                <a href="{{ route('verify.index') }}">&larr; {{ __('app.verify_back_button') }}</a>
            </p>
        </div>
        <span class="status-badge" data-status="{{ $report['status_key'] }}">
            {{ __('app.verify_status_'.$report['status_key']) }}
        </span>
    </div>

    @if ($report['status_key'] === 'report_missing')
        <p class="verify-report-notice">{{ __('app.verify_report_missing_notice') }}</p>
    @endif

    <div class="summary-card">
        <h3>{{ __('app.verify_report_overall_status') }}</h3>
        <ul class="summary-list">
            <li>
                <span>{{ __('app.verify_report_target') }}</span>
                <span>{{ $report['target'] ?? __('app.verify_report_not_available') }}</span>
            </li>
            <li>
                <span>{{ __('app.verify_report_record_count') }}</span>
                <span>{{ $report['record_count'] ?? __('app.verify_report_not_available') }}</span>
            </li>
            <li>
                <span>{{ __('app.verify_report_passed') }}</span>
                <span>
                    @if (is_null($report['passed']))
                        {{ __('app.verify_report_not_available') }}
                    @else
                        {{ $report['passed'] ? __('app.verify_report_yes') : __('app.verify_report_no') }}
                    @endif
                </span>
            </li>
            <li>
                <span>{{ __('app.col_collection_date') }}</span>
                <span>{{ optional($dataset->completed_at)->format('Y-m-d H:i') ?? __('app.verify_report_not_available') }}</span>
            </li>
        </ul>
    </div>

    @if (! empty($report['checks']))
        <div class="summary-card">
            <h3>{{ __('app.verify_checks_title') }}</h3>
            <ul class="summary-list">
                @foreach ($report['checks'] as $key => $passed)
                    <li class="verify-check-row">
                        <span>{{ __('app.verify_check_'.$key) }}</span>
                        <span class="verify-check-icon" data-pass="{{ $passed ? 1 : 0 }}">
                            {{ $passed ? __('app.verify_check_pass') : __('app.verify_check_fail') }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="summary-card">
        <h3>{{ __('app.verify_issues_title') }}</h3>

        @php
            $issueGroups = [
                'verify_issue_duplicate_addresses' => $report['duplicate_contract_addresses'],
                'verify_issue_duplicate_source_hashes' => $report['duplicate_source_hashes'],
                'verify_issue_duplicate_bytecode_hashes' => $report['duplicate_bytecode_hashes'],
                'verify_issue_missing_solidity' => $report['missing_solidity_files'],
                'verify_issue_missing_abi' => $report['missing_or_invalid_abi'],
                'verify_issue_missing_bytecode' => $report['missing_bytecode_files'],
            ];
            $hasAnyIssue = collect($issueGroups)->flatten()->isNotEmpty();
        @endphp

        @if (! $hasAnyIssue)
            <p>{{ __('app.verify_no_issues') }}</p>
        @else
            @foreach ($issueGroups as $labelKey => $items)
                @if (! empty($items))
                    <div class="verify-issue-block">
                        <p class="verify-issue-title">{{ __('app.'.$labelKey) }}</p>
                        <ul class="verify-issue-list">
                            @foreach ($items as $item)
                                <li class="cell-address">{{ $item }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endforeach
        @endif
    </div>

    @if ($isActiveAdminForAnalysis)
        <div class="summary-card">
            @if ($eligibleContractCount > 0)
                <a href="{{ route('admin.analysis-operations.index', ['dataset_id' => $dataset->id, 'select' => 'eligible']) }}" class="btn-primary">
                    {{ __('app.verify_analyze_ready_button') }} ({{ $eligibleContractCount }})
                </a>
            @else
                <span class="btn-secondary" aria-disabled="true" style="pointer-events:none; opacity:.6;">
                    {{ __('app.verify_analyze_ready_button') }}
                </span>
                <p class="form-hint">{{ __('app.verify_analyze_ready_none_notice') }}</p>
            @endif
        </div>
    @endif

    <div class="table-card">
        <h3>{{ __('app.verify_contracts_title') }}</h3>
        <div class="table-scroll">
            <table class="results-table">
                <thead>
                    <tr>
                        <th>{{ __('app.col_contract_name') }}</th>
                        <th>{{ __('app.col_contract_address') }}</th>
                        <th>{{ __('app.col_category') }}</th>
                        <th>{{ __('app.col_network') }}</th>
                        <th>{{ __('app.col_verification_status') }}</th>
                        <th>{{ __('app.col_actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($contracts as $contract)
                        <tr>
                            <td>{{ $contract->contract_name ?: '—' }}</td>
                            <td class="cell-address">{{ $contract->address }}</td>
                            <td>{{ $contract->category ?: '—' }}</td>
                            <td>{{ $contract->network ?: '—' }}</td>
                            <td>{{ $contract->verification_status ?: '—' }}</td>
                            <td class="analysis-tools-actions">
                                <a href="{{ route('contracts.show', $contract) }}" class="btn-secondary">
                                    {{ __('app.logs_action_view') }}
                                </a>
                                @if ($isActiveAdminForAnalysis)
                                    @include('partials.contract-analysis-action', ['contract' => $contract, 'state' => $analysisStates[$contract->id]])
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">
                                <div class="empty-state">
                                    <p>{{ __('app.verify_contracts_empty') }}</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

@endsection
