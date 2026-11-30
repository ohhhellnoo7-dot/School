<form method="post" action="{{ route('reports.expenses.advances.store') }}">
    @csrf
    @if($errors->any() && old('request_key'))
        <ul class="alert alert-danger ps-4" role="alert">
            @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
        </ul>
    @endif
    <input type="hidden" name="request_key" value="{{ old('request_key', (string) \Illuminate\Support\Str::uuid()) }}">
    <h3 class="advance-form-title"><i class="bi bi-pencil-square" aria-hidden="true"></i> {{ __('Record Employee Advance') }}</h3>
    <div class="advance-teacher-fields">
    <div>
        <label class="form-label" for="advance-search"><i class="bi bi-search" aria-hidden="true"></i> {{ __('Search teachers by name') }}</label>
        <input class="form-control" id="advance-search" type="search" placeholder="{{ __('Search teacher...') }}" autocomplete="off">
    </div>
    <div id="advance-results" @if(!old('employee_id')) hidden @endif>
        <label class="form-label" for="advance-employee"><i class="bi bi-people" aria-hidden="true"></i> {{ __('Select teacher') }}</label>
        <select class="form-select" id="advance-employee" name="employee_id" size="6" required>
        @foreach($teachers as $teacher)
            <option value="{{ $teacher->id }}" data-name="{{ $teacher->name }}" data-photo="{{ $teacher->account_photo_url }}" data-profile-number="{{ $teacher->profile_number }}" data-program="{{ __($teacher->program ?? '') }}" @selected((string) old('employee_id') === (string) $teacher->id)>{{ $teacher->name }}@if($teacher->profile_number) &middot; {{ $teacher->profile_number }}@endif</option>
        @endforeach
        </select>
        <div id="advance-teacher-profile" class="mt-2 border rounded p-2" hidden>
            <div class="d-flex align-items-center gap-2">
                <img class="rounded-circle object-fit-cover" width="40" height="40" alt="" hidden>
                <div><strong></strong><small class="d-block text-secondary"></small></div>
            </div>
        </div>
    </div>
    </div>
    <p class="small text-secondary mb-0" id="advance-search-status" role="status"></p>
    <fieldset class="mt-3" id="advance-details">
        <div class="row g-3">
            <div class="col-sm-6">
                <label class="form-label" for="advance-amount"><i class="bi bi-coin" aria-hidden="true"></i> {{ __('Amount (USD)') }}</label>
                <div class="input-group"><span class="input-group-text" aria-hidden="true">$</span>
                <input class="form-control" id="advance-amount" name="amount" type="number" min="0.01" max="9999999999.99" step="0.01" value="{{ old('amount') }}" placeholder="20.00" required>
                </div>
            </div>
            <div class="col-sm-6">
                <label class="form-label" for="advance-date"><i class="bi bi-calendar3" aria-hidden="true"></i> {{ __('Date paid out') }}</label>
                <input class="form-control" id="advance-date" name="spent_on" type="date" value="{{ old('spent_on', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required>
            </div>
            <div class="col-12">
                <label class="form-label" for="advance-note"><i class="bi bi-pencil-square" aria-hidden="true"></i> {{ __('Note (optional)') }}</label>
                <textarea class="form-control" id="advance-note" name="note" rows="2" maxlength="1000" placeholder="{{ __('Add a note...') }}">{{ old('note') }}</textarea>
            </div>
        </div>
        <button class="btn btn-primary mt-3"><i class="bi bi-check-lg me-2" aria-hidden="true"></i>{{ __('Record Advance') }}</button>
    </fieldset>
</form>

@push('scripts')
<script>
(() => {
    const search = document.getElementById('advance-search');
    const picker = document.getElementById('advance-employee');
    const results = document.getElementById('advance-results');
    const details = document.getElementById('advance-details');
    const profile = document.getElementById('advance-teacher-profile');
    const photo = profile.querySelector('img');
    const status = document.getElementById('advance-search-status');
    const options = Array.from(picker.options);
    function updateDetails() {
        details.hidden = !picker.value;
        details.disabled = details.hidden;
        const teacher = picker.selectedOptions[0]?.dataset;
        profile.hidden = !teacher;
        if (teacher) {
            profile.querySelector('strong').textContent = teacher.name;
            profile.querySelector('small').textContent = [teacher.profileNumber, teacher.program].filter(Boolean).join(' · ');
            photo.hidden = !teacher.photo;
            if (teacher.photo) photo.src = teacher.photo;
            else photo.removeAttribute('src');
        }
    }
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            if (!results.hidden) picker.focus();
        }
    });
    function filterTeachers() {
        const selected = picker.value;
        const prefix = search.value.trim().toLocaleLowerCase();
        const matches = prefix ? options.filter(option => option.dataset.name.toLocaleLowerCase().startsWith(prefix)) : [];
        picker.replaceChildren(...matches);
        picker.size = Math.max(2, Math.min(matches.length, 6));
        picker.value = selected;
        results.hidden = matches.length === 0;
        picker.disabled = results.hidden;
        status.textContent = prefix && results.hidden ? @js(__('No teachers match that name.')) : '';
        updateDetails();
    }
    search.addEventListener('input', filterTeachers);
    picker.addEventListener('change', updateDetails);
    search.value = picker.selectedOptions[0]?.dataset.name ?? '';
    filterTeachers();

    const modal = search.closest('.modal');
    if (modal) {
        modal.addEventListener('shown.bs.modal', () => search.focus());
        if (modal.hasAttribute('data-reopen-advance')) bootstrap.Modal.getOrCreateInstance(modal).show();
    }
})();
</script>
@endpush
