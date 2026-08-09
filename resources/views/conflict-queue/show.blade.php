@extends('layouts.app')

@section('title', __('app.conflict_queue_title'))

@section('content')
    @php
        $record = $item->agreementRecord;
        $currentAdjudication = $item->currentAdjudication();
        $isReopening = $record?->status === \App\Models\AgreementRecord::STATUS_LABELED;
        $user = auth()->user();
        $canManage = $user && $user->canManageAdjudicationWorkflow();
        $canAdjudicate = $user && $user->canAdjudicate();
    @endphp

    <div class="page-head">
        <div>
            <h2>{{ __('app.conflict_queue_title') }}</h2>
            <p class="page-description">
                <a href="{{ route('conflict-queue.index') }}">&larr; {{ __('app.conflict_queue_back_to_list') }}</a>
            </p>
        </div>
    </div>

    @if (session('status') === 'conflict-assigned')
        <p class="form-success">{{ __('app.conflict_queue_flash_assigned') }}</p>
    @elseif (session('status') === 'conflict-adjudicated')
        <p class="form-success">{{ __('app.conflict_queue_flash_adjudicated') }}</p>
    @endif

    @if ($errors->has('adjudication'))
        <div class="collect-error-banner"><p>{{ $errors->first('adjudication') }}</p></div>
    @endif

    <div class="placeholder-card">
        <div class="active-collection-row">
            <span>{{ __('app.conflict_queue_col_contract') }}</span>
            <span>
                @if ($record?->contract)
                    <a href="{{ route('contracts.show', $record->contract) }}">{{ __('app.conflict_queue_view_contract') }}</a>
                    — {{ $record->contract->contract_name ?: $record->contract->address }}
                @else
                    —
                @endif
            </span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.conflict_queue_col_dataset') }}</span>
            <span>{{ $record?->dataset?->name }}</span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.conflict_queue_col_category') }}</span>
            <span>{{ strtoupper($record?->taxonomy ?? '') }} {{ $record?->category_code }}</span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.conflict_queue_col_tier') }}</span>
            <span class="status-badge" data-status="{{ $record?->agreement_tier }}">{{ __('app.conflict_queue_tier_'.$record?->agreement_tier) }}</span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.conflict_queue_col_status') }}</span>
            <span class="status-badge" data-status="{{ $item->status }}">{{ __('app.conflict_queue_status_'.$item->status) }}</span>
        </div>
        <div class="active-collection-row">
            <span>{{ __('app.conflict_queue_col_priority') }}</span>
            <span>{{ $item->priority }}</span>
        </div>
        @if ($item->reason)
            <div class="active-collection-row">
                <span></span>
                <span class="settings-security-note">{{ $item->reason }}</span>
            </div>
        @endif
    </div>

    <div class="table-card">
        <h3>{{ __('app.conflict_queue_tool_findings_title') }}</h3>
        <table>
            <thead>
                <tr>
                    <th>{{ __('app.conflict_queue_col_tool') }}</th>
                    <th>{{ __('app.conflict_queue_col_group') }}</th>
                    <th>{{ __('app.conflict_queue_col_vote') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($voteRows as $row)
                    <tr>
                        <td>{{ $row['tool']?->name ?? '—' }}</td>
                        <td>{{ $row['tool']?->group_key }}</td>
                        <td>
                            @if ($row['vote'] === 'positive')
                                <span class="status-badge" data-status="high">{{ __('app.conflict_queue_vote_positive') }}</span>
                            @elseif ($row['vote'] === 'negative')
                                <span class="status-badge" data-status="low">{{ __('app.conflict_queue_vote_negative') }}</span>
                            @else
                                <span class="status-badge" data-status="{{ $row['vote'] }}">{{ $row['vote'] }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <div class="table-card">
        <h3>{{ __('app.conflict_queue_validation_metrics_title') }}</h3>
        @if ($validationReports->isEmpty())
            <p class="settings-security-note">{{ __('app.conflict_queue_no_validation_metrics') }}</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.conflict_queue_col_tool') }}</th>
                        <th>Precision</th>
                        <th>Recall</th>
                        <th>F1</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($validationReports as $report)
                        <tr>
                            <td>{{ $report->tool?->name }}</td>
                            <td>{{ $report->macro_precision !== null ? number_format($report->macro_precision, 2) : '—' }}</td>
                            <td>{{ $report->macro_recall !== null ? number_format($report->macro_recall, 2) : '—' }}</td>
                            <td>{{ $report->macro_f1 !== null ? number_format($report->macro_f1, 2) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    @if ($canManage)
        <div class="placeholder-card">
            <h3>{{ __('app.conflict_queue_assignment_title') }}</h3>
            <p class="active-collection-row">
                <span>{{ __('app.conflict_queue_assigned_to_label') }}</span>
                <span>{{ $item->assignedTo?->name ?? __('app.conflict_queue_assigned_to_none') }}</span>
            </p>
            <form method="POST" action="{{ route('conflict-queue.assign', $item) }}" class="draft-inline-form">
                @csrf
                <select name="assigned_to" required>
                    <option value="">{{ __('app.conflict_queue_assign_placeholder') }}</option>
                    @foreach ($reviewers as $reviewer)
                        <option value="{{ $reviewer->id }}" {{ $item->assigned_to === $reviewer->id ? 'selected' : '' }}>{{ $reviewer->name }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn-secondary">{{ __('app.conflict_queue_assign_button') }}</button>
            </form>
        </div>
    @endif

    @if ($canAdjudicate)
        <div class="placeholder-card">
            <h3>{{ __('app.conflict_queue_decision_title') }}</h3>

            @if ($isReopening)
                <p class="settings-security-note">{{ __('app.conflict_queue_reopen_notice') }}</p>
            @endif

            <form method="POST" action="{{ route('conflict-queue.adjudicate', $item) }}" class="collect-form">
                @csrf
                <label class="form-field">
                    <span>{{ __('app.conflict_queue_decision_label') }}</span>
                    <select name="decision" required>
                        @foreach ($decisions as $decision)
                            <option value="{{ $decision }}">{{ __('app.conflict_queue_decision_'.$decision) }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="form-field">
                    <span>{{ __('app.conflict_queue_rationale_label') }}</span>
                    <textarea name="rationale" required minlength="5" maxlength="2000"></textarea>
                </label>

                <label class="form-field">
                    <span>{{ __('app.conflict_queue_final_severity_label') }}</span>
                    <select name="final_severity">
                        <option value="">—</option>
                        @foreach ($severities as $severity)
                            <option value="{{ $severity }}">{{ __('app.analysis_results_severity_'.$severity) }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="form-field">
                    <span>{{ __('app.conflict_queue_confidence_tier_label') }}</span>
                    <select name="confidence_tier">
                        @foreach ($confidenceTiers as $tier)
                            <option value="{{ $tier }}" {{ $tier === 'medium' ? 'selected' : '' }}>{{ __('app.conflict_queue_confidence_tier_'.$tier) }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="form-field">
                    <span>{{ __('app.conflict_queue_source_label') }}</span>
                    <select name="source">
                        <option value="manual_adjudication">{{ __('app.conflict_queue_source_manual_adjudication') }}</option>
                        <option value="weighted_agreement">{{ __('app.conflict_queue_source_weighted_agreement') }}</option>
                    </select>
                </label>

                <button type="submit" class="btn-primary">{{ __('app.conflict_queue_finalize_button') }}</button>
            </form>
        </div>
    @elseif (! $canManage)
        <p class="settings-security-note">{{ __('app.conflict_queue_no_permission_notice') }}</p>
    @endif

    <div class="table-card">
        <h3>{{ __('app.conflict_queue_history_title') }}</h3>
        @if ($item->adjudications->isEmpty())
            <p class="settings-security-note">{{ __('app.conflict_queue_history_empty') }}</p>
        @else
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.conflict_queue_decision_label') }}</th>
                        <th>{{ __('app.conflict_queue_rationale_label') }}</th>
                        <th></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($item->adjudications->sortByDesc('id') as $adjudication)
                        <tr>
                            <td>{{ __('app.conflict_queue_decision_'.$adjudication->decision) }}</td>
                            <td>{{ $adjudication->rationale }}</td>
                            <td>{{ $adjudication->reviewer?->name }}</td>
                            <td>
                                @if ($adjudication->is_final)
                                    <span class="status-badge" data-status="completed">{{ __('app.conflict_queue_history_final_badge') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endsection
