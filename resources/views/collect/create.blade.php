@extends('layouts.app')

@section('title', __('app.nav_collect'))

@section('content')
    <div class="collect-page">

        <div class="page-head">
            <div>
                <h2>{{ __('app.page_collect_title') }}</h2>
                <p class="page-description">{{ __('app.page_collect_description') }}</p>
            </div>
        </div>

        @if (($queueWorkerUiStatus['status'] ?? null) !== 'healthy')
            @include('partials.queue-worker-status-card')
        @endif

        @if ($activeDataset)
            @php
                $activeTarget = max((int) $activeDataset->target_count, 0);
                $activeCollected = max((int) $activeDataset->contracts_count, 0);
                $activePercent = $activeTarget > 0
                    ? (int) min(100, floor($activeCollected / $activeTarget * 100))
                    : 0;
                $activeProgressOf = str_replace(
                    ['{collected}', '{target}'],
                    [$activeCollected, $activeTarget],
                    __('app.collect_progress_of')
                );
            @endphp

            <div class="active-run-card">
                <div class="active-run-head">
                    <div class="active-run-identity">
                        <span class="active-run-name">{{ $activeDataset->name }}</span>
                        <span class="active-run-id">#{{ $activeDataset->id }}</span>
                    </div>
                    <span class="status-badge" data-status="{{ $activeDataset->status }}">
                        {{ __('app.status_'.$activeDataset->status) }}
                    </span>
                </div>

                <div class="active-run-body">
                    <div class="active-run-progress">
                        <div class="progress-bar-head">
                            <span class="progress-bar-title">{{ $activeProgressOf }}</span>
                            <span class="progress-percent-label">{{ $activePercent }}%</span>
                        </div>
                        <div class="progress-bar-track">
                            <div class="progress-bar-fill" style="width: {{ $activePercent }}%"></div>
                        </div>
                        <p class="progress-of-label">
                            {{ __('app.collect_last_update_label') }}:
                            {{ optional($activeDataset->updated_at)->format('Y-m-d H:i:s') ?? __('app.collect_last_update_never') }}
                        </p>
                    </div>

                    <a href="{{ route('collect.show', $activeDataset) }}" class="btn-primary active-run-action">
                        {{ __('app.collect_continue_button') }}
                    </a>
                </div>
            </div>
        @endif

        @php
            // If the previous request was a failed ZIP-import attempt (or
            // carried an old("import_name") value from one), re-render the
            // page with that source section active instead of silently
            // falling back to "blocks" and hiding the very errors the user
            // needs to see.
            $importSourceActive = $errors->has('dataset_zip') || $errors->has('import') || $errors->has('import_name') || old('import_name') !== null;
        @endphp

        <div class="collect-create-card">
            <h3>{{ __('app.collect_new_draft_title') }}</h3>

            @if (session('status') === 'draft-deleted')
                <p class="form-success">{{ __('app.collect_flash_draft_deleted') }}</p>
            @endif

            @error('collector')
                <div class="collect-error-banner">{{ $message }}</div>
            @enderror

            @if (session('status') === 'zip-already-imported' && session('duplicateSession'))
                @php($duplicateSession = session('duplicateSession'))
                <div class="collect-error-banner duplicate-session-banner">
                    <p>{{ __('app.import_zip_already_imported_message') }}</p>
                    <ul class="duplicate-session-info">
                        <li>
                            <span>{{ __('app.import_zip_duplicate_session_number_label') }}</span>
                            <span>#{{ $duplicateSession['id'] }}</span>
                        </li>
                        <li>
                            <span>{{ __('app.import_zip_duplicate_session_date_label') }}</span>
                            <span>
                                {{ $duplicateSession['completed_at']
                                    ? \Illuminate\Support\Carbon::parse($duplicateSession['completed_at'])->format('Y-m-d H:i')
                                    : __('app.collect_value_not_available') }}
                            </span>
                        </li>
                        <li>
                            <span>{{ __('app.import_zip_duplicate_session_imported_label') }}</span>
                            <span>{{ $duplicateSession['imported_count'] }}</span>
                        </li>
                    </ul>
                    <a href="{{ $duplicateSession['show_url'] }}" class="btn-secondary">
                        {{ __('app.import_zip_view_previous_session_button') }}
                    </a>
                </div>
            @endif

            <div class="collect-source-card">
                <span class="collect-source-title">{{ __('app.collect_source_label') }}</span>
                <div class="collect-source-options" role="radiogroup">
                    <label class="collect-radio-option">
                        <input type="radio" name="collect_source" value="blocks" id="sourceBlocks"
                               {{ $importSourceActive ? '' : 'checked' }}>
                        <span>{{ __('app.collect_source_blocks') }}</span>
                    </label>
                    <label class="collect-radio-option">
                        <input type="radio" name="collect_source" value="import_dataset" id="sourceImportDataset"
                               {{ $importSourceActive ? 'checked' : '' }}>
                        <span>{{ __('app.collect_source_import_dataset') }}</span>
                    </label>
                    <label class="collect-radio-option collect-radio-disabled">
                        <input type="radio" name="collect_source" value="import_addresses" disabled>
                        <span>
                            {{ __('app.collect_source_import_addresses') }}
                            <span class="coming-soon-badge">{{ __('app.collect_source_coming_soon') }}</span>
                        </span>
                    </label>
                    <label class="collect-radio-option collect-radio-disabled">
                        <input type="radio" name="collect_source" value="import_blocks" disabled>
                        <span>
                            {{ __('app.collect_source_import_blocks') }}
                            <span class="coming-soon-badge">{{ __('app.collect_source_coming_soon') }}</span>
                        </span>
                    </label>
                </div>
            </div>

            <div id="sourceSectionBlocks" @if ($importSourceActive) hidden @endif>
            <form method="POST" action="{{ route('collect.store') }}" class="collect-form-stack">
                @csrf

                <div class="collect-create-grid">
                    <label class="form-field">
                        <span>{{ __('app.collect_form_name_label') }}</span>
                        <input type="text" name="name" value="{{ old('name') }}" maxlength="255"
                               placeholder="{{ __('app.collect_form_name_placeholder') }}" required>
                        @error('name')
                            <span class="form-error">{{ $message }}</span>
                        @enderror
                    </label>

                    <label class="form-field">
                        <span>
                            {{ __('app.collect_form_count_label') }}
                            <span class="form-label-note">{{ __('app.collect_form_count_max_note', ['max' => $maxTargetCount]) }}</span>
                        </span>
                        <input type="number" name="target_count" value="{{ old('target_count') }}" min="1" max="{{ $maxTargetCount }}" required>
                        @error('target_count')
                            <span class="form-error">{{ $message }}</span>
                        @enderror
                    </label>
                </div>

                <div class="collect-source-card">
                    <div class="collect-start-mode-options" role="radiogroup">
                        <span class="collect-source-subtitle">{{ __('app.collect_start_mode_label') }}</span>

                        <label class="collect-radio-option">
                            <input type="radio" name="start_mode" value="continue"
                                   {{ old('start_mode', 'continue') === 'continue' ? 'checked' : '' }}>
                            <span>
                                {{ __('app.collect_start_mode_continue') }}
                                @if ($continuePreview !== null)
                                    <span class="form-hint">{{ __('app.collect_start_block_preview', ['block' => $continuePreview]) }}</span>
                                @endif
                            </span>
                        </label>
                        <label class="collect-radio-option">
                            <input type="radio" name="start_mode" value="restart"
                                   {{ old('start_mode') === 'restart' ? 'checked' : '' }}>
                            <span>
                                {{ __('app.collect_start_mode_restart') }}
                                @if ($restartPreview !== null)
                                    <span class="form-hint">{{ __('app.collect_start_block_preview', ['block' => $restartPreview]) }}</span>
                                @endif
                            </span>
                        </label>
                        <label class="collect-radio-option">
                            <input type="radio" name="start_mode" value="custom" id="startModeCustomRadio"
                                   {{ old('start_mode') === 'custom' ? 'checked' : '' }}>
                            <span>{{ __('app.collect_start_mode_custom') }}</span>
                        </label>
                        @error('start_mode')
                            <span class="form-error">{{ $message }}</span>
                        @enderror

                        <label class="form-field collect-custom-block-field" id="customBlockField"
                               @if (old('start_mode') !== 'custom') hidden @endif>
                            <span>{{ __('app.collect_custom_block_label') }}</span>
                            <input type="number" name="custom_start_block" id="customStartBlockInput" min="1" value="{{ old('custom_start_block') }}">
                            @error('custom_start_block')
                                <span class="form-error">{{ $message }}</span>
                            @enderror
                        </label>
                    </div>

                    {{--
                        Read-only summary of what the block-scan starting
                        point actually resolves to. Every value here comes
                        from CollectorStartPointService::preview() (already
                        computed above, by CollectorController::create() —
                        no network call happens on this page, and none is
                        triggered by the JS below either: it only switches
                        between these three already-known values as the user
                        changes start_mode or types a custom block.
                    --}}
                    <div class="collect-start-summary">
                        <div class="collect-start-summary-row">
                            <span>{{ __('app.collect_summary_latest_block') }}</span>
                            <span>{{ __('app.collect_value_not_available') }}</span>
                        </div>
                        <div class="collect-start-summary-row">
                            <span>{{ __('app.collect_summary_initial_start_block') }}</span>
                            <span>{{ $restartPreview !== null ? $restartPreview : __('app.collect_value_not_available') }}</span>
                        </div>
                        <div class="collect-start-summary-row">
                            <span>{{ __('app.collect_summary_will_start_from') }}</span>
                            <span id="startSummaryWillStartFrom"
                                  data-continue="{{ $continuePreview ?? '' }}"
                                  data-restart="{{ $restartPreview ?? '' }}"
                                  data-not-available="{{ __('app.collect_value_not_available') }}">
                                {{ __('app.collect_value_not_available') }}
                            </span>
                        </div>
                    </div>
                </div>

                <button type="submit" class="btn-primary collect-create-submit">{{ __('app.collect_form_submit') }}</button>
            </form>
            </div>

            <div id="sourceSectionImportDataset" @unless ($importSourceActive) hidden @endif>
                <form method="POST" action="{{ route('import-sessions.store') }}" class="collect-form-stack" enctype="multipart/form-data">
                    @csrf

                    <label class="form-field">
                        <span>{{ __('app.collect_form_name_label') }}</span>
                        <input type="text" name="import_name" value="{{ old('import_name') }}" maxlength="255"
                               placeholder="{{ __('app.collect_form_name_placeholder') }}" required>
                        @error('import_name')
                            <span class="form-error">{{ $message }}</span>
                        @enderror
                    </label>

                    <label class="form-field">
                        <span>{{ __('app.import_zip_field_label') }}</span>
                        <input type="file" name="dataset_zip" accept=".zip" required>
                        <span class="form-hint">{{ __('app.import_zip_field_hint') }}</span>
                        @error('dataset_zip')
                            <span class="form-error">{{ $message }}</span>
                        @enderror
                    </label>

                    @error('import')
                        <div class="collect-error-banner">{{ $message }}</div>
                    @enderror

                    @if (auth()->check() && auth()->user()->isActiveAdmin())
                        <label class="collect-radio-option">
                            <input type="checkbox" name="force_rescan" value="1" {{ old('force_rescan') ? 'checked' : '' }}>
                            <span>{{ __('app.import_zip_force_rescan_label') }}</span>
                        </label>
                    @endif

                    <button type="submit" class="btn-primary collect-create-submit">{{ __('app.import_zip_submit_button') }}</button>
                </form>
            </div>
        </div>

        <script>
            (function () {
                var sourceRadios = document.querySelectorAll('input[name="collect_source"]');
                var sectionBlocks = document.getElementById('sourceSectionBlocks');
                var sectionImportDataset = document.getElementById('sourceSectionImportDataset');

                function syncSourceSections() {
                    var selected = document.querySelector('input[name="collect_source"]:checked');
                    var value = selected ? selected.value : 'blocks';

                    if (sectionBlocks) {
                        sectionBlocks.hidden = value !== 'blocks';
                    }
                    if (sectionImportDataset) {
                        sectionImportDataset.hidden = value !== 'import_dataset';
                    }
                }

                sourceRadios.forEach(function (radio) {
                    radio.addEventListener('change', syncSourceSections);
                });
            })();
        </script>

        <script>
            (function () {
                var radios = document.querySelectorAll('input[name="start_mode"]');
                var customField = document.getElementById('customBlockField');
                var customInput = document.getElementById('customStartBlockInput');
                var willStartFrom = document.getElementById('startSummaryWillStartFrom');

                function syncCustomBlockField() {
                    var selected = document.querySelector('input[name="start_mode"]:checked');
                    if (customField) {
                        customField.hidden = !selected || selected.value !== 'custom';
                    }
                }

                // Never makes a network call — only switches between the
                // continue/restart preview values already rendered into
                // data-continue/data-restart above, or mirrors whatever the
                // user has typed into the custom block field.
                function syncWillStartFrom() {
                    if (!willStartFrom) {
                        return;
                    }

                    var selected = document.querySelector('input[name="start_mode"]:checked');
                    var mode = selected ? selected.value : 'continue';
                    var notAvailable = willStartFrom.getAttribute('data-not-available');
                    var value = notAvailable;

                    if (mode === 'custom') {
                        value = (customInput && customInput.value !== '') ? customInput.value : notAvailable;
                    } else if (mode === 'restart') {
                        var restart = willStartFrom.getAttribute('data-restart');
                        value = restart !== '' ? restart : notAvailable;
                    } else {
                        var cont = willStartFrom.getAttribute('data-continue');
                        value = cont !== '' ? cont : notAvailable;
                    }

                    willStartFrom.textContent = value;
                }

                radios.forEach(function (radio) {
                    radio.addEventListener('change', function () {
                        syncCustomBlockField();
                        syncWillStartFrom();
                    });
                });

                if (customInput) {
                    customInput.addEventListener('input', syncWillStartFrom);
                }

                syncWillStartFrom();
            })();
        </script>

        <div class="table-card collect-drafts-card">
            <h3>{{ __('app.collect_drafts_title') }}</h3>

            @if ($drafts->isEmpty())
                <p class="cell-muted collect-drafts-empty">{{ __('app.collect_no_drafts') }}</p>
            @else
                <div class="table-scroll">
                    <table class="results-table">
                        <thead>
                            <tr>
                                <th>{{ __('app.logs_col_name') }}</th>
                                <th>{{ __('app.logs_col_target') }}</th>
                                <th>{{ __('app.logs_col_created_at') }}</th>
                                <th>{{ __('app.col_actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($drafts as $draft)
                                <tr>
                                    <td>
                                        {{ $draft->name }} <span class="draft-row-id">#{{ $draft->id }}</span>
                                    </td>
                                    <td>{{ (int) $draft->target_count }}</td>
                                    <td>{{ optional($draft->created_at)->format('Y-m-d H:i') }}</td>
                                    <td>
                                        <div class="draft-row-actions">
                                            <form method="POST" action="{{ route('collect.start', $draft) }}" class="draft-inline-form">
                                                @csrf
                                                <button type="submit" class="btn-primary"
                                                        @if ($activeDataset) disabled title="{{ __('app.collect_start_disabled_reason') }}" @endif>
                                                    {{ __('app.collect_form_submit') }}
                                                </button>
                                            </form>

                                            <a href="{{ route('collect.edit', $draft) }}" class="btn-secondary">{{ __('app.collect_edit_button') }}</a>

                                            <form method="POST" action="{{ route('collect.destroy', $draft) }}" class="draft-inline-form"
                                                  data-confirm="{{ __('app.collect_delete_confirm') }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-danger">{{ __('app.collect_delete_button') }}</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <script>
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (form.matches('.draft-inline-form[data-confirm]')) {
                if (!window.confirm(form.getAttribute('data-confirm'))) {
                    event.preventDefault();
                }
            }
        });
    </script>
@endsection
