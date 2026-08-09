{{--
    "جودة البيانات" section — read via App\Services\QualityReportService::read()
    (never a raw file read here). Shown only for completed datasets (see
    collect/show.blade.php). The download link is available at the same
    access level as the rest of /collect (no auth); regeneration is
    admin-only, POST, CSRF-protected, rate-limited (see routes/web.php).

    Usage: @include('partials.quality-report-section', ['dataset' => $dataset, 'qualityReport' => $qualityReport])
--}}
<div class="summary-card" data-quality-report-section>
    <h3>{{ __('app.quality_report_title') }}</h3>

    <ul class="summary-list">
        <li>
            <span>{{ __('app.quality_report_schema_version') }}</span>
            <span>{{ $qualityReport['schema_version'] }}</span>
        </li>
        <li>
            <span>{{ __('app.quality_report_generated_at') }}</span>
            <span>{{ $qualityReport['dataset']['generated_at_utc'] ?? '—' }}</span>
        </li>
    </ul>

    <h4>{{ __('app.quality_report_contracts_title') }}</h4>
    <ul class="summary-list">
        <li><span>{{ __('app.quality_report_total') }}</span><span>{{ $qualityReport['contracts']['total'] }}</span></li>
        <li><span>{{ __('app.quality_report_ready') }}</span><span>{{ $qualityReport['contracts']['ready'] }}</span></li>
        <li><span>{{ __('app.quality_report_needs_review') }}</span><span>{{ $qualityReport['contracts']['needs_review'] }}</span></li>
        <li><span>{{ __('app.quality_report_rejected') }}</span><span>{{ $qualityReport['contracts']['rejected'] }}</span></li>
        <li><span>{{ __('app.quality_report_duplicates_removed') }}</span><span>{{ $qualityReport['contracts']['duplicates_removed'] }}</span></li>
    </ul>

    @if (! empty($qualityReport['missing_values']))
        <h4>{{ __('app.quality_report_missing_values_title') }}</h4>
        <ul class="summary-list">
            @foreach ($qualityReport['missing_values'] as $field => $count)
                <li><span>{{ $field }}</span><span>{{ $count }}</span></li>
            @endforeach
        </ul>
    @endif

    <h4>{{ __('app.quality_report_distributions_title') }}</h4>
    @foreach (['category', 'compiler_version', 'license', 'verification_status'] as $distributionKey)
        <p class="code-block-note">{{ __('app.quality_report_distribution_'.$distributionKey) }}</p>
        @php $distribution = $qualityReport['distributions'][$distributionKey] ?? []; @endphp
        @if (empty($distribution))
            <p class="contract-empty-note">{{ __('app.quality_report_empty_value') }}</p>
        @else
            <ul class="summary-list">
                @foreach ($distribution as $value => $count)
                    <li><span>{{ $value }}</span><span>{{ $count }}</span></li>
                @endforeach
            </ul>
        @endif
    @endforeach

    <h4>{{ __('app.quality_report_integrity_title') }}</h4>
    <ul class="summary-list">
        @foreach (['source_files', 'abi_files', 'bytecode_files'] as $integrityKey)
            @php $integrity = $qualityReport['integrity'][$integrityKey] ?? ['registered' => 0, 'present' => 0, 'missing' => 0]; @endphp
            <li>
                <span>{{ __('app.quality_report_integrity_'.$integrityKey) }}</span>
                <span>
                    {{ __('app.quality_report_integrity_registered') }}: {{ $integrity['registered'] }} ·
                    {{ __('app.quality_report_integrity_present') }}: {{ $integrity['present'] }} ·
                    {{ __('app.quality_report_integrity_missing') }}: {{ $integrity['missing'] }}
                </span>
            </li>
        @endforeach
    </ul>

    <div class="contract-download-row">
        <a href="{{ route('quality-report.download', $dataset) }}" class="btn-secondary">
            {{ __('app.quality_report_download_button') }}
        </a>

        @if (auth()->check() && auth()->user()->isActiveAdmin())
            <form method="POST" action="{{ route('admin.datasets.quality-report.regenerate', $dataset) }}"
                  data-confirm="{{ __('app.quality_report_regenerate_confirm') }}">
                @csrf
                <button type="submit" class="btn-secondary">{{ __('app.quality_report_regenerate_button') }}</button>
            </form>
        @endif
    </div>
</div>
