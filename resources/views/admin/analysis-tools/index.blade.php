@extends('layouts.app')

@section('title', __('app.analysis_tools_title'))

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_tools_title') }}</h2>
            <p class="page-description">{{ __('app.analysis_tools_description') }}</p>
        </div>
    </div>

    @if (session('status') === 'availability-checked')
        <p class="form-success">{{ __('app.analysis_tools_checked_flash') }}</p>
    @elseif (session('status') === 'install-queued')
        <p class="form-success">{{ __('app.analysis_tools_install_queued_flash', ['tool' => session('install_queued_tool_name')]) }}</p>
    @elseif (session('status') === 'install-already-active')
        <p class="form-success">{{ __('app.analysis_tools_install_already_active_flash') }}</p>
    @elseif (session('status') === 'install-unsupported')
        <p class="form-success">{{ __('app.analysis_tools_install_unsupported_flash') }}</p>
    @endif

    <style>
        /* Actions column (D2 formatting-only tweak): the check-availability
           form and the install button/status block sit side by side on
           desktop instead of stacking. flex-direction: row already follows
           the page's dir="rtl" automatically (no row-reverse needed), so
           the visual order matches RTL reading direction natively. */
        .analysis-tools-actions {
            display: flex;
            flex-direction: row;
            align-items: center;
            flex-wrap: nowrap;
            gap: 8px;
        }
        .analysis-tools-actions form {
            margin: 0;
        }
        .analysis-tools-col-actions {
            min-width: 220px;
        }
        @media (max-width: 700px) {
            .analysis-tools-actions {
                flex-wrap: wrap;
            }
        }
    </style>

    <div class="table-card">
        <table>
            <thead>
                <tr>
                    <th>{{ __('app.analysis_tools_col_name') }}</th>
                    <th>{{ __('app.analysis_tools_col_group') }}</th>
                    <th>{{ __('app.analysis_tools_col_type') }}</th>
                    <th>{{ __('app.analysis_tools_col_driver') }}</th>
                    <th>{{ __('app.analysis_tools_col_version') }}</th>
                    <th>{{ __('app.analysis_tools_col_status') }}</th>
                    <th>{{ __('app.analysis_tools_col_timeout') }}</th>
                    <th>{{ __('app.analysis_tools_col_enabled') }}</th>
                    <th class="analysis-tools-col-actions">{{ __('app.analysis_tools_col_actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($tools as $tool)
                    <tr data-analysis-tool-row data-tool-key="{{ $tool->key }}">
                        <td>{{ $tool->name }}</td>
                        <td>{{ __('app.analysis_tools_group_'.$tool->group_key) }}</td>
                        <td>{{ __('app.analysis_tools_type_'.$tool->tool_type) }}</td>
                        <td>{{ __('app.analysis_tools_driver_'.$tool->execution_driver) }}</td>
                        <td>{{ $tool->last_checked_version ?? '—' }}</td>
                        <td>
                            <span class="status-badge" data-status="{{ $tool->last_checked_status }}">
                                {{ __('app.analysis_tools_status_'.$tool->last_checked_status) }}
                            </span>
                        </td>
                        <td>{{ $tool->default_timeout_seconds }}s</td>
                        <td>{{ $tool->is_enabled ? __('app.analysis_tools_enabled_yes') : __('app.analysis_tools_enabled_no') }}</td>
                        <td>
                            <div class="analysis-tools-actions">
                            <form method="POST" action="{{ route('admin.analysis-tools.check', $tool) }}">
                                @csrf
                                <button type="submit" class="btn-secondary">{{ __('app.analysis_tools_check_button') }}</button>
                            </form>

                            @if ($installer->supports($tool))
                                @php
                                    $installState = $tool->installState();
                                    $installStatus = $installState['status'] ?? null;
                                    // The allow-list itself lives on the model
                                    // (App\Models\AnalysisTool::INSTALL_FAILURE_REASONS)
                                    // so it can never drift out of sync with the
                                    // codes the Job/Installer/recovery actually
                                    // write — a failure_reason outside this list
                                    // (e.g. set by hand directly in the database)
                                    // always falls back to the generic message,
                                    // by design: arbitrary stored text is never
                                    // trusted for display.
                                    $failureReasonKey = in_array($installState['failure_reason'] ?? null, \App\Models\AnalysisTool::INSTALL_FAILURE_REASONS, true)
                                        ? $installState['failure_reason']
                                        : 'generic';
                                @endphp
                                <div data-analysis-tool-install
                                     data-tool-key="{{ $tool->key }}"
                                     data-status-url="{{ route('admin.analysis-tools.install-status', $tool) }}">

                                    @if ($installStatus === null || ! in_array($installStatus, \App\Models\AnalysisTool::INSTALL_STATUSES, true))
                                        <form method="POST" action="{{ route('admin.analysis-tools.install', $tool) }}">
                                            @csrf
                                            <button type="submit" class="btn-primary">{{ __('app.analysis_tools_install_button') }}</button>
                                        </form>
                                    @elseif (in_array($installStatus, \App\Models\AnalysisTool::INSTALL_ACTIVE_STATUSES, true))
                                        <div data-install-progress>
                                            <span class="status-badge" data-status="{{ $installStatus }}">
                                                {{ __('app.analysis_tools_install_status_'.$installStatus) }}
                                            </span>
                                            <ol class="install-progress-steps">
                                                <li>{{ __('app.analysis_tools_install_stage_queued') }}</li>
                                                <li>{{ __('app.analysis_tools_install_stage_installing') }}</li>
                                                <li>{{ __('app.analysis_tools_install_stage_verifying') }}</li>
                                            </ol>
                                        </div>
                                    @elseif ($installStatus === \App\Models\AnalysisTool::INSTALL_STATUS_INSTALLED)
                                        <span class="status-badge" data-status="installed">{{ __('app.analysis_tools_install_status_installed') }}</span>
                                        @if (! empty($installState['version']))
                                            <span>{{ $installState['version'] }}</span>
                                        @endif
                                    @elseif ($installStatus === \App\Models\AnalysisTool::INSTALL_STATUS_FAILED)
                                        <span class="status-badge" data-status="failed">{{ __('app.analysis_tools_install_status_failed') }}</span>
                                        <p>{{ __('app.analysis_tools_install_failure_'.$failureReasonKey) }}</p>
                                        @if (! empty($installState['manual_command']))
                                            <p>
                                                {{ __('app.analysis_tools_install_manual_command_label') }}
                                                <code>{{ $installState['manual_command'] }}</code>
                                            </p>
                                        @endif
                                        <form method="POST" action="{{ route('admin.analysis-tools.install', $tool) }}">
                                            @csrf
                                            <button type="submit" class="btn-secondary">{{ __('app.analysis_tools_install_fix_button') }}</button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @php
        // Only emit the polling script (and thus the literal
        // "data-install-progress" marker text) when at least one tool on
        // this page actually has an active install in progress — never
        // rendered at all for installed/failed/no-attempt, so the marker
        // string cannot appear in the response outside a genuinely active
        // state.
        $hasActiveInstall = $tools->contains(
            fn ($t) => in_array($t->installState()['status'] ?? null, \App\Models\AnalysisTool::INSTALL_ACTIVE_STATUSES, true)
        );
    @endphp

    @if ($hasActiveInstall)
        <script>
            (function () {
                var urls = [];

                document.querySelectorAll('[data-analysis-tool-install]').forEach(function (wrapper) {
                    if (wrapper.querySelector('[data-install-progress]') && wrapper.dataset.statusUrl) {
                        urls.push(wrapper.dataset.statusUrl);
                    }
                });

                if (!urls.length) {
                    return;
                }

                function poll() {
                    urls.forEach(function (url) {
                        fetch(url, { headers: { Accept: 'application/json' } })
                            .then(function (response) { return response.json(); })
                            .then(function (data) {
                                if (data.status === 'installed' || data.status === 'failed') {
                                    window.location.reload();
                                }
                            })
                            .catch(function () { /* silent: keep polling, try again next tick */ });
                    });
                }

                setInterval(poll, 3000);
            })();
        </script>
    @endif
@endsection
