@extends('layouts.app')

@section('title', __('app.nav_export'))

@section('content')

    <div class="page-head">
        <div>
            <h2>{{ __('app.page_export_title') }}</h2>
            <p class="page-description">{{ __('app.page_export_description') }}</p>
        </div>
    </div>

    @error('merge')
        <div class="collect-error-banner">{{ $message }}</div>
    @enderror

    @if ($lastExport)
        <div class="summary-card">
            <h3>{{ __('app.summary_last_export') }}</h3>
            <ul class="summary-list">
                <li>
                    <span>{{ optional($lastExport->dataset)->name ?? '—' }} (#{{ $lastExport->dataset_id }})</span>
                    <span>{{ strtoupper($lastExport->format) }} — {{ $lastExport->exported_at->format('Y-m-d H:i') }}</span>
                </li>
            </ul>
        </div>
    @endif

    <div class="merge-toggle-bar" id="mergeToggleBar">
        <button type="button" class="btn-secondary" id="enterMergeModeButton">{{ __('app.merged_export_enter_button') }}</button>
    </div>

    <form method="POST" action="{{ route('export.merged.csv') }}" id="mergeExportForm" class="merge-action-bar" hidden>
        @csrf

        <div class="merge-action-bar-row">
            <button type="button" class="btn-secondary" id="selectPageButton">{{ __('app.merged_export_select_page_button') }}</button>
            <button type="button" class="btn-secondary" id="deselectPageButton">{{ __('app.merged_export_deselect_page_button') }}</button>
            <button type="button" class="btn-secondary" id="selectAllReadyButton" data-url="{{ route('export.merged.select-all-ready') }}">
                {{ __('app.merged_export_select_all_ready_button') }}
            </button>
        </div>

        <div class="merge-action-bar-row merge-action-bar-summary">
            <span>{{ __('app.merged_export_selected_label') }}: <strong id="mergeSelectedCount">0</strong></span>
            <span>{{ __('app.merged_export_total_contracts_label') }}: <strong id="mergeTotalContracts">0</strong></span>

            <label class="merge-policy-field">
                <span>{{ __('app.merged_export_policy_label') }}</span>
                <select name="deduplication_policy" id="mergePolicySelect">
                    <option value="address" selected>{{ __('app.merged_export_policy_address') }}</option>
                    <option value="source_hash">{{ __('app.merged_export_policy_source_hash') }}</option>
                    <option value="bytecode_hash">{{ __('app.merged_export_policy_bytecode_hash') }}</option>
                    <option value="keep_all">{{ __('app.merged_export_policy_keep_all') }}</option>
                </select>
            </label>
        </div>

        <div class="merge-action-bar-row merge-action-bar-formats">
            <button type="submit" formaction="{{ route('export.merged.csv') }}" class="btn-primary merge-format-button" data-format="csv" disabled>
                {{ __('app.merged_export_format_csv') }}
            </button>
            <button type="submit" formaction="{{ route('export.merged.json') }}" class="btn-primary merge-format-button" data-format="json" disabled>
                {{ __('app.merged_export_format_json') }}
            </button>
            <button type="submit" formaction="{{ route('export.merged.zip') }}" class="btn-primary merge-format-button" data-format="zip" disabled>
                {{ __('app.merged_export_format_zip') }}
            </button>
            <button type="button" class="btn-secondary" id="cancelMergeModeButton">{{ __('app.merged_export_cancel_button') }}</button>
        </div>
    </form>

    <div class="table-card" id="exportTableCard">
        <div class="table-scroll">
            <table class="results-table" id="exportTable">
                <thead>
                    <tr>
                        <th class="merge-select-col" hidden></th>
                        <th>{{ __('app.export_col_id') }}</th>
                        <th>{{ __('app.export_col_name') }}</th>
                        <th>{{ __('app.export_col_contracts') }}</th>
                        <th>{{ __('app.export_col_status') }}</th>
                        <th>{{ __('app.export_col_completed_at') }}</th>
                        <th>{{ __('app.export_col_formats') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php
                            $dataset = $row['dataset'];
                            $summary = $row['summary'];
                            $exportable = $row['exportable'];
                        @endphp
                        <tr>
                            <td class="merge-select-col" hidden>
                                @if ($exportable)
                                    <input type="checkbox" class="merge-dataset-checkbox" form="mergeExportForm"
                                           name="dataset_ids[]" value="{{ $dataset->id }}"
                                           data-contracts-count="{{ (int) $dataset->contracts_count }}">
                                @endif
                            </td>
                            <td class="cell-muted">#{{ $dataset->id }}</td>
                            <td>{{ $dataset->name }}</td>
                            <td>{{ (int) $dataset->contracts_count }}</td>
                            <td>
                                <span class="status-badge" data-status="{{ $summary['status_key'] }}">
                                    {{ __('app.verify_status_'.$summary['status_key']) }}
                                </span>
                            </td>
                            <td>{{ optional($dataset->completed_at)->format('Y-m-d H:i') ?? '—' }}</td>
                            <td>
                                @if ($exportable)
                                    <div class="export-actions">
                                        <a href="{{ route('export.csv', $dataset) }}" class="btn-secondary export-single-action">{{ __('app.export_format_csv') }}</a>
                                        <a href="{{ route('export.json', $dataset) }}" class="btn-secondary export-single-action">{{ __('app.export_format_json') }}</a>
                                        <a href="{{ route('export.zip', $dataset) }}" class="btn-secondary export-single-action">{{ __('app.export_format_zip') }}</a>
                                    </div>
                                @else
                                    <span class="cell-muted">{{ __('app.export_not_available') }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">
                                <div class="empty-state">
                                    <h4>{{ __('app.export_empty_title') }}</h4>
                                    <p>{{ __('app.export_empty_description') }}</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <script>
        (function () {
            var toggleBar = document.getElementById('mergeToggleBar');
            var enterButton = document.getElementById('enterMergeModeButton');
            var cancelButton = document.getElementById('cancelMergeModeButton');
            var form = document.getElementById('mergeExportForm');
            var actionBar = form;
            var exportTableCard = document.getElementById('exportTableCard');
            var selectCols = document.querySelectorAll('.merge-select-col');
            var checkboxes = Array.prototype.slice.call(document.querySelectorAll('.merge-dataset-checkbox'));
            var selectedCountEl = document.getElementById('mergeSelectedCount');
            var totalContractsEl = document.getElementById('mergeTotalContracts');
            var formatButtons = Array.prototype.slice.call(document.querySelectorAll('.merge-format-button'));
            var selectPageButton = document.getElementById('selectPageButton');
            var deselectPageButton = document.getElementById('deselectPageButton');
            var selectAllReadyButton = document.getElementById('selectAllReadyButton');
            var policySelect = document.getElementById('mergePolicySelect');
            var startingLabel = @json(__('app.merged_export_starting_label'));
            var noSelectionMessage = @json(__('app.merged_export_error_no_selection'));

            function setMergeMode(active) {
                if (toggleBar) toggleBar.hidden = active;
                if (actionBar) actionBar.hidden = !active;
                selectCols.forEach(function (col) { col.hidden = !active; });

                if (exportTableCard) {
                    exportTableCard.classList.toggle('merge-mode-active', active);
                }

                if (!active) {
                    checkboxes.forEach(function (cb) { cb.checked = false; });
                    updateSummary();
                }
            }

            function updateSummary() {
                var selected = checkboxes.filter(function (cb) { return cb.checked; });
                var total = selected.reduce(function (sum, cb) {
                    return sum + (parseInt(cb.getAttribute('data-contracts-count'), 10) || 0);
                }, 0);

                if (selectedCountEl) selectedCountEl.textContent = selected.length;
                if (totalContractsEl) totalContractsEl.textContent = total;

                formatButtons.forEach(function (btn) { btn.disabled = selected.length === 0; });
            }

            if (enterButton) {
                enterButton.addEventListener('click', function () { setMergeMode(true); });
            }
            if (cancelButton) {
                cancelButton.addEventListener('click', function () { setMergeMode(false); });
            }

            checkboxes.forEach(function (cb) {
                cb.addEventListener('change', updateSummary);
            });

            if (selectPageButton) {
                selectPageButton.addEventListener('click', function () {
                    checkboxes.forEach(function (cb) { cb.checked = true; });
                    updateSummary();
                });
            }

            if (deselectPageButton) {
                deselectPageButton.addEventListener('click', function () {
                    checkboxes.forEach(function (cb) { cb.checked = false; });
                    updateSummary();
                });
            }

            // Real server round-trip — every currently-exportable dataset
            // system-wide, not just the rows already in this page's DOM.
            if (selectAllReadyButton) {
                selectAllReadyButton.addEventListener('click', function () {
                    var url = selectAllReadyButton.getAttribute('data-url');
                    var csrf = form.querySelector('input[name="_token"]').value;

                    selectAllReadyButton.disabled = true;

                    fetch(url, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }
                    })
                        .then(function (response) { return response.json(); })
                        .then(function (data) {
                            var readyIds = (data.dataset_ids || []).map(String);

                            checkboxes.forEach(function (cb) {
                                cb.checked = readyIds.indexOf(cb.value) !== -1;
                            });

                            if (selectedCountEl) selectedCountEl.textContent = data.datasets_count;
                            if (totalContractsEl) totalContractsEl.textContent = data.contracts_total;
                            formatButtons.forEach(function (btn) { btn.disabled = data.datasets_count === 0; });
                        })
                        .finally(function () {
                            selectAllReadyButton.disabled = false;
                        });
                });
            }

            // Arrived here via "تصدير جميع الدفعات" from a completed
            // Import Session (resources/views/import-sessions/show.blade.php)
            // — the URL already carries ?dataset_ids[]=...; auto-enter
            // merge mode and pre-check exactly those datasets, but never
            // start a download automatically (the user still picks a
            // format/policy).
            (function preselectFromQueryString() {
                var params = new URLSearchParams(window.location.search);
                var preselected = params.getAll('dataset_ids[]');

                if (preselected.length === 0) {
                    return;
                }

                setMergeMode(true);

                checkboxes.forEach(function (cb) {
                    cb.checked = preselected.indexOf(cb.value) !== -1;
                });

                updateSummary();
            })();

            if (form) {
                form.addEventListener('submit', function (event) {
                    var anyChecked = checkboxes.some(function (cb) { return cb.checked; });

                    if (!anyChecked) {
                        event.preventDefault();
                        window.alert(noSelectionMessage);

                        return;
                    }

                    var clicked = event.submitter;

                    formatButtons.forEach(function (btn) {
                        btn.disabled = true;
                    });

                    if (clicked) {
                        clicked.dataset.originalText = clicked.textContent;
                        clicked.textContent = startingLabel;
                    }

                    // A merged download is a normal (non-AJAX) form
                    // submission — the browser stays on this page and
                    // simply starts a file download, so there is no
                    // reliable "download finished" JS event to re-enable
                    // the buttons on. Re-enable after a short delay instead
                    // of leaving them disabled forever if something fails
                    // silently.
                    setTimeout(function () {
                        formatButtons.forEach(function (btn) {
                            btn.disabled = checkboxes.filter(function (cb) { return cb.checked; }).length === 0;
                        });
                        if (clicked && clicked.dataset.originalText) {
                            clicked.textContent = clicked.dataset.originalText;
                        }
                    }, 4000);
                });
            }
        })();
    </script>

@endsection
