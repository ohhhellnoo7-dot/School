@php
    $rateSettings = app(\App\Services\EmployeeSalaryRates::class);
    $rates = $rateSettings->amounts();
    $weekdayRate = $rateSettings->weekdayHourly($month);
    $sessionHours = \App\Services\EmployeeSalaryRates::SESSION_WEEKLY_HOURS;
    $referenceDays = \App\Services\EmployeeSalaryRates::ESTIMATE_DAYS;
    $monthStart = $month->copy()->startOfMonth();
    $days = $monthStart->diffInWeekdays($monthStart->copy()->addMonth());
    $dailyHours = ($sessionHours['morning'] + $sessionHours['afternoon']) / $referenceDays;
    $daytimeCents = ($rates['morning'] + $rates['afternoon']) / ($referenceDays ** 2);
    if ($weekdayRate !== null) {
        $daytimeCents = $dailyHours * $weekdayRate;
    }
@endphp
<dialog id="salary-calculator" class="salary-calculator d-print-none" aria-labelledby="salary-calculator-title" aria-describedby="salary-calculator-description">
    <header class="salary-calculator-header">
        <i class="bi bi-calculator salary-calculator-icon" aria-hidden="true"></i>
        <div>
            <h2 id="salary-calculator-title">Salary Calculator</h2>
            <p id="salary-calculator-description">Choose hours per day and how many days to count.</p>
        </div>
    </header>

    <div class="salary-calculator-tabs btn-group" role="group" aria-label="{{ __('Salary calculator schedule') }}">
        <button class="btn btn-primary" type="button" data-calculator-tab aria-controls="salary-calculator-weekday" aria-pressed="true">{{ __('Weekday') }}</button>
        <button class="btn btn-outline-primary" type="button" data-calculator-tab aria-controls="salary-calculator-weekend" aria-pressed="false">{{ __('Weekend') }}</button>
    </div>
    <form id="salary-calculator-weekday" method="dialog" class="salary-calculator-form">
        @if($weekdayOptions->isNotEmpty())
            <div>
                <label class="form-label" for="salary-weekday-teacher">{{ __('Weekday schedule') }}</label>
                <select id="salary-weekday-teacher" class="form-select">
                    <option value="">{{ __('Manual estimate (same hours each day)') }}</option>
                    @foreach($weekdayOptions as $id => $option)
                        <option value="{{ $id }}" data-weekly-minutes="{{ $option['weeklyMinutes'] }}"
                            data-month-minutes="{{ $option['monthMinutes'] }}" data-cents="{{ $option['cents'] }}">{{ $option['name'] }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @foreach(['morning' => 'sunrise', 'afternoon' => 'sun-fill', 'evening' => 'moon-stars-fill'] as $key => $icon)
            @php
                $max = ($key === 'evening' ? 10 : $sessionHours[$key]) / $referenceDays;
                $initial = $key === 'evening' ? 0 : $max;
                $hourlyCents = $weekdayRate ?? $rates[$key] / ($sessionHours[$key] * $referenceDays);
                $hourlyRate = rtrim(rtrim(number_format($hourlyCents / 100, 4, '.', ''), '0'), '.');
            @endphp
            <div class="salary-slider salary-slider-{{ $key }}" data-manual-estimate style="--slider-progress: {{ $initial ? 100 : 0 }}%">
                <div class="salary-slider-heading">
                    <label for="salary-{{ $key }}-hours"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i> {{ ucfirst($key) }} hours per day <small class="text-secondary">(${{ $hourlyRate }}/h)</small></label>
                    <span class="salary-hour-chip" data-hours="{{ $key }}">{{ $initial }} h/day</span>
                </div>
                <input id="salary-{{ $key }}-hours" name="{{ $key }}" type="range" min="0" max="{{ $max }}" step="0.2" value="{{ $initial }}" data-hourly-cents="{{ $hourlyCents }}" @if($loop->first) autofocus @endif>
                <div class="salary-slider-scale" aria-hidden="true"><span>0 h</span><span>{{ $max }} h</span></div>
            </div>
        @endforeach

        <div class="salary-slider" data-manual-estimate style="--slider-progress: {{ 100 * ($days - 1) / 30 }}%">
            <div class="salary-slider-heading">
                <label for="salary-days"><i class="bi bi-calendar-week" aria-hidden="true"></i> Days to count</label>
                <span class="salary-hour-chip" data-hours="days">{{ $days }} days</span>
            </div>
            <input id="salary-days" name="days" type="range" min="1" max="31" step="1" value="{{ $days }}" aria-describedby="salary-month-weekdays">
            <div class="salary-slider-scale" aria-hidden="true"><span>1 day</span><span>31 days</span></div>
            <p id="salary-month-weekdays" class="small text-secondary mb-0">{{ __(':month has :days weekdays', ['month' => $monthStart->translatedFormat('F Y'), 'days' => $days]) }}</p>
        </div>

        <dl class="salary-calculator-breakdown">
            <div data-manual-estimate><dt>Daytime pay per day</dt><dd data-estimate="daytime">${{ number_format($daytimeCents / 100, 2) }}</dd></div>
            <div data-manual-estimate><dt>Evening pay per day</dt><dd data-estimate="evening">$0.00</dd></div>
            <div>
                <dt>{{ __('Hours per week') }}</dt>
                <dd><output data-estimate="weekly-hours" for="salary-morning-hours salary-afternoon-hours salary-evening-hours">{{ $dailyHours * $referenceDays }} h</output></dd>
                <dd class="small text-secondary">{{ __(':days weekdays', ['days' => $referenceDays]) }}</dd>
            </div>
            <div>
                <dt>{{ __('Total hours') }}</dt>
                <dd><output data-estimate="total-hours" for="salary-morning-hours salary-afternoon-hours salary-evening-hours salary-days">{{ $dailyHours * $days }} h</output></dd>
                <dd class="small text-secondary" data-estimate="hours" data-manual-estimate>{{ $dailyHours }} h/day</dd>
            </div>
        </dl>
        <div class="salary-calculator-total">
            <label for="salary-monthly-estimate" data-manual-estimate>{{ __('Estimated pay for selected days') }}</label>
            <label for="salary-monthly-estimate" data-estimate="schedule-label" hidden>{{ __('Estimated monthly base salary') }}</label>
            <output id="salary-monthly-estimate" for="salary-morning-hours salary-afternoon-hours salary-evening-hours salary-days" data-estimate="total">${{ number_format($daytimeCents * $days / 100, 2) }}</output>
            <p class="salary-calculator-formula" data-manual-estimate><span data-estimate="daily">${{ number_format($daytimeCents / 100, 2) }}</span>/day × <span data-estimate="formula-days">{{ $days }} days</span></p>
            <p class="salary-calculator-formula" data-estimate="schedule-formula" data-rate-cents="{{ $weekdayRate }}" hidden></p>
        </div>

        <footer class="salary-calculator-actions">
            <button class="btn btn-outline-secondary" type="reset"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reset calculator</button>
            <button class="btn btn-primary" type="submit">Close</button>
        </footer>
    </form>
    @include('school.salaries._weekend-calculator')
</dialog>
