@extends('layouts.app')

@section('title', __('app.conflict_queue_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.conflict_queue_title') }}</h2>
            <p class="page-description">{{ __('app.conflict_queue_description') }}</p>
        </div>
    </div>

    <div class="placeholder-card">
        <form method="GET" action="{{ route('conflict-queue.index') }}" class="draft-inline-form">
            <label>{{ __('app.conflict_queue_filter_status_label') }}
                <select name="status">
                    <option value="">{{ __('app.conflict_queue_filter_status_all') }}</option>
                    @foreach ([\App\Models\ConflictQueueItem::STATUS_OPEN, \App\Models\ConflictQueueItem::STATUS_ASSIGNED, \App\Models\ConflictQueueItem::STATUS_IN_REVIEW, \App\Models\ConflictQueueItem::STATUS_RESOLVED, \App\Models\ConflictQueueItem::STATUS_DEFERRED] as $status)
                        <option value="{{ $status }}" {{ ($filters['status'] ?? '') === $status ? 'selected' : '' }}>
                            {{ __('app.conflict_queue_status_'.$status) }}
                        </option>
                    @endforeach
                </select>
            </label>
            <label>{{ __('app.conflict_queue_filter_tier_label') }}
                <select name="tier">
                    <option value="">{{ __('app.conflict_queue_filter_tier_all') }}</option>
                    @foreach ([\App\Models\AgreementRecord::TIER_PARTIAL_AGREEMENT, \App\Models\AgreementRecord::TIER_INTER_GROUP_CONFLICT] as $tier)
                        <option value="{{ $tier }}" {{ ($filters['tier'] ?? '') === $tier ? 'selected' : '' }}>
                            {{ __('app.conflict_queue_tier_'.$tier) }}
                        </option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="btn-primary">{{ __('app.conflict_queue_filter_apply') }}</button>
        </form>
    </div>

    @if ($items->isEmpty())
        <p class="contract-empty-note">{{ __('app.conflict_queue_empty') }}</p>
    @else
        <div class="table-card">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.conflict_queue_col_contract') }}</th>
                        <th>{{ __('app.conflict_queue_col_dataset') }}</th>
                        <th>{{ __('app.conflict_queue_col_category') }}</th>
                        <th>{{ __('app.conflict_queue_col_tier') }}</th>
                        <th>{{ __('app.conflict_queue_col_priority') }}</th>
                        <th>{{ __('app.conflict_queue_col_status') }}</th>
                        <th>{{ __('app.conflict_queue_col_assigned') }}</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr>
                            <td>
                                @if ($item->agreementRecord?->contract)
                                    {{ $item->agreementRecord->contract->contract_name ?: $item->agreementRecord->contract->address }}
                                @else
                                    —
                                @endif
                            </td>
                            <td>{{ $item->agreementRecord?->dataset?->name }}</td>
                            <td>{{ strtoupper($item->agreementRecord?->taxonomy ?? '') }} {{ $item->agreementRecord?->category_code }}</td>
                            <td><span class="status-badge" data-status="{{ $item->agreementRecord?->agreement_tier }}">{{ __('app.conflict_queue_tier_'.$item->agreementRecord?->agreement_tier) }}</span></td>
                            <td>{{ $item->priority }}</td>
                            <td><span class="status-badge" data-status="{{ $item->status }}">{{ __('app.conflict_queue_status_'.$item->status) }}</span></td>
                            <td>{{ $item->assignedTo?->name ?? __('app.conflict_queue_assigned_to_none') }}</td>
                            <td><a href="{{ route('conflict-queue.show', $item) }}" class="btn-secondary">{{ __('app.conflict_queue_view_button') }}</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            {{ $items->links() }}
        </div>
    @endif
@endsection
