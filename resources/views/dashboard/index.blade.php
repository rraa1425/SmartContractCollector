@extends('layouts.app')

@section('title', __('app.nav_dashboard'))

@section('content')

    <div class="dashboard-page" data-dashboard-page>

        <div class="page-head dashboard-page-head">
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

        <section class="dashboard-story-hero" aria-labelledby="dashboard-story-title">
            <div class="dashboard-story-copy">
                <span class="dashboard-story-eyebrow">{{ __('app.dashboard_hero_eyebrow') }}</span>
                <h3 id="dashboard-story-title">{{ __('app.dashboard_hero_title') }}</h3>
                <p>{{ __('app.dashboard_hero_description') }}</p>
                <div class="dashboard-story-actions">
                    <a href="{{ route('results.index') }}" class="btn-primary">{{ __('app.dashboard_hero_browse_contracts') }}</a>
                    <a href="{{ route('analysis-results.index') }}" class="btn-secondary">{{ __('app.dashboard_hero_browse_analysis') }}</a>
                </div>
            </div>

            <ol class="dashboard-pipeline" aria-label="{{ __('app.dashboard_hero_title') }}">
                @foreach ([
                    'collect' => '01',
                    'verify' => '02',
                    'analyze' => '03',
                    'normalize' => '04',
                    'evaluate' => '05',
                    'export' => '06',
                ] as $step => $number)
                    <li>
                        <span class="dashboard-pipeline-number">{{ $number }}</span>
                        <span>{{ __('app.dashboard_pipeline_'.$step) }}</span>
                    </li>
                @endforeach
            </ol>
        </section>

        <div class="dashboard-kpi-grid">
            <a href="{{ route('results.index') }}" class="dashboard-kpi-card" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $kpis['total_contracts'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_contracts') }}</span>
            </a>

            <a href="{{ route('logs.index') }}" class="dashboard-kpi-card" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $kpis['total_datasets'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_datasets') }}</span>
            </a>

            <a href="{{ route('results.index', ['verification_status' => 'Ready']) }}" class="dashboard-kpi-card" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $kpis['ready_contracts'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_ready_contracts') }}</span>
            </a>

            <a href="{{ route('analysis-results.index') }}" class="dashboard-kpi-card dashboard-kpi-card-accent" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $researchSummary['completed_tool_results'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_completed_tool_results') }}</span>
            </a>

            <a href="{{ route('tool-validation.index') }}" class="dashboard-kpi-card dashboard-kpi-card-accent" data-dashboard-kpi-card>
                <span class="dashboard-kpi-value">{{ $researchSummary['operational_tools'] }}</span>
                <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_operational_tools') }}</span>
            </a>
        </div>

        <section class="dashboard-panel dashboard-panel-wide dashboard-coverage-panel" data-dashboard-tool-coverage>
            <div class="dashboard-panel-head dashboard-section-heading">
                <div>
                    <h3>{{ __('app.dashboard_coverage_title') }}</h3>
                    <p class="dashboard-muted">{{ __('app.dashboard_coverage_description') }}</p>
                </div>
                <a href="{{ route('analysis-results.index') }}" class="dashboard-panel-link">{{ __('app.dashboard_view_details') }}</a>
            </div>

            @if (empty($researchSummary['tools']))
                <p class="dashboard-empty-state">{{ __('app.dashboard_coverage_no_tools') }}</p>
            @else
                <div class="table-scroll dashboard-coverage-table-wrap">
                    <table class="dashboard-coverage-table">
                        <thead>
                            <tr>
                                <th>{{ __('app.dashboard_coverage_tool') }}</th>
                                <th>{{ __('app.dashboard_coverage_status') }}</th>
                                <th>{{ __('app.dashboard_coverage_completed') }}</th>
                                <th>{{ __('app.dashboard_coverage_failed') }}</th>
                                <th>{{ __('app.dashboard_coverage_findings') }}</th>
                                <th>{{ __('app.dashboard_coverage_rate') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($researchSummary['tools'] as $tool)
                                <tr>
                                    <td>
                                        <strong>{{ $tool['name'] }}</strong>
                                        @if ($tool['version'])
                                            <span class="dashboard-tool-version">v{{ $tool['version'] }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="status-badge" data-tool-ready="{{ $tool['is_ready'] ? 'true' : 'false' }}">
                                            {{ $tool['is_ready'] ? __('app.dashboard_coverage_ready') : __('app.dashboard_coverage_not_ready') }}
                                        </span>
                                    </td>
                                    <td>{{ $tool['succeeded'] }}</td>
                                    <td>{{ $tool['failed'] }}</td>
                                    <td>{{ $tool['findings'] }}</td>
                                    <td>
                                        <div class="dashboard-coverage-rate">
                                            <span class="progress-bar-track">
                                                <span class="progress-bar-fill" style="width: {{ $tool['coverage'] }}%"></span>
                                            </span>
                                            <strong>{{ $tool['coverage'] }}%</strong>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="dashboard-research-grid">
            <section class="dashboard-panel dashboard-insight-panel">
                <div class="dashboard-panel-head">
                    <h3>{{ __('app.dashboard_severity_title') }}</h3>
                    <span class="dashboard-insight-total">{{ $researchSummary['findings_total'] }}</span>
                </div>

                @if (empty($researchSummary['severities']))
                    <p class="dashboard-empty-state">{{ __('app.dashboard_no_findings') }}</p>
                @else
                    <div class="dashboard-insight-list">
                        @foreach ($researchSummary['severities'] as $severity)
                            <div class="dashboard-insight-row" data-severity="{{ $severity['name'] }}">
                                <span>{{ __('app.dashboard_severity_'.$severity['name']) }}</span>
                                <span class="dashboard-category-bar-track">
                                    <span class="dashboard-category-bar-fill" style="width: {{ $severity['percent'] }}%"></span>
                                </span>
                                <strong>{{ $severity['count'] }}</strong>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            <section class="dashboard-panel dashboard-insight-panel">
                <h3>{{ __('app.dashboard_categories_title') }}</h3>

                @if (empty($researchSummary['categories']))
                    <p class="dashboard-empty-state">{{ __('app.dashboard_no_findings') }}</p>
                @else
                    <div class="dashboard-insight-list">
                        @foreach ($researchSummary['categories'] as $category)
                            <div class="dashboard-insight-row">
                                <span title="{{ $category['code'] }}">{{ $category['name'] }}</span>
                                <span class="dashboard-category-bar-track">
                                    <span class="dashboard-category-bar-fill" style="width: {{ $category['percent'] }}%"></span>
                                </span>
                                <strong>{{ $category['count'] }}</strong>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        <section class="dashboard-panel dashboard-research-outcomes">
            <div class="dashboard-section-heading">
                <h3>{{ __('app.dashboard_phase2_title') }}</h3>
                <p class="dashboard-muted">{{ __('app.dashboard_research_description') }}</p>
            </div>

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
        </section>

        @if (! empty($currentOperations))
            <section class="dashboard-panel dashboard-panel-wide">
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
            </section>
        @endif

        <div class="dashboard-activity-dataset-grid">
            <section class="dashboard-panel dashboard-recent-activity-panel">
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
            </section>

            <section class="dashboard-panel dashboard-latest-dataset-panel" data-dashboard-latest-dataset>
                <h3>{{ __('app.dashboard_latest_dataset_title') }}</h3>

                @if ($latestDataset)
                    <div class="dashboard-dataset-compact">
                        <span class="dashboard-dataset-chip">#{{ $latestDataset->id }}</span>
                        <span class="dashboard-dataset-chip"><strong>{{ $latestDataset->name }}</strong></span>
                        <span class="dashboard-dataset-chip">{{ (int) $latestDataset->contracts_count }} {{ __('app.dashboard_dataset_contracts_unit') }}</span>
                        @if ($latestDataset->network)
                            <span class="dashboard-dataset-chip">{{ $latestDataset->network }}</span>
                        @endif
                        <span class="dashboard-dataset-chip">
                            <span class="status-badge" data-status="{{ $latestDataset->status }}">{{ __('app.status_'.$latestDataset->status) }}</span>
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
                    <a href="{{ route('collect.index') }}" class="btn-primary dashboard-inline-action">{{ __('app.dashboard_start_collecting') }}</a>
                @endif
            </section>
        </div>

        <section class="dashboard-panel dashboard-panel-wide" data-dashboard-distribution>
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
        </section>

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

        <details class="dashboard-operational-details">
            <summary>
                <span>
                    <strong>{{ __('app.dashboard_operational_details') }}</strong>
                    <small>{{ __('app.dashboard_operational_description') }}</small>
                </span>
                <span class="dashboard-details-chevron" aria-hidden="true"></span>
            </summary>

            <div class="dashboard-operational-content">
                <div class="dashboard-hero-grid">
                    <section class="dashboard-panel dashboard-panel-status">
                        <div class="dashboard-panel-head">
                            <h3>{{ __('app.dashboard_system_status_title') }}</h3>
                            <span class="status-badge" data-dashboard-overall="{{ $systemStatus['overall'] }}">
                                {{ __('app.dashboard_overall_'.$systemStatus['overall']) }}
                            </span>
                        </div>

                        <div class="dashboard-status-chips">
                            @foreach ($systemStatus['services'] as $serviceKey => $service)
                                <span class="dashboard-status-chip" data-service="{{ $serviceKey }}" data-health="{{ $service['status'] }}">
                                    <span class="dashboard-status-dot" data-service="{{ $serviceKey }}" data-health="{{ $service['status'] }}" aria-hidden="true"></span>
                                    {{ __('app.dashboard_service_'.$serviceKey) }}:
                                    <span class="dashboard-status-chip-value">
                                        {{ $serviceKey === 'queue_worker'
                                            ? __('app.queue_worker_status_'.$service['label'])
                                            : __('app.dashboard_health_'.$service['status']) }}
                                    </span>
                                </span>
                            @endforeach
                        </div>
                    </section>

                    <section class="dashboard-panel dashboard-panel-latest-op">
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
                    </section>
                </div>

                <div class="dashboard-operational-metrics">
                    <div class="dashboard-kpi-card dashboard-kpi-card-static">
                        <span class="dashboard-kpi-value">{{ $kpis['total_import_sessions'] }}</span>
                        <span class="dashboard-kpi-label">{{ __('app.dashboard_kpi_import_sessions') }}</span>
                    </div>
                    <div class="dashboard-kpi-card dashboard-kpi-card-static dashboard-kpi-card-split">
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
            </div>
        </details>

    </div>

@endsection
