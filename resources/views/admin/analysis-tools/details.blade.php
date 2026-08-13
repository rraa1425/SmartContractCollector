@extends('layouts.app')

@section('title', __('app.analysis_tools_details_title'))

@section('content')
    @php
        // Every value below is either a trusted, already-persisted database
        // field on the route-model-bound $tool, or a pure computation over
        // those fields via AnalysisToolRegistry::isReady()/
        // hasValidConfiguration() (both already computed by the controller
        // and passed in as $ready/$configValid). Viewing this page performs
        // zero process execution — the last live probe was whenever "فحص
        // التوفر"/"إعادة فحص التوفر" was last pressed, not now.
        $isDocker = $tool->execution_driver === \App\Models\AnalysisTool::DRIVER_DOCKER;
        $notChecked = $tool->last_checked_at === null;
        $status = $tool->last_checked_status;

        // Third configuration state: the required fields ARE present
        // (structurally valid), but a real check has already run and did
        // not come back available — showing the bare "الإعداد صحيح" here
        // would read as a false all-clear right next to "not ready"/"not
        // detected", which is exactly the contradiction being fixed.
        $configValidButUnavailable = $configValid && ! $notChecked && $status !== \App\Models\AnalysisTool::STATUS_AVAILABLE;

        $reasonKey = match (true) {
            $notChecked => 'not_checked',
            in_array($status, [
                \App\Models\AnalysisTool::STATUS_AVAILABLE,
                \App\Models\AnalysisTool::STATUS_MISSING,
                \App\Models\AnalysisTool::STATUS_MISCONFIGURED,
                \App\Models\AnalysisTool::STATUS_UNSUPPORTED,
            ], true) => $status,
            default => 'unknown',
        };

        $suggestionKey = match (true) {
            $notChecked => 'not_checked',
            in_array($status, [
                \App\Models\AnalysisTool::STATUS_MISSING,
                \App\Models\AnalysisTool::STATUS_MISCONFIGURED,
                \App\Models\AnalysisTool::STATUS_UNSUPPORTED,
            ], true) => $status,
            $status === \App\Models\AnalysisTool::STATUS_AVAILABLE => null,
            default => 'unknown',
        };
    @endphp

    <div class="page-head">
        <div>
            <h2>{{ __('app.analysis_tools_details_title') }}</h2>
            <p class="page-description">{{ $tool->name }}</p>
        </div>
    </div>

    @if (session('status') === 'availability-checked')
        <p class="form-success">{{ session('checked_tool_message', __('app.analysis_tools_details_recheck_flash')) }}</p>
    @elseif (session('status') === 'tool-enabled')
        <p class="form-success">{{ __('app.analysis_tools_activation_enabled_flash') }}</p>
    @elseif (session('status') === 'tool-disabled')
        <p class="form-success">{{ __('app.analysis_tools_activation_disabled_flash') }}</p>
    @endif

    @error('activation')
        <p class="form-error">{{ $message }}</p>
    @enderror

    <div class="tool-details-section table-card">
        <h3>{{ __('app.analysis_tools_details_explain_title') }}</h3>
        <ul class="tool-details-legend">
            <li>{{ __('app.analysis_tools_details_explain_config') }}</li>
            <li>{{ __('app.analysis_tools_details_explain_detected') }}</li>
            <li>{{ __('app.analysis_tools_details_explain_enabled') }}</li>
            <li>{{ __('app.analysis_tools_details_explain_ready') }}</li>
        </ul>
    </div>

    <style>
        .tool-details-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }
        @media (max-width: 900px) {
            .tool-details-grid {
                grid-template-columns: 1fr;
            }
        }
        .tool-details-section {
            margin-bottom: 20px;
        }
        .tool-details-section h3 {
            margin-bottom: 8px;
        }
        .tool-details-fields {
            width: 100%;
            border-collapse: collapse;
        }
        .tool-details-fields th,
        .tool-details-fields td {
            text-align: start;
            padding: 6px 8px;
            vertical-align: top;
            border-bottom: 1px solid var(--border-color, #e5e5e5);
        }
        .tool-details-fields th {
            width: 40%;
            font-weight: 600;
            white-space: nowrap;
        }
        .tool-details-fields code {
            direction: ltr;
            unicode-bidi: plaintext;
            overflow-wrap: anywhere;
            display: inline-block;
        }
        .tool-details-note {
            font-size: 0.9em;
            color: var(--muted-color, #666);
            margin-top: 6px;
        }
        .tool-details-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 20px;
        }
        .tool-details-actions form {
            margin: 0;
        }
        .tool-details-legend {
            margin: 0;
            padding-inline-start: 20px;
        }
        .tool-details-legend li {
            margin-bottom: 6px;
        }
        .tool-details-activation-form {
            margin-top: 10px;
        }
    </style>

    <div class="tool-details-grid">
        {{-- Identity --}}
        <div class="tool-details-section table-card">
            <h3>{{ __('app.analysis_tools_details_section_identity') }}</h3>
            <table class="tool-details-fields">
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_name') }}</th>
                    <td>{{ $tool->name }}</td>
                </tr>
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_key') }}</th>
                    <td><code>{{ $tool->key }}</code></td>
                </tr>
            </table>
        </div>

        {{-- Activation --}}
        <div class="tool-details-section table-card">
            <h3>{{ __('app.analysis_tools_details_section_activation') }}</h3>
            <span class="status-badge" data-status="{{ $tool->is_enabled ? 'enabled' : 'disabled' }}">
                {{ $tool->is_enabled ? __('app.analysis_tools_enabled_yes') : __('app.analysis_tools_enabled_no') }}
            </span>

            @if ($tool->is_enabled)
                <form method="POST" action="{{ route('admin.analysis-tools.activation', $tool) }}"
                      class="tool-details-activation-form"
                      data-confirm="{{ __('app.analysis_tools_activation_disable_confirm') }}">
                    @csrf
                    <input type="hidden" name="enabled" value="0">
                    <button type="submit" class="btn-secondary">{{ __('app.analysis_tools_activation_disable_button') }}</button>
                </form>
            @else
                <form method="POST" action="{{ route('admin.analysis-tools.activation', $tool) }}" class="tool-details-activation-form">
                    @csrf
                    <input type="hidden" name="enabled" value="1">
                    <button type="submit" class="btn-primary">{{ __('app.analysis_tools_activation_enable_button') }}</button>
                </form>
            @endif
        </div>

        {{-- Configuration --}}
        <div class="tool-details-section table-card">
            <h3>{{ __('app.analysis_tools_details_section_configuration') }}</h3>
            @if (! $configValid)
                <span class="status-badge" data-status="invalid">{{ __('app.analysis_tools_details_config_invalid') }}</span>
            @elseif ($configValidButUnavailable)
                <span class="status-badge" data-status="caution">{{ __('app.analysis_tools_details_config_valid_but_unavailable') }}</span>
            @else
                <span class="status-badge" data-status="valid">{{ __('app.analysis_tools_details_config_valid') }}</span>
            @endif
            <table class="tool-details-fields">
                @if ($isDocker)
                    <tr>
                        <th>{{ __('app.analysis_tools_details_field_docker_image') }}</th>
                        <td>
                            {{ $tool->docker_image !== null
                                ? __('app.analysis_tools_details_config_condition_docker_image_set')
                                : __('app.analysis_tools_details_config_condition_docker_image_missing') }}
                        </td>
                    </tr>
                @else
                    <tr>
                        <th>{{ __('app.analysis_tools_details_field_command') }}</th>
                        <td>
                            {{ $resolvedExecutablePath !== null
                                ? __('app.analysis_tools_details_config_condition_executable_set')
                                : __('app.analysis_tools_details_config_condition_executable_missing') }}
                        </td>
                    </tr>
                @endif
            </table>
            @unless ($configValid)
                <p class="tool-details-note">
                    {{ $isDocker
                        ? __('app.analysis_tools_details_config_reason_docker')
                        : __('app.analysis_tools_details_config_reason_local') }}
                </p>
            @endunless
        </div>

        {{-- Detection & availability --}}
        <div class="tool-details-section table-card">
            <h3>{{ __('app.analysis_tools_details_section_detection') }}</h3>
            <span class="status-badge" data-status="{{ $notChecked ? 'not-checked' : $status }}">
                @if ($notChecked)
                    {{ __('app.analysis_tools_details_not_checked') }}
                @elseif ($status === \App\Models\AnalysisTool::STATUS_AVAILABLE)
                    {{ __('app.analysis_tools_details_detected_yes') }}
                @else
                    {{ __('app.analysis_tools_details_detected_no') }}
                @endif
            </span>
            <table class="tool-details-fields">
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_last_status') }}</th>
                    <td>{{ __('app.analysis_tools_status_'.$status) }}</td>
                </tr>
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_last_version') }}</th>
                    <td>{!! $tool->last_checked_version !== null ? '<code>'.e($tool->last_checked_version).'</code>' : '—' !!}</td>
                </tr>
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_last_checked_at') }}</th>
                    <td>{{ $tool->last_checked_at?->toDateTimeString() ?? '—' }}</td>
                </tr>
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_exit_code') }}</th>
                    <td>{{ __('app.analysis_tools_details_not_available') }}</td>
                </tr>
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_reason') }}</th>
                    <td>{{ __('app.analysis_tools_details_reason_'.$reasonKey) }}</td>
                </tr>
                @if ($suggestionKey !== null)
                    <tr>
                        <th>{{ __('app.analysis_tools_details_field_suggestion') }}</th>
                        <td>{{ __('app.analysis_tools_details_suggestion_'.$suggestionKey) }}</td>
                    </tr>
                @endif
            </table>
        </div>

        {{-- Execution configuration --}}
        <div class="tool-details-section table-card">
            <h3>{{ __('app.analysis_tools_details_section_execution') }}</h3>
            <table class="tool-details-fields">
                <tr>
                    <th>{{ __('app.analysis_tools_col_driver') }}</th>
                    <td>{{ __('app.analysis_tools_driver_'.$tool->execution_driver) }}</td>
                </tr>
                @if ($isDocker)
                    <tr>
                        <th>{{ __('app.analysis_tools_details_field_docker_image') }}</th>
                        <td>{!! $tool->docker_image !== null ? '<code>'.e($tool->docker_image).'</code>' : e(__('app.analysis_tools_details_not_available')) !!}</td>
                    </tr>
                    <tr>
                        <th>{{ __('app.analysis_tools_details_field_resolved_path') }}</th>
                        <td>{{ __('app.analysis_tools_details_resolved_path_docker_note') }}</td>
                    </tr>
                @else
                    <tr>
                        <th>{{ __('app.analysis_tools_details_field_command') }}</th>
                        <td>{!! $tool->executable_path !== null ? '<code>'.e($tool->executable_path).'</code>' : e(__('app.analysis_tools_details_not_available')) !!}</td>
                    </tr>
                    <tr>
                        <th>{{ __('app.analysis_tools_details_field_resolved_path') }}</th>
                        <td>{!! $resolvedExecutablePath !== null ? '<code>'.e($resolvedExecutablePath).'</code>' : e(__('app.analysis_tools_details_not_available')) !!}</td>
                    </tr>
                @endif
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_version_command') }}</th>
                    <td>{!! $tool->version_command !== null ? '<code>'.e($tool->version_command).'</code>' : e(__('app.analysis_tools_details_not_available')) !!}</td>
                </tr>
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_working_dir') }}</th>
                    <td>{{ __('app.analysis_tools_details_not_available') }}</td>
                </tr>
                <tr>
                    <th>{{ __('app.analysis_tools_details_field_timeout') }}</th>
                    <td>{{ $tool->default_timeout_seconds }}s</td>
                </tr>
            </table>
            <p class="tool-details-note">{{ __('app.analysis_tools_details_working_dir_note') }}</p>
        </div>

        {{-- Final readiness (kept visually and logically separate) --}}
        <div class="tool-details-section table-card">
            <h3>{{ __('app.analysis_tools_details_section_readiness') }}</h3>
            <span class="status-badge" data-status="{{ $ready ? 'ready' : 'not-ready' }}">
                {{ $ready ? __('app.analysis_tools_details_ready_yes') : __('app.analysis_tools_details_ready_no') }}
            </span>
            <p class="tool-details-note">{{ __('app.analysis_tools_details_readiness_explanation') }}</p>
            @if ($notChecked)
                <p class="tool-details-note">{{ __('app.analysis_tools_details_readiness_not_checked_note') }}</p>
            @endif
        </div>

        {{-- Queue Worker context — separate, never mixed into tool detection --}}
        <div class="tool-details-section table-card">
            <h3>{{ __('app.analysis_tools_details_section_worker') }}</h3>
            <p>
                {{ __('app.analysis_tools_details_worker_status_label') }}:
                <span class="status-badge" data-queue-worker-status="{{ $workerStatus }}">
                    {{ __('app.queue_worker_status_'.$workerStatus) }}
                </span>
            </p>
            <p class="tool-details-note">{{ __('app.analysis_tools_details_worker_note_1') }}</p>
            <p class="tool-details-note">{{ __('app.analysis_tools_details_worker_note_2') }}</p>
        </div>
    </div>

    <div class="tool-details-actions">
        <form method="POST" action="{{ route('admin.analysis-tools.recheck', $tool) }}">
            @csrf
            <button type="submit" class="btn-primary">{{ __('app.analysis_tools_details_recheck_button') }}</button>
        </form>
        <a href="{{ route('admin.analysis-tools.index') }}" class="btn-secondary">{{ __('app.analysis_tools_details_back') }}</a>
    </div>

    <script>
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (form.matches('form[data-confirm]')) {
                if (!window.confirm(form.getAttribute('data-confirm'))) {
                    event.preventDefault();
                }
            }
        });
    </script>
@endsection
