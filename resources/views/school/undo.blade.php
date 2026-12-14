<button type="button" class="btn icon-button flex-shrink-0" id="school-undo" title="{{ __('Undo last save') }}" aria-label="{{ __('Undo last save') }}" aria-haspopup="dialog" aria-controls="undo-dialog">
    <i class="bi bi-arrow-counterclockwise fs-5" aria-hidden="true"></i>
</button>
@push('scripts')
    <x-school.undo-dialog />
    <script src="{{ asset('js/school-undo.js') }}?v={{ filemtime(public_path('js/school-undo.js')) }}"></script>
@endpush
