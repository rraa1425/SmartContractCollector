@extends('layouts.app')

@section('title', $contract->contract_name ?: __('app.page_contract_title'))

@section('content')

    <div class="contract-page">

        <div class="page-head">
            <div>
                <h2>{{ $contract->contract_name ?: __('app.contract_unnamed') }}</h2>
                <p class="page-description contract-address-value">{{ $contract->address }}</p>
                <p class="page-description">
                    <a href="{{ route('results.index') }}">&larr; {{ __('app.contract_back_to_results') }}</a>
                </p>
            </div>
            <div>
                <span class="status-badge" data-status="{{ $verificationKey }}">
                    {{ __('app.verify_status_'.$verificationKey) }}
                </span>
                @if ($isActiveAdminForAnalysis)
                    @include('partials.contract-analysis-action', ['contract' => $contract, 'state' => $analysisState])
                @endif
            </div>
        </div>

        <div class="summary-card">
            <h3>{{ __('app.contract_related_dataset') }}</h3>
            <ul class="summary-list">
                <li>
                    <span>{{ __('app.contract_related_dataset') }}</span>
                    <span>
                        <a href="{{ route('collect.show', $dataset) }}">{{ $dataset->name }} (#{{ $dataset->id }})</a>
                    </span>
                </li>
            </ul>
        </div>

        <div class="summary-card">
            <h3>{{ __('app.contract_section_basic') }}</h3>
            <ul class="summary-list">
                <li>
                    <span>{{ __('app.contract_field_network') }}</span>
                    <span>{{ $contract->network ?: '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_category') }}</span>
                    <span>{{ $contract->category ?: '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_compiler') }}</span>
                    <span>{{ $contract->compiler_version ?: '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_license') }}</span>
                    <span>{{ $contract->license ?: '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_collected_at') }}</span>
                    <span>{{ $contract->collected_at_utc?->format('Y-m-d H:i') ?? '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_balance_wei') }}</span>
                    <span>{{ $contract->balance_wei ?? __('app.collect_value_not_available') }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_balance_eth') }}</span>
                    <span>{{ $balanceEth ?? __('app.collect_value_not_available') }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_transaction_count') }}</span>
                    <span>{{ $contract->transaction_count ?? __('app.collect_value_not_available') }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_creation_date') }}</span>
                    <span>{{ $contract->creation_date_utc?->format('Y-m-d H:i') ?? __('app.collect_value_not_available') }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_optimization_used') }}</span>
                    <span>
                        @if ($contract->optimization_used === null)
                            {{ __('app.collect_value_not_available') }}
                        @else
                            {{ $contract->optimization_used ? __('app.verify_report_yes') : __('app.verify_report_no') }}
                        @endif
                    </span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_proxy_status') }}</span>
                    <span>
                        @if ($contract->proxy_status === null)
                            {{ __('app.collect_value_not_available') }}
                        @else
                            {{ $contract->proxy_status ? __('app.verify_report_yes') : __('app.verify_report_no') }}
                        @endif
                    </span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_implementation_address') }}</span>
                    <span class="contract-address-value">{{ $contract->implementation_address ?? __('app.collect_value_not_available') }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_creation_block') }}</span>
                    <span>{{ $contract->creation_block ?? '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_creator_address') }}</span>
                    <span class="contract-address-value">{{ $contract->creator_address ?: '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_creation_tx') }}</span>
                    <span class="contract-hash-value">{{ $contract->creation_tx_hash ?: '—' }}</span>
                </li>
            </ul>
        </div>

        <div class="summary-card">
            <h3>{{ __('app.contract_section_hashes') }}</h3>
            <ul class="summary-list">
                <li>
                    <span>{{ __('app.contract_field_source_hash') }}</span>
                    <span class="contract-hash-value">{{ $contract->source_hash ?: '—' }}</span>
                </li>
                <li>
                    <span>{{ __('app.contract_field_bytecode_hash') }}</span>
                    <span class="contract-hash-value">{{ $contract->bytecode_hash ?: '—' }}</span>
                </li>
            </ul>
        </div>

        <div class="summary-card">
            <h3>{{ __('app.contract_section_source') }}</h3>

            @if (empty($sourceFiles))
                <p class="contract-empty-note">{{ __('app.contract_source_empty') }}</p>
            @else
                <ul class="contract-file-list">
                    @foreach ($sourceFiles as $index => $path)
                        <li class="contract-file-row">
                            <a href="{{ route('contracts.show', ['contract' => $contract, 'file' => $index]) }}"
                               class="contract-file-link {{ $selectedIndex === $index ? 'active' : '' }}">
                                {{ basename($path) }}
                            </a>
                            <a href="{{ route('contracts.source.download', ['contract' => $contract, 'index' => $index]) }}"
                               class="btn-secondary">
                                {{ __('app.contract_download_file') }}
                            </a>
                        </li>
                    @endforeach
                </ul>

                @if ($selectedIndex !== null)
                    @if ($selectedSource['error'])
                        <p class="contract-empty-note">{{ $selectedSource['error'] }}</p>
                    @else
                        <p class="code-block-note">{{ basename($sourceFiles[$selectedIndex]) }}</p>
                        <pre class="code-block"><code>{{ $selectedSource['content'] }}</code></pre>
                    @endif
                @endif
            @endif
        </div>

        <div class="summary-card">
            <h3>{{ __('app.contract_section_abi') }}</h3>

            @if ($abi['error'])
                <p class="contract-empty-note">{{ $abi['error'] }}</p>
            @else
                <pre class="code-block"><code>{{ $abi['pretty'] }}</code></pre>
                <div class="contract-download-row">
                    <a href="{{ route('contracts.abi.download', $contract) }}" class="btn-secondary">
                        {{ __('app.contract_download_abi') }}
                    </a>
                </div>
            @endif
        </div>

        <div class="summary-card">
            <h3>{{ __('app.contract_section_bytecode') }}</h3>

            @if (! $bytecode['exists'])
                <p class="contract-empty-note">{{ __('app.contract_bytecode_missing') }}</p>
            @else
                <ul class="summary-list">
                    <li>
                        <span>{{ __('app.contract_bytecode_full_length') }}</span>
                        <span>{{ $bytecode['length'] }}</span>
                    </li>
                    <li>
                        <span>{{ __('app.contract_bytecode_preview_length') }}</span>
                        <span>{{ strlen($bytecode['preview']) }}</span>
                    </li>
                </ul>
                <p class="code-block-note">{{ __('app.contract_bytecode_preview_note') }}</p>
                <pre class="code-block"><code>{{ $bytecode['preview'] }}</code></pre>
                <div class="contract-download-row">
                    <a href="{{ route('contracts.bytecode.download', $contract) }}" class="btn-secondary">
                        {{ __('app.contract_download_bytecode') }}
                    </a>
                </div>
            @endif
        </div>

    </div>

@endsection
