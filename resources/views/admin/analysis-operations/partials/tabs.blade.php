{{-- Shared three-tab nav for the whole "عمليات التحليل" page (see
Admin\AnalysisOperationsController's own class docblock). $activeTab is
passed in by each of the three parent views — never computed here, so each
view stays a normal, bookmarkable GET route rather than a client-side-only
tab switch. --}}
<div class="tab-nav" role="tablist">
    <a href="{{ route('admin.analysis-operations.index') }}"
       class="tab-nav-link @if(($activeTab ?? null) === 'new') is-active @endif"
       role="tab" @if(($activeTab ?? null) === 'new') aria-current="page" @endif>
        {{ __('app.analysis_operations_tab_new') }}
    </a>
    <a href="{{ route('admin.analysis-operations.batches.index') }}"
       class="tab-nav-link @if(($activeTab ?? null) === 'batches') is-active @endif"
       role="tab" @if(($activeTab ?? null) === 'batches') aria-current="page" @endif>
        {{ __('app.analysis_operations_tab_batches') }}
    </a>
    @if (($activeTab ?? null) === 'batch-details')
        {{-- Only ever reachable from a specific batch (see "العمليات
        الجماعية" tab's own "عرض التفاصيل" links) — no generic landing
        page, so this tab is shown as active but is never itself a link. --}}
        <span class="tab-nav-link is-active" role="tab" aria-current="page">
            {{ __('app.analysis_operations_tab_batch_details') }}
        </span>
    @endif
</div>
