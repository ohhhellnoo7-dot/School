@extends('school.layout')
@section('title', __('Work session times'))

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/work-session-times.css') }}?v={{ filemtime(public_path('css/work-session-times.css')) }}">
@endpush

@section('content')
<div class="work-sessions">
    <header class="work-sessions-hero">
        <div class="work-sessions-heading">
            <span class="work-sessions-emblem" aria-hidden="true"><i class="bi bi-calendar-check"></i><i class="bi bi-clock-fill"></i></span>
            <div>
                <h1>{{ __('Work session times') }}</h1>
                <p>{{ __('Set when teachers start and finish work for each session.') }}</p>
            </div>
        </div>
        <div class="work-sessions-actions">
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#school-days-off">
                <i class="bi bi-calendar-x me-1" aria-hidden="true"></i>{{ __('School day off') }}
            </button>
            <a class="btn btn-outline-primary" href="{{ route('dashboard') }}">
                <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ __('Back to overview') }}
            </a>
        </div>
    </header>

    <section class="work-sessions-panel" aria-label="{{ __('Session settings') }}">
        <nav class="work-sessions-tabs" aria-label="{{ __('Work schedule') }}">
            @foreach(['weekday' => __('Weekday'), 'weekend' => __('Weekend')] as $key => $label)
                <a href="{{ route('attendance-settings.edit', ['schedule' => $key]) }}"
                    @class(['btn', 'btn-primary' => $schedule === $key, 'btn-outline-primary' => $schedule !== $key])
                    @if($schedule === $key) aria-current="page" @endif>
                    <i class="bi {{ $key === 'weekday' ? 'bi-calendar-week' : 'bi-calendar2' }} me-2" aria-hidden="true"></i>{{ $label }}
                </a>
            @endforeach
        </nav>

        <form method="post" action="{{ route('attendance-settings.update') }}">
            @csrf
            @method('put')
            <input type="hidden" name="schedule" value="{{ $schedule }}">
            <div class="work-sessions-grid">
                @foreach($sessions as $session)
                    @php
                        $setting = $settings->get($session);
                        $fieldId = \Illuminate\Support\Str::slug($session);
                        $icon = match ($session) {
                            'Afternoon' => 'sun-fill',
                            'Evening 1', 'Evening 2' => 'moon-stars-fill',
                            default => 'calendar2-week',
                        };
                    @endphp
                    <section class="work-session-card work-session-{{ $fieldId }}" aria-labelledby="session-{{ $fieldId }}-title">
                        <header class="work-session-banner">
                            <span aria-hidden="true">
                                @if($session === 'Morning')
                                    <i class="bi bi-sun-fill work-session-morning-sun"></i>
                                    <i class="bi bi-cloud-fill work-session-morning-cloud"></i>
                                @else
                                    <i class="bi bi-{{ $icon }}"></i>
                                @endif
                            </span>
                            <h2 id="session-{{ $fieldId }}-title">{{ $session === 'Weekend' ? __('Weekend work plan') : __($session) }}</h2>
                        </header>
                        <div class="work-session-fields">
                            <div>
                                <label for="start-{{ $fieldId }}" class="form-label"><i class="bi bi-clock" aria-hidden="true"></i>{{ __('Work start time') }}</label>
                                <input type="time" id="start-{{ $fieldId }}" name="sessions[{{ $session }}][starts_at]" class="form-control"
                                    value="{{ old('sessions.'.$session.'.starts_at', $setting?->starts_at ? substr($setting->starts_at, 0, 5) : '') }}">
                            </div>
                            <div>
                                <label for="end-{{ $fieldId }}" class="form-label"><i class="bi bi-clock" aria-hidden="true"></i>{{ __('Work finish time') }}</label>
                                <input type="time" id="end-{{ $fieldId }}" name="sessions[{{ $session }}][ends_at]" class="form-control"
                                    value="{{ old('sessions.'.$session.'.ends_at', $setting?->ends_at ? substr($setting->ends_at, 0, 5) : '') }}">
                            </div>
                            <div>
                                <label for="grace-{{ $fieldId }}" class="form-label"><i class="bi bi-hourglass-split" aria-hidden="true"></i>{{ __('Late allowance (minutes)') }}</label>
                                <input type="number" id="grace-{{ $fieldId }}" name="sessions[{{ $session }}][grace_minutes]" class="form-control"
                                    min="0" max="120" required value="{{ old('sessions.'.$session.'.grace_minutes', $setting?->grace_minutes ?? 10) }}">
                            </div>
                        </div>
                    </section>
                @endforeach
            </div>
            <button class="btn btn-primary work-sessions-save" type="submit">{{ __('Save session times') }}</button>
        </form>
    </section>
