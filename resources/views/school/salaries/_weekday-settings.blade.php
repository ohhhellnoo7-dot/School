@php
    $standardHours = 4 * $profile->day_sessions + $profile->evening_sessions;
    $weekdays = \App\Services\TeacherWeekdaySalary::DAYS;
    $assignedDays = (array) old('days', $weekdaySettings ? json_decode($weekdaySettings->days, true) : $weekdays);
@endphp
<form method="post" action="{{ route('employee-salaries.weekday-settings.update', $teacher) }}" class="border-top mt-4 pt-3">
    @csrf
    @method('put')
    <h3 class="h5">{{ __('Individual weekday salary') }}</h3>
    <p class="form-text">{{ __('Saved settings apply to earnings from :month onward.', ['month' => today()->translatedFormat('F Y')]) }}</p>
    <label class="form-label" for="weekday-salary-type">{{ __('Salary type') }}</label>
    <select id="weekday-salary-type" name="type" class="form-select mb-3">
        @foreach(['monthly' => __('Monthly'), 'daily' => __('Daily (attendance)'), 'scheduled_daily' => __('Daily (scheduled weekdays)'), 'hourly' => __('Hourly')] as $type => $label)
            <option value="{{ $type }}" @selected(old('type', $weekdaySettings->type ?? 'monthly') === $type)>{{ $label }}</option>
        @endforeach
    </select>
    @foreach(['monthly' => __('Monthly base salary'), 'daily' => __('Daily salary rate'), 'hourly' => __('Hourly salary rate')] as $type => $label)
        @php($cents = $weekdaySettings->{$type.'_cents'} ?? ($type === 'monthly' && $standardHours === 8 ? 25000 : null))
        <label class="form-label" for="weekday-{{ $type }}-rate">{{ $label }} (USD)</label>
        <input class="form-control mb-2" id="weekday-{{ $type }}-rate" name="{{ $type }}_rate" type="number" min="0" max="100000" step="0.01" value="{{ old($type.'_rate', $cents === null ? '' : \App\Support\Money::decimal($cents)) }}">
        @error($type.'_rate')<p class="text-danger small">{{ $message }}</p>@enderror
    @endforeach
    <label class="form-label" for="weekday-daily-hours">{{ __('Assigned hours per day') }}</label>
    <input class="form-control mb-2" id="weekday-daily-hours" name="daily_hours" type="number" min="0.01" max="24" step="0.01" required value="{{ old('daily_hours', $weekdaySettings ? round($weekdaySettings->daily_minutes / 60, 2) : $standardHours) }}">
    <fieldset class="mb-2">
        <legend class="form-label fs-6">{{ __('Assigned working days') }}</legend>
        @foreach($weekdays as $day)
            <label class="me-2"><input type="checkbox" name="days[]" value="{{ $day }}" @checked(in_array($day, $assignedDays, true))> {{ __($day) }}</label>
        @endforeach
    </fieldset>
    @foreach(['paid_leave' => __('Excused leave'), 'paid_holidays' => __('School holidays')] as $field => $label)
        <label for="weekday-{{ $field }}" class="form-label">{{ $label }}</label>
        <select name="{{ $field }}" id="weekday-{{ $field }}" required class="form-select mb-2">
            <option value="">{{ __('Select pay policy') }}</option>
            <option value="1" @selected((string) old($field, isset($weekdaySettings->$field) ? (int) $weekdaySettings->$field : '') === '1')>{{ __('Paid') }}</option>
            <option value="0" @selected((string) old($field, isset($weekdaySettings->$field) ? (int) $weekdaySettings->$field : '') === '0')>{{ __('Unpaid') }}</option>
        </select>
    @endforeach
    <button class="btn btn-primary mt-2">{{ __('Save individual weekday salary') }}</button>
</form>
