@extends('layouts.app')

@section('title', __('app.page_verify_title'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.page_verify_title') }}</h2>
            <p class="page-description">{{ __('app.page_verify_description') }}</p>
        </div>
    </div>

    <div class="stats-grid">
        <div class="stat-card">
            <span class="stat-label">{{ __('app.verify_stat_completed') }}</span>
            <span class="stat-value">{{ $stats['completed_count'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.verify_stat_ready') }}</span>
            <span class="stat-value">{{ $stats['ready_count'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.verify_stat_needs_review') }}</span>
            <span class="stat-value">{{ $stats['needs_review_count'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">{{ __('app.verify_stat_last_verification') }}</span>
            <span class="stat-value" style="font-size: 15px;">
                {{ $stats['last_verification_at'] ?? __('app.summary_value_none') }}
            </span>
        </div>
    </div>

    <div class="table-card">
        <div class="table-scroll">
            <table class="results-table">
                <thead>
                    <tr>
                        <th>{{ __('app.verify_col_id') }}</th>
                        <th>{{ __('app.verify_col_name') }}</th>
                        <th>{{ __('app.verify_col_contracts') }}</th>
                        <th>{{ __('app.verify_col_status') }}</th>
                        <th>{{ __('app.verify_col_completed_at') }}</th>
                        <th>{{ __('app.verify_col_generated_at') }}</th>
                        <th>{{ __('app.verify_col_actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($datasets as $dataset)
                        @php $summary = $summaries[$dataset->id]; @endphp
                        <tr>
                            <td class="cell-muted">#{{ $dataset->id }}</td>
                            <td>{{ $dataset->name }}</td>
                            <td>{{ (int) $dataset->contracts_count }}</td>
                            <td>
                                <span class="status-badge" data-status="{{ $summary['status_key'] }}">
                                    {{ __('app.verify_status_'.$summary['status_key']) }}
                                </span>
                            </td>
                            <td>{{ optional($dataset->completed_at)->format('Y-m-d H:i') ?? '—' }}</td>
                            <td>{{ $summary['generated_at_utc'] ?? '—' }}</td>
                            <td>
                                <a href="{{ route('verify.show', $dataset) }}" class="btn-secondary">
                                    {{ __('app.verify_view_report_button') }}
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                <div class="empty-state">
                                    <h4>{{ __('app.verify_empty_title') }}</h4>
                                    <p>{{ __('app.verify_empty_description') }}</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

@endsection