</div>
<div class="modal fade" id="school-days-off" tabindex="-1" aria-labelledby="school-days-off-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="school-days-off-title">{{ __('Set school day off') }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body">
                <form method="post" action="{{ route('attendance-settings.days-off.store') }}">
                    @csrf
                    @if($errors->dayOff->any())
                        <ul class="alert alert-danger list-unstyled" role="alert">
                            @foreach($errors->dayOff->all() as $error)<li>{{ $error }}</li>@endforeach
                        </ul>
                    @endif
                    <div class="row g-3 mb-3">
                        <div class="col-sm-7">
                            <label for="day-off-start" class="form-label">{{ __('Start date') }}</label>
                            <input type="date" class="form-control" id="day-off-start" name="starts_on" value="{{ old('starts_on', today()->toDateString()) }}" required>
                        </div>
                        <div class="col-sm-5">
                            <label for="day-off-days" class="form-label">{{ __('Calendar days') }}</label>
                            <input type="number" class="form-control" id="day-off-days" name="days" value="{{ old('days', 1) }}" min="1" max="365" required>
                        </div>
                        <div class="col-12" id="day-off-preview" aria-live="polite" hidden>
                            <dl class="row g-2 mb-0 rounded-3 bg-body-tertiary p-2">
                                <div class="col-sm-6">
                                    <dt class="small text-secondary">{{ __('Last day off') }}</dt>
                                    <dd class="mb-0 fw-semibold" id="day-off-last-date"></dd>
                                </div>
                                <div class="col-sm-6">
                                    <dt class="small text-secondary">{{ __('Return date') }}</dt>
                                    <dd class="mb-0 fw-semibold" id="day-off-return-date"></dd>
                                </div>
                            </dl>
                        </div>
                        <div class="col-12">
                            <label for="day-off-reason" class="form-label">{{ __('Reason') }}</label>
                            <input type="text" class="form-control" id="day-off-reason" name="reason" value="{{ old('reason') }}" maxlength="255" required>
                        </div>
                    </div>
                    <button class="btn btn-primary" type="submit">{{ __('Save day off') }}</button>
                </form>
                <p class="small mt-3 mb-0" data-day-off-status aria-live="polite"></p>
                @if($daysOff->isNotEmpty())
                    <section data-saved-days-off>
                    <h3 class="h6 mt-4">{{ __('Saved days off') }}</h3>
                    <ul class="list-group list-group-flush">
                        @foreach($daysOff as $dayOff)
                            <li class="list-group-item d-flex align-items-center justify-content-between gap-2 px-0">
                                <div class="text-break">
                                    <strong>{{ $dayOff->reason }}</strong>
                                    <div class="small text-secondary">
                                        {{ $dayOff->starts_on->translatedFormat('d M Y') }}@if(!$dayOff->starts_on->isSameDay($dayOff->ends_on)) &ndash; {{ $dayOff->ends_on->translatedFormat('d M Y') }}@endif
                                    </div>
                                    <div class="small text-secondary">{{ __('Return date') }} &middot; {{ $dayOff->ends_on->addDay()->translatedFormat('d M Y') }}</div>
                                </div>
                                <form method="post" action="{{ route('attendance-settings.days-off.cancel', $dayOff) }}" data-cancel-day-off data-error="{{ __('Could not cancel the school day off. Please try again.') }}">
                                    @csrf @method('PATCH')
                                    <button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">{{ __('Cancel day off') }}</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                    </section>
                @endif
            </div>
        </div>
    </div>
</div>
@push('scripts')
<script>
(() => {
    const modal = document.getElementById('school-days-off');
    const start = document.getElementById('day-off-start');
    const days = document.getElementById('day-off-days');
    const preview = document.getElementById('day-off-preview');
    const lastDate = document.getElementById('day-off-last-date');
    const returnDate = document.getElementById('day-off-return-date');
    const format = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
        dateStyle: 'medium', timeZone: 'UTC',
    });

    function updateDates() {
        const firstDay = start.valueAsDate;
        const count = days.valueAsNumber;
        preview.hidden = !firstDay || !days.validity.valid || !Number.isInteger(count);
        if (preview.hidden) return;

        firstDay.setUTCDate(firstDay.getUTCDate() + count - 1);
        lastDate.textContent = format.format(firstDay);
        firstDay.setUTCDate(firstDay.getUTCDate() + 1);
        returnDate.textContent = format.format(firstDay);
    }

    start.addEventListener('input', updateDates);
    days.addEventListener('input', updateDates);
    updateDates();

    modal.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-cancel-day-off]')) return;
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        if (button.disabled) return;

        const status = modal.querySelector('[data-day-off-status]');
        button.disabled = true;
        status.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            });
            if (!response.ok || response.redirected) throw new Error('Cancellation failed');
            const result = await response.json();
            const list = form.closest('[data-saved-days-off]');
            const row = form.closest('li');
            const nextButton = (row.nextElementSibling ?? row.previousElementSibling)?.querySelector('button');
            row.remove();
            if (!list.querySelector('li')) list.remove();
            (nextButton ?? start).focus();
            status.classList.remove('text-danger');
            status.classList.add('text-success');
            status.textContent = result.message;
            document.dispatchEvent(new Event('school-day-off-changed'));
            try {
                localStorage.setItem('school-day-off-changed', String(Date.now()));
            } catch {
                // The attendance report still refreshes on its regular interval.
            }
        } catch {
            status.classList.remove('text-success');
            status.classList.add('text-danger');
            status.textContent = form.dataset.error;
        } finally {
            button.disabled = false;
        }
    });
    @if($errors->dayOff->any())
        bootstrap.Modal.getOrCreateInstance(modal).show();
    @endif
})();
</script>
@endpush
@endsection
