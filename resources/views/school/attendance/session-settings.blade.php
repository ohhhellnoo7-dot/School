@extends('school.layout')
@section('title', 'Check-in session times')
@section('content')
<div class="page-heading">
    <div><h1>Work session times</h1><p>Set when teachers start and finish work for each session.</p></div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#school-days-off"><i class="bi bi-calendar-x me-1" aria-hidden="true"></i>{{ __('School day off') }}</button>
        <a class="btn btn-outline-primary" href="{{ route('dashboard') }}">Back to overview</a>
    </div>
</div>
<section class="panel p-4">
<p>Times use the school timezone: <strong>{{ config('app.timezone') }}</strong>. A scan after the start time plus the allowance is late. For a 7:15 AM cutoff, enter 07:15 with a 0-minute allowance.</p>
<p class="text-secondary small">Leave a start time empty to use each teacher's first scheduled lesson. These settings apply to new scans in scheduled teaching sessions. Existing scan results are preserved.</p>
<form method="post" action="{{ route('attendance-settings.update') }}">
@csrf @method('put')
<div class="row g-3">
@foreach(\App\Support\AttendanceSession::OPTIONS as $session)
@php($setting = $settings->get($session))
<div class="col-md-4"><fieldset class="border rounded-4 p-3 h-100"><legend class="float-none w-auto px-2 fs-5">{{ $session }}</legend>
<label for="start-{{ $session }}" class="form-label">Work start time</label>
<input type="time" id="start-{{ $session }}" name="sessions[{{ $session }}][starts_at]" class="form-control mb-3" value="{{ old('sessions.'.$session.'.starts_at', $setting?->starts_at ? substr($setting->starts_at, 0, 5) : '') }}">
<label for="end-{{ $session }}" class="form-label">Work finish time</label>
<input type="time" id="end-{{ $session }}" name="sessions[{{ $session }}][ends_at]" class="form-control mb-3" value="{{ old('sessions.'.$session.'.ends_at', $setting?->ends_at ? substr($setting->ends_at, 0, 5) : '') }}">
<p class="small text-secondary">Leave empty to use the last scheduled lesson's end. Finish work scans are allowed at or after this time.</p>
<label for="grace-{{ $session }}" class="form-label">Late allowance (minutes)</label>
<input type="number" id="grace-{{ $session }}" name="sessions[{{ $session }}][grace_minutes]" class="form-control" min="0" max="120" required value="{{ old('sessions.'.$session.'.grace_minutes', $setting?->grace_minutes ?? 10) }}">
</fieldset></div>
@endforeach
</div><button class="btn btn-primary mt-4">Save session times</button>
</form></section>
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
                        <div class="col-12">
                            <label for="day-off-reason" class="form-label">{{ __('Reason') }}</label>
                            <input type="text" class="form-control" id="day-off-reason" name="reason" value="{{ old('reason') }}" maxlength="255" required>
                        </div>
                    </div>
                    <button class="btn btn-primary" type="submit">{{ __('Save day off') }}</button>
                </form>
                @if($daysOff->isNotEmpty())
                    <h3 class="h6 mt-4">{{ __('Saved days off') }}</h3>
                    <ul class="list-group list-group-flush">
                        @foreach($daysOff as $dayOff)
                            <li class="list-group-item d-flex align-items-center justify-content-between gap-2 px-0">
                                <div class="text-break">
                                    <strong>{{ $dayOff->reason }}</strong>
                                    <div class="small text-secondary">
                                        {{ $dayOff->starts_on->translatedFormat('d M Y') }}@if(!$dayOff->starts_on->isSameDay($dayOff->ends_on)) &ndash; {{ $dayOff->ends_on->translatedFormat('d M Y') }}@endif
                                    </div>
                                </div>
                                <form method="post" action="{{ route('attendance-settings.days-off.cancel', $dayOff) }}">
                                    @csrf @method('PATCH')
                                    <button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">{{ __('Cancel day off') }}</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>
@if($errors->dayOff->any())
    @push('scripts')
        <script>bootstrap.Modal.getOrCreateInstance(document.getElementById('school-days-off')).show();</script>
    @endpush
@endif
@endsection
