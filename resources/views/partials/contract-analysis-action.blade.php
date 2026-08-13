{{--
    Contextual analysis action for one contract — the single place that
    renders this button, driven entirely by the $state array produced by
    App\Services\Analysis\ContractAnalysisStateResolver (never a fresh
    query here). Admin-gated: viewing analysis results/status is public in
    this project, but every analysis action (start/continue/view/re-run)
    is admin-only, the same convention every other analysis-starting
    control already follows.

    Usage: @include('partials.contract-analysis-action', ['contract' => $contract, 'state' => $state])
--}}
@if (auth()->check() && auth()->user()->isActiveAdmin())
    <div class="analysis-action-group">
        @switch($state['action'])
            @case('start')
                <a href="{{ route('admin.contract-analysis.create', $contract) }}" class="btn-secondary">
                    {{ __('app.verify_analyze_button') }}
                </a>
                @break

            @case('view_status')
                <a href="{{ route('analysis-runs.show', $state['run']) }}" class="btn-secondary">
                    {{ __('app.contract_action_view_status') }}
                </a>
                @break

            @case('continue')
                <a href="{{ route('analysis-runs.show', $state['run']) }}" class="btn-secondary">
                    {{ __('app.verify_analyze_continue_button') }}
                </a>
                @break

            @case('view_result')
                <a href="{{ route('contract-analysis-reports.show', $contract) }}" class="btn-secondary">
                    {{ __('app.contract_action_view_result') }}{{ $state['completed_result_count'] > 1 ? ' ('.$state['completed_result_count'].')' : '' }}
                </a>
                <a href="{{ route('admin.contract-analysis.create', $contract) }}" class="analysis-action-secondary">
                    {{ __('app.contract_action_reanalyze') }}
                </a>
                @break

            @case('view_failure')
                <a href="{{ route('analysis-runs.show', $state['run']) }}" class="btn-secondary">
                    {{ __('app.contract_action_view_failure') }}
                </a>
                <a href="{{ route('admin.contract-analysis.create', $contract) }}" class="analysis-action-secondary">
                    {{ __('app.contract_action_reanalyze') }}
                </a>
                @break

            @default
                {{-- 'ineligible' — never analyzed, and not eligible right now. --}}
                <span class="cell-muted" title="{{ __('app.contract_analysis_ineligible_'.($state['ineligible_reason'] ?? 'tool_disabled')) }}">
                    {{ __('app.verify_analyze_button') }}
                </span>
        @endswitch

        @if (($state['secondary_run'] ?? null) && in_array($state['action'], ['view_status', 'continue', 'view_failure'], true))
            <a href="{{ route('contract-analysis-reports.show', $contract) }}" class="analysis-action-secondary">
                {{ __('app.contract_action_secondary_result') }}
            </a>
        @endif
    </div>
@endif
