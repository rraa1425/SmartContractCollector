{{--
    Reusable "حذف نهائي" (permanent delete) button, shown only when the
    current user is an active admin (App\Models\User::isActiveAdmin() — the
    same auth+active+admin check EnsureUserIsAdmin enforces server-side on
    the admin.datasets.destroy route, so this view can never show a button
    the server would then reject) AND the dataset currently qualifies for
    permanent deletion (App\Services\DatasetDeletionService::canDelete()).
    This is a UX convenience only — the real protection is server-side.

    Usage: @include('partials.dataset-delete-form', ['dataset' => $dataset])
--}}
@if (auth()->check() && auth()->user()->isActiveAdmin() && app(\App\Services\DatasetDeletionService::class)->canDelete($dataset))
    @php
        $datasetDeleteConfirmMessage = str_replace(
            ['{name}', '{id}', '{status}'],
            [$dataset->name, $dataset->id, __('app.status_'.$dataset->status)],
            __('app.dataset_delete_confirm')
        );
    @endphp
    <form method="POST" action="{{ route('admin.datasets.destroy', $dataset) }}" class="draft-inline-form"
          data-confirm="{{ $datasetDeleteConfirmMessage }}">
        @csrf
        @method('DELETE')
        <button type="submit" class="btn-danger">{{ __('app.dataset_delete_button') }}</button>
    </form>
@endif
