@extends('layouts.app')

@section('title', __('app.conflict_queue_title'))

@section('content')
    <div class="conflict-queue-page">
        <div class="page-head conflict-queue-head">
            <div>
                <span class="conflict-queue-eyebrow">{{ __('app.conflict_queue_eyebrow') }}</span>
                <h2>{{ __('app.conflict_queue_title') }}</h2>
                <p class="page-description">{{ __('app.conflict_queue_description') }}</p>
            </div>
            <div class="conflict-queue-head-stat">
                <strong>{{ $summary['total'] }}</strong>
                <span>{{ __('app.conflict_queue_summary_total') }}</span>
            </div>
        </div>

        @if (session('status') === 'conflict-adjudicated')
            <p class="form-success">{{ __('app.conflict_queue_flash_adjudicated') }}</p>
        @endif

        <div class="conflict-queue-summary-grid" data-conflict-queue-summary>
            <div class="conflict-queue-summary-card">
                <span>{{ __('app.conflict_queue_summary_unresolved') }}</span>
                <strong>{{ $summary['unresolved'] }}</strong>
            </div>
            <div class="conflict-queue-summary-card">
                <span>{{ __('app.conflict_queue_summary_unassigned') }}</span>
                <strong>{{ $summary['unassigned'] }}</strong>
            </div>
            <div class="conflict-queue-summary-card">
                <span>{{ __('app.conflict_queue_summary_in_progress') }}</span>
                <strong>{{ $summary['in_progress'] }}</strong>
            </div>
            <div class="conflict-queue-summary-card">
                <span>{{ __('app.conflict_queue_summary_resolved') }}</span>
                <strong>{{ $summary['resolved'] }}</strong>
            </div>
        </div>

        <form method="GET" action="{{ route('conflict-queue.index') }}" class="conflict-queue-filters">
            <label>
                <span>{{ __('app.conflict_queue_filter_status_label') }}</span>
                <select name="status">
                    <option value="">{{ __('app.conflict_queue_filter_status_all') }}</option>
                    @foreach ([\App\Models\ConflictQueueItem::STATUS_OPEN, \App\Models\ConflictQueueItem::STATUS_ASSIGNED, \App\Models\ConflictQueueItem::STATUS_IN_REVIEW, \App\Models\ConflictQueueItem::STATUS_RESOLVED, \App\Models\ConflictQueueItem::STATUS_DEFERRED] as $status)
                        <option value="{{ $status }}" {{ ($filters['status'] ?? '') === $status ? 'selected' : '' }}>
                            {{ __('app.conflict_queue_status_'.$status) }}
                        </option>
                    @endforeach
                </select>
            </label>
            <label>
                <span>{{ __('app.conflict_queue_filter_tier_label') }}</span>
                <select name="tier">
                    <option value="">{{ __('app.conflict_queue_filter_tier_all') }}</option>
                    @foreach ([\App\Models\AgreementRecord::TIER_PARTIAL_AGREEMENT, \App\Models\AgreementRecord::TIER_INTER_GROUP_CONFLICT] as $tier)
                        <option value="{{ $tier }}" {{ ($filters['tier'] ?? '') === $tier ? 'selected' : '' }}>
                            {{ __('app.conflict_queue_tier_'.$tier) }}
                        </option>
                    @endforeach
                </select>
            </label>
            <div class="conflict-queue-filter-actions">
                <button type="submit" class="btn-primary">{{ __('app.conflict_queue_filter_apply') }}</button>
                @if (($filters['status'] ?? '') !== '' || ($filters['tier'] ?? '') !== '')
                    <a href="{{ route('conflict-queue.index') }}" class="btn-secondary">{{ __('app.conflict_queue_filter_reset') }}</a>
                @endif
            </div>
        </form>

        @if ($items->isEmpty())
            <section class="conflict-queue-empty-state">
                <span class="conflict-queue-empty-icon" aria-hidden="true">⇄</span>
                <h3>{{ $summary['total'] === 0 ? __('app.conflict_queue_empty_title') : __('app.conflict_queue_empty_filtered_title') }}</h3>
                <p>{{ $summary['total'] === 0 ? __('app.conflict_queue_empty_description') : __('app.conflict_queue_empty') }}</p>

                @if ($summary['total'] === 0)
                    <ol class="conflict-queue-workflow">
                        <li><span>1</span>{{ __('app.conflict_queue_step_detect') }}</li>
                        <li><span>2</span>{{ __('app.conflict_queue_step_review') }}</li>
                        <li><span>3</span>{{ __('app.conflict_queue_step_decide') }}</li>
                    </ol>
                @else
                    <a href="{{ route('conflict-queue.index') }}" class="btn-secondary">{{ __('app.conflict_queue_filter_reset') }}</a>
                @endif
            </section>
        @else
            <section class="table-card conflict-queue-table-card">
                <div class="conflict-queue-table-head">
                    <div>
                        <h3>{{ __('app.conflict_queue_review_items_title') }}</h3>
                        <p>{{ __('app.conflict_queue_review_items_description') }}</p>
                    </div>
                    <span>{{ __('app.conflict_queue_results_count', ['count' => $items->total()]) }}</span>
                </div>

                <div class="table-scroll">
                    <table class="results-table conflict-queue-table">
                        <thead>
                            <tr>
                                <th>{{ __('app.conflict_queue_col_contract') }}</th>
                                <th>{{ __('app.conflict_queue_col_category') }}</th>
                                <th>{{ __('app.conflict_queue_col_tier') }}</th>
                                <th>{{ __('app.conflict_queue_col_evidence') }}</th>
                                <th>{{ __('app.conflict_queue_col_priority') }}</th>
                                <th>{{ __('app.conflict_queue_col_status') }}</th>
                                <th>{{ __('app.conflict_queue_col_assigned') }}</th>
                                <th>{{ __('app.analysis_results_col_actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                @php $record = $item->agreementRecord; @endphp
                                <tr data-conflict-queue-item>
                                    <td>
                                        <strong class="conflict-queue-contract-name">
                                            {{ $record?->contract?->contract_name ?: $record?->contract?->address ?: '—' }}
                                        </strong>
                                        @if ($record?->contract?->contract_name && $record?->contract?->address)
                                            <small class="conflict-queue-address">{{ $record->contract->address }}</small>
                                        @endif
                                        <small class="conflict-queue-secondary">{{ $record?->dataset?->name ?: '—' }}</small>
                                    </td>
                                    <td>
                                        <strong>{{ strtoupper($record?->taxonomy ?? '') }} {{ $record?->category_code }}</strong>
                                    </td>
                                    <td>
                                        <span class="status-badge" data-status="{{ $record?->agreement_tier }}">{{ __('app.conflict_queue_tier_'.$record?->agreement_tier) }}</span>
                                        <small class="conflict-queue-reason">{{ $item->reason }}</small>
                                    </td>
                                    <td>
                                        <div class="conflict-queue-votes" aria-label="{{ __('app.conflict_queue_col_evidence') }}">
                                            <span data-vote="positive">+ {{ $record?->tools_positive ?? 0 }}</span>
                                            <span data-vote="negative">− {{ $record?->tools_negative ?? 0 }}</span>
                                        </div>
                                        <small class="conflict-queue-secondary">{{ __('app.conflict_queue_tools_completed', ['succeeded' => $record?->tools_succeeded ?? 0, 'expected' => $record?->tools_expected ?? 0]) }}</small>
                                    </td>
                                    <td><strong class="conflict-queue-priority">{{ $item->priority }}</strong></td>
                                    <td>
                                        <span class="status-badge" data-status="{{ $item->status }}">{{ __('app.conflict_queue_status_'.$item->status) }}</span>
                                        <small class="conflict-queue-secondary">{{ $item->updated_at?->diffForHumans() }}</small>
                                    </td>
                                    <td>{{ $item->assignedTo?->name ?? __('app.conflict_queue_assigned_to_none') }}</td>
                                    <td><a href="{{ route('conflict-queue.show', $item) }}" class="btn-secondary">{{ __('app.conflict_queue_review_button') }}</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{ $items->links() }}
            </section>
        @endif

        <p class="conflict-queue-scope-note">{{ __('app.conflict_queue_scope_note') }}</p>
    </div>
@endsection
