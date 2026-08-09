{{--
    "التوثيق" (documentation) section — Schema, content Fingerprint, and
    Datasheet. Shown only for completed datasets (see collect/show.blade.php).
    Services are resolved directly here (same convention already used by
    partials.dataset-delete-form) rather than threading them through
    CollectorController, since this is read-only, derived data with no
    controller-level authorization to apply.

    Usage: @include('partials.dataset-documentation-section', ['dataset' => $dataset])
--}}
@php
    $datasetSchemaService = app(\App\Services\DatasetSchemaService::class);
    $datasetFingerprint = app(\App\Services\DatasetFingerprintService::class)->calculate($dataset);
    $datasetDatasheet = app(\App\Services\DatasetDatasheetGenerator::class)->generate($dataset);
@endphp
<div class="summary-card" data-dataset-documentation-section>
    <h3>{{ __('app.dataset_docs_title') }}</h3>

    <ul class="summary-list">
        <li>
            <span>{{ __('app.dataset_docs_schema_version') }}</span>
            <span>{{ $datasetSchemaService->version() }}</span>
        </li>
    </ul>

    <div class="contract-download-row">
        <a href="{{ route('dataset.schema.download', $dataset) }}" class="btn-secondary">
            {{ __('app.dataset_docs_schema_download_button') }}
        </a>
    </div>

    <p class="code-block-note">{{ __('app.dataset_docs_fingerprint_label') }}</p>
    <div class="join-link-copy-row">
        <input type="text" id="datasetFingerprintValue" value="{{ $datasetFingerprint }}" readonly>
        <button type="button" class="btn-secondary" data-copy-target="datasetFingerprintValue"
                data-copied-label="{{ __('app.dataset_docs_fingerprint_copied') }}">
            {{ __('app.dataset_docs_fingerprint_copy_button') }}
        </button>
    </div>

    <h4>{{ __('app.dataset_docs_datasheet_title') }}</h4>
    <pre class="code-block"><code>{{ $datasetDatasheet }}</code></pre>

    <div class="contract-download-row">
        <a href="{{ route('dataset.datasheet.download', $dataset) }}" class="btn-secondary">
            {{ __('app.dataset_docs_datasheet_download_button') }}
        </a>
    </div>
</div>
