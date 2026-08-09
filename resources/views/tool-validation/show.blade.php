@extends('layouts.app')

@section('title', $benchmark->name)

@section('content')
    <div class="page-head">
        <div>
            <h2>{{ $benchmark->name }}</h2>
            <p class="page-description">
                <a href="{{ route('tool-validation.index') }}">&larr; {{ __('app.tool_validation_title') }}</a>
            </p>
        </div>
    </div>

    @if ($reports->isEmpty())
        <p class="contract-empty-note">{{ __('app.tool_validation_no_reports_yet') }}</p>
    @endif

    @foreach ($reports as $report)
        <div class="summary-card" data-tool-validation-report data-tool-key="{{ $report->tool->key }}">
            <h3>{{ __('app.tool_validation_report_tool') }}: {{ $report->tool->name }}</h3>
            <ul class="summary-list">
                <li><span>{{ __('app.tool_validation_report_generated_at') }}</span><span>{{ $report->generated_at->format('Y-m-d H:i') }}</span></li>
            </ul>

            <table>
                <thead>
                    <tr>
                        <th></th>
                        <th>{{ __('app.tool_validation_report_precision') }}</th>
                        <th>{{ __('app.tool_validation_report_recall') }}</th>
                        <th>{{ __('app.tool_validation_report_f1') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>{{ __('app.tool_validation_report_macro') }}</td>
                        <td>{{ $report->macro_precision !== null ? round($report->macro_precision, 3) : __('app.tool_validation_report_not_available') }}</td>
                        <td>{{ $report->macro_recall !== null ? round($report->macro_recall, 3) : __('app.tool_validation_report_not_available') }}</td>
                        <td>{{ $report->macro_f1 !== null ? round($report->macro_f1, 3) : __('app.tool_validation_report_not_available') }}</td>
                    </tr>
                    <tr>
                        <td>{{ __('app.tool_validation_report_micro') }}</td>
                        <td>{{ $report->micro_precision !== null ? round($report->micro_precision, 3) : __('app.tool_validation_report_not_available') }}</td>
                        <td>{{ $report->micro_recall !== null ? round($report->micro_recall, 3) : __('app.tool_validation_report_not_available') }}</td>
                        <td>{{ $report->micro_f1 !== null ? round($report->micro_f1, 3) : __('app.tool_validation_report_not_available') }}</td>
                    </tr>
                    @php $weighted = $report->metrics['overall']['weighted'] ?? []; @endphp
                    <tr>
                        <td>{{ __('app.tool_validation_report_weighted') }}</td>
                        <td>{{ isset($weighted['precision']) ? round($weighted['precision'], 3) : __('app.tool_validation_report_not_available') }}</td>
                        <td>{{ isset($weighted['recall']) ? round($weighted['recall'], 3) : __('app.tool_validation_report_not_available') }}</td>
                        <td>{{ isset($weighted['f1']) ? round($weighted['f1'], 3) : __('app.tool_validation_report_not_available') }}</td>
                    </tr>
                </tbody>
            </table>

            <h4>{{ __('app.tool_validation_per_category_title') }}</h4>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.tool_validation_col_category') }}</th>
                        <th>TP</th><th>FP</th><th>FN</th><th>TN</th>
                        <th>{{ __('app.tool_validation_report_precision') }}</th>
                        <th>{{ __('app.tool_validation_report_recall') }}</th>
                        <th>{{ __('app.tool_validation_report_f1') }}</th>
                        <th>{{ __('app.tool_validation_col_support') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report->metrics['per_category'] ?? [] as $categoryCode => $row)
                        <tr>
                            <td>{{ $categoryCode }}</td>
                            <td>{{ $row['tp'] }}</td>
                            <td>{{ $row['fp'] }}</td>
                            <td>{{ $row['fn'] }}</td>
                            <td>{{ $row['tn'] }}</td>
                            <td>{{ $row['precision'] !== null ? round($row['precision'], 3) : __('app.tool_validation_report_not_available') }}</td>
                            <td>{{ $row['recall'] !== null ? round($row['recall'], 3) : __('app.tool_validation_report_not_available') }}</td>
                            <td>{{ $row['f1'] !== null ? round($row['f1'], 3) : __('app.tool_validation_report_not_available') }}</td>
                            <td>{{ $row['support'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="contract-download-row">
                <a href="{{ route('tool-validation.download-json', $report) }}" class="btn-secondary">{{ __('app.tool_validation_download_json') }}</a>
                <a href="{{ route('tool-validation.download-csv', $report) }}" class="btn-secondary">{{ __('app.tool_validation_download_csv') }}</a>
            </div>
        </div>
    @endforeach

    @if ($failedContractRuns->isNotEmpty())
        <div class="summary-card">
            <h3>{{ __('app.tool_validation_failed_contracts_title') }}</h3>
            <table>
                <thead>
                    <tr>
                        <th>{{ __('app.tool_validation_report_tool') }}</th>
                        <th>{{ __('app.tool_validation_col_contract') }}</th>
                        <th>{{ __('app.tool_validation_col_reason') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($failedContractRuns as $failure)
                        <tr>
                            <td>{{ $failure['tool'] }}</td>
                            <td>{{ $failure['external_id'] }}</td>
                            <td>{{ $failure['failure_category'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
