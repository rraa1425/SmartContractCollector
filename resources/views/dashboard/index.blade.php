@extends('layouts.app')

@section('title', __('app.nav_dashboard'))

@section('content')

    <div class="dashboard-page" data-dashboard-page>

        <div class="page-head">
            <div>
                <h2>{{ __('app.dashboard_title') }}</h2>
                <p class="page-description">
                    {{ __('app.dashboard_welcome', ['name' => auth()->user()->name]) }}
                </p>
            </div>
            <span class="dashboard-last-updated">
                {{ __('app.dashboard_last_updated', ['time' => $lastUpdatedAt->diffForHumans()]) }}
            </span>
        </div>

        {{-- Row 1 — system status (compact chips, 70%) + latest operation (30%) --}}
        <div class="dashboard-hero-grid">
            <div class="dashboard-panel dashboard-panel-status">
                <div class="dashboard-panel-head">
                    <h3>{{ __('app.dashboard_system_status_title') }}</h3>
                    <span class="status-badge" data-dashboard-overall="{{ $systemStatus['overall'] }}">
                        {{ __('app.dashboard_overall_'.$systemStatus['overall']) }}
                    </span>
                </div>

                <div class="dashboard-status-chips">
                    @foreach ($systemStatus['services'] as $serviceKey => $service)
                        {{-- data-service marks exactly which chip is Queue
                             Worker's, so the shared modal's polling JS
                             (resources/views/partials/queue-worker-modal.
                             blade.php) can flip this one chip to healthy
                             in place after a successful start — without
                             guessing by translated label text. --}}
                        <span class="dashboard-status-chip" data-service="{{ $serviceKey }}" data-health="{{ $service['status'] }}">
                            <span class="dashboard-status-dot" data-service="{{ $serviceKey }}" data-health="{{ $service['status'] }}" aria-hidden="true"></span>
                            {{ __('app.dashboard_service_'.$serviceKey) }}:
                            <span class="dashboard-status-chip-value">
                                @if ($serviceKey === 'queue_worker')
                                    {{-- Queue Worker has its own real 5-state
                                         status (healthy/stopped/missing/
                                         unsupported/unknown) — shown as-is
                                         instead of the generic 4-bucket health
                                         wording used for the other services, so
                                         "متوقف" و"غير مثبت" لا تختلطان أبدًا.
                                         This is the exact same translated
                                         string the status endpoint already
                                         returns as status_label — the JS
                                         reuses that value verbatim, it never
                                         re-derives its own status wording. --}}
                                    {{ __('app.queue_worker_status_'.$service['label']) }}
                                @else
                                    {{ __('app.dashboard_health_'.$service['status']) }}
                                @endif
                            </span>
                        </span>
                    @endforeach
                </div>
            </div>

            <div class="dashboard-panel dashboard-panel-latest-op">
                <h3>{{ __('app.dashboard_latest_operation_title') }}</h3>

                @if ($latestOperation)
                    <p class="dashboard-latest-op-line">{{ __('app.dashboard_activity_'.$latestOperation['type']) }}</p>
                    @if ($latestOperation['label'])
                        <p class="dashboard-latest-op-name">{{ $latestOperation['label'] }}</p>
                    @endif
                    <p class="dashboard-muted">{{ $latestOperation['at']->diffForHumans() }}</p>
                    @if ($latestOperation['url'])
                        <a href="{{ $latestOperation['url'] }}" class="dashboard-panel-link">{{ __('app.dashboard_view_details') }}</a>
                    @endif
                @else
                    <p class="dashboard-muted">{{ __('app.dashboard_no_recent_operation') }}</p>
                @endif
            </div>
        </div>

        {{-- Row 2 — 5 project-indicator KPI cards (duplicates + rejected merged into one "Exclusions" card) --}}
        <div class="dashboard-kpi-grid">
            <a href="{{ route('results.index') }}" class="dashboard-kpi-card" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $kpis['total_contracts'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_contracts') }}</span>
            </a>

            <a href="{{ route('logs.index') }}" class="dashboard-kpi-card" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $kpis['total_datasets'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_datasets') }}</span>
            </a>

            <a href="{{ route('logs.index') }}#import-sessions" class="dashboard-kpi-card" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $kpis['total_import_sessions'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_import_sessions') }}</span>
            </a>

            <a href="{{ route('results.index', ['verification_status' => 'Ready']) }}" class="dashboard-kpi-card" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $kpis['ready_contracts'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_ready_contracts') }}</span>
            </a>

            <div class="dashboard-kpi-card dashboard-kpi-card-static dashboard-kpi-card-split" data-dashboard-kpi-card>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_exclusions') }}</span>
                <div class="dashboard-kpi-split-row">
                    <span>{{ __('app.dashboard_kpi_exclusions_duplicates_label') }}</span>
                    <strong>{{ $kpis['duplicates'] }}</strong>
                </div>
                <div class="dashboard-kpi-split-row">
                    <span>{{ __('app.dashboard_kpi_exclusions_rejected_label') }}</span>
                    <strong>{{ $kpis['rejected'] }}</strong>
                </div>
            </div>
        </div>

        {{-- Phase 2 batch 7 (spec section 8) — small "المرحلة الثانية"
             summary card only, never a heavy per-run/per-finding listing
             (that lives on /conflict-queue and each dataset's own analysis
             tab). --}}
        <div class="dashboard-panel">
            <h3>{{ __('app.dashboard_phase2_title') }}</h3>

            <div class="dashboard-kpi-grid">
                <div class="dashboard-kpi-card dashboard-kpi-card-static" data-dashboard-phase2-stat>
                    <span class="dashboard-kpi-value">{{ $analysisSummary['active_runs'] }}</span>
                    <span class="dashboard-kpi-label">{{ __('app.dashboard_phase2_active_runs') }}</span>
                </div>
                <div class="dashboard-kpi-card dashboard-kpi-card-static" data-dashboard-phase2-stat>
                    <span class="dashboard-kpi-value">{{ $analysisSummary['completed_runs'] }}</span>
                    <span class="dashboard-kpi-label">{{ __('app.dashboard_phase2_completed_runs') }}</span>
                </div>
                <div class="dashboard-kpi-card dashboard-kpi-card-static" data-dashboard-phase2-stat>
                    <span class="dashboard-kpi-value">{{ $analysisSummary['failed_contracts'] }}</span>
                    <span class="dashboard-kpi-label">{{ __('app.dashboard_phase2_failed_contracts') }}</span>
                </div>
                <a href="{{ route('conflict-queue.index') }}" class="dashboard-kpi-card" data-dashboard-phase2-stat>
                    <span class="dashboard-kpi-value">{{ $analysisSummary['open_conflicts'] }}</span>
                    <span class="dashboard-kpi-label">{{ __('app.dashboard_phase2_open_conflicts') }}</span>
                </a>
                <div class="dashboard-kpi-card dashboard-kpi-card-static" data-dashboard-phase2-stat>
                    <span class="dashboard-kpi-value">{{ $analysisSummary['finalized_labels'] }}</span>
                    <span class="dashboard-kpi-label">{{ __('app.dashboard_phase2_finalized_labels') }}</span>
                </div>
            </div>

            @if ($analysisSummary['latest_release'])
                <p class="dashboard-muted">
                    {{ __('app.dashboard_phase2_latest_release') }}:
                    {{ $analysisSummary['latest_release']['dataset_name'] }} v{{ $analysisSummary['latest_release']['version'] }}
                    ({{ $analysisSummary['latest_release']['released_at']?->format('Y-m-d') }})
                </p>
            @endif

            <a href="{{ route('conflict-queue.index') }}" class="dashboard-panel-link">{{ __('app.dashboard_view_details') }}</a>
        </div>

        {{-- Row 3 — current operations, only rendered when something is
             genuinely running; no empty placeholder card otherwise. --}}
        @if (! empty($currentOperations))
            <div class="dashboard-panel dashboard-panel-wide">
                <h3>{{ __('app.dashboard_current_operations_title') }}</h3>

                <ul class="dashboard-operations-list">
                    @foreach ($currentOperations as $operation)
                        <li>
                            <div class="dashboard-operation-head">
                                <span class="status-badge" data-status="{{ $operation['status'] }}">
                                    {{ __('app.'.($operation['type'] === 'import' ? 'import_session_status_' : 'status_').$operation['status']) }}
                                </span>
                                <span class="dashboard-operation-name">{{ $operation['label'] }}</span>
                            </div>

                            <div class="dashboard-progress">
                                <div class="progress-bar-track">
                                    <div class="progress-bar-fill @if ($operation['progress'] === null) is-indeterminate @endif"
                                         style="width: {{ $operation['progress'] ?? 0 }}%"></div>
                                </div>
                                @if ($operation['progress'] !== null)
                                    <span class="progress-percent-label">{{ $operation['progress'] }}%</span>
                                @endif
                            </div>

                            @if (($operation['current'] ?? null) !== null && ($operation['total'] ?? null) !== null)
                                <p class="dashboard-muted">{{ $operation['current'] }} / {{ $operation['total'] }}</p>
                            @endif

                            <a href="{{ $operation['url'] }}" class="dashboard-panel-link">{{ __('app.dashboard_view_details') }}</a>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Row 4 — recent activity (~60%) + latest dataset (~40%) side by
             side; the latest-dataset panel never disappears, even when
             there is no recent activity at all. --}}
        <div class="dashboard-activity-dataset-grid">
            <div class="dashboard-panel dashboard-recent-activity-panel">
                <h3>{{ __('app.dashboard_recent_activity_title') }}</h3>

                @if (empty($recentActivity))
                    <p class="dashboard-muted">{{ __('app.dashboard_no_recent_activity') }}</p>
                @else
                    <ul class="dashboard-activity-list">
                        @foreach ($recentActivity as $item)
                            <li data-dashboard-activity-item>
                                <span class="dashboard-activity-icon" data-activity-type="{{ $item['type'] }}" aria-hidden="true"></span>
                                <span class="dashboard-activity-text">
                                    {{ __('app.dashboard_activity_'.$item['type']) }}
                                    @if ($item['label'])
                                        — {{ $item['label'] }}
                                    @endif
                                </span>
                                <span class="dashboard-activity-time">{{ $item['at']->diffForHumans() }}</span>
                                @if ($item['url'])
                                    <a href="{{ $item['url'] }}" class="dashboard-panel-link">{{ __('app.dashboard_view_details') }}</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            <div class="dashboard-panel dashboard-latest-dataset-panel" data-dashboard-latest-dataset>
                <h3>{{ __('app.dashboard_latest_dataset_title') }}</h3>

                @if ($latestDataset)
                    <div class="dashboard-dataset-compact">
                        <span class="dashboard-dataset-chip">#{{ $latestDataset->id }}</span>
                        <span class="dashboard-dataset-chip">{{ $latestDataset->name }}</span>
                        <span class="dashboard-dataset-chip">{{ (int) $latestDataset->contracts_count }} {{ __('app.dashboard_dataset_contracts_unit') }}</span>
                        @if ($latestDataset->network)
                            <span class="dashboard-dataset-chip">{{ $latestDataset->network }}</span>
                        @endif
                        <span class="dashboard-dataset-chip">
                            <span class="status-badge" data-status="{{ $latestDataset->status }}">
                                {{ __('app.status_'.$latestDataset->status) }}
                            </span>
                        </span>
                        @if ($latestDataset->verification_status)
                            <span class="dashboard-dataset-chip">{{ $latestDataset->verification_status }}</span>
                        @endif
                        @if ($latestDataset->import_session_id)
                            <span class="dashboard-dataset-chip">
                                <a href="{{ route('import-sessions.show', $latestDataset->import_session_id) }}">
                                    {{ __('app.dashboard_dataset_field_import_session') }} #{{ $latestDataset->import_session_id }}
                                </a>
                            </span>
                        @endif
                        @if ($latestDataset->import_batch_number)
                            <span class="dashboard-dataset-chip">{{ __('app.dashboard_dataset_field_batch_number') }} {{ $latestDataset->import_batch_number }}</span>
                        @endif
                        <span class="dashboard-dataset-chip dashboard-muted">{{ $latestDataset->updated_at->diffForHumans() }}</span>
                    </div>

                    <div class="dashboard-dataset-actions">
                        <a href="{{ route('collect.show', $latestDataset) }}" class="btn-secondary">{{ __('app.dashboard_action_view') }}</a>
                        @if ($latestDatasetCanVerify)
                            <a href="{{ route('verify.show', $latestDataset) }}" class="btn-secondary">{{ __('app.dashboard_action_verify') }}</a>
                        @endif
                        @if ($latestDatasetCanExport)
                            <a href="{{ route('export.index') }}" class="btn-primary">{{ __('app.dashboard_action_export') }}</a>
                        @endif
                    </div>
                @else
                    <p class="dashboard-muted">{{ __('app.dashboard_no_dataset_yet') }}</p>
                    <a href="{{ route('collect.index') }}" class="btn-primary">{{ __('app.dashboard_start_collecting') }}</a>
                @endif
            </div>
        </div>

        {{-- Row 5 — quick actions: only the 4 actions not already in the sidebar --}}
        <div class="dashboard-quick-actions" data-dashboard-quick-actions>
            <a href="{{ route('collect.index') }}" class="dashboard-quick-action">
                <span class="dashboard-quick-action-title">{{ __('app.dashboard_quick_collect_title') }}</span>
                <span class="dashboard-quick-action-desc">{{ __('app.dashboard_quick_collect_desc') }}</span>
            </a>
            <a href="{{ route('collect.index') }}" class="dashboard-quick-action">
                <span class="dashboard-quick-action-title">{{ __('app.dashboard_quick_import_title') }}</span>
                <span class="dashboard-quick-action-desc">{{ __('app.dashboard_quick_import_desc') }}</span>
            </a>
            <a href="{{ route('verify.index') }}" class="dashboard-quick-action">
                <span class="dashboard-quick-action-title">{{ __('app.dashboard_quick_verify_title') }}</span>
                <span class="dashboard-quick-action-desc">{{ __('app.dashboard_quick_verify_desc') }}</span>
            </a>
            <a href="{{ route('export.index') }}" class="dashboard-quick-action">
                <span class="dashboard-quick-action-title">{{ __('app.dashboard_quick_export_title') }}</span>
                <span class="dashboard-quick-action-desc">{{ __('app.dashboard_quick_export_desc') }}</span>
            </a>
        </div>

        {{-- Row 6 — contract distribution: one compact card, mini bars per category --}}
        <div class="dashboard-panel dashboard-panel-wide" data-dashboard-distribution>
            <h3>{{ __('app.dashboard_distribution_title') }}</h3>

            @if (empty($contractDistribution['categories']))
                <p class="dashboard-muted">{{ __('app.dashboard_no_distribution_data') }}</p>
            @else
                <div class="dashboard-category-grid">
                    @foreach ($contractDistribution['categories'] as $category)
                        <div class="dashboard-category-row">
                            <span class="dashboard-category-name">{{ $category['name'] }}</span>
                            <span class="dashboard-category-bar-track">
                                <span class="dashboard-category-bar-fill" style="width: {{ $category['percent'] }}%"></span>
                            </span>
                            <span class="dashboard-category-count">{{ $category['count'] }} ({{ $category['percent'] }}%)</span>
                        </div>
                    @endforeach
                </div>

                @if ($contractDistribution['top_compiler'] || $contractDistribution['top_license'])
                    <p class="dashboard-distribution-extra-line">
                        @if ($contractDistribution['top_compiler'])
                            {{ __('app.dashboard_top_compiler_label') }}: <strong>{{ $contractDistribution['top_compiler'] }}</strong>
                        @endif
                        @if ($contractDistribution['top_compiler'] && $contractDistribution['top_license'])
                            &middot;
                        @endif
                        @if ($contractDistribution['top_license'])
                            {{ __('app.dashboard_top_license_label') }}: <strong>{{ $contractDistribution['top_license'] }}</strong>
                        @endif
                    </p>
                @endif
            @endif
        </div>

    </div>

@endsection
