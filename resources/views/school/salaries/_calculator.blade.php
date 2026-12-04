@php
    $rates = app(\App\Services\EmployeeSalaryRates::class)->amounts();
    $sessionHours = \App\Services\EmployeeSalaryRates::SESSION_WEEKLY_HOURS;
    $referenceDays = \App\Services\EmployeeSalaryRates::ESTIMATE_DAYS;
    $monthStart = $month->copy()->startOfMonth();
    $days = $monthStart->diffInWeekdays($monthStart->copy()->addMonth());
    $dailyHours = ($sessionHours['morning'] + $sessionHours['afternoon']) / $referenceDays;
    $daytimeCents = ($rates['morning'] + $rates['afternoon']) / ($referenceDays ** 2);
@endphp
<dialog id="salary-calculator" class="salary-calculator" aria-labelledby="salary-calculator-title" aria-describedby="salary-calculator-description">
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
        @foreach(['morning' => 'sunrise', 'afternoon' => 'sun-fill', 'evening' => 'moon-stars-fill'] as $key => $icon)
            @php
                $max = ($key === 'evening' ? 10 : $sessionHours[$key]) / $referenceDays;
                $initial = $key === 'evening' ? 0 : $max;
                $hourlyCents = $rates[$key] / ($sessionHours[$key] * $referenceDays);
                $hourlyRate = rtrim(rtrim(number_format($hourlyCents / 100, 4, '.', ''), '0'), '.');
            @endphp
            <div class="salary-slider salary-slider-{{ $key }}" style="--slider-progress: {{ $initial ? 100 : 0 }}%">
                <div class="salary-slider-heading">
                    <label for="salary-{{ $key }}-hours"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i> {{ ucfirst($key) }} hours per day <small class="text-secondary">(${{ $hourlyRate }}/h)</small></label>
                    <span class="salary-hour-chip" data-hours="{{ $key }}">{{ $initial }} h/day</span>
                </div>
                <input id="salary-{{ $key }}-hours" name="{{ $key }}" type="range" min="0" max="{{ $max }}" step="1" value="{{ $initial }}" data-hourly-cents="{{ $hourlyCents }}" @if($loop->first) autofocus @endif>
                <div class="salary-slider-scale" aria-hidden="true"><span>0 h</span><span>{{ $max }} h</span></div>
            </div>
        @endforeach

        <div class="salary-slider" style="--slider-progress: {{ 100 * ($days - 1) / 30 }}%">
            <div class="salary-slider-heading">
                <label for="salary-days"><i class="bi bi-calendar-week" aria-hidden="true"></i> Days to count</label>
                <span class="salary-hour-chip" data-hours="days">{{ $days }} days</span>
            </div>
            <input id="salary-days" name="days" type="range" min="1" max="31" step="1" value="{{ $days }}" aria-describedby="salary-month-weekdays">
            <div class="salary-slider-scale" aria-hidden="true"><span>1 day</span><span>31 days</span></div>
            <p id="salary-month-weekdays" class="small text-secondary mb-0">{{ __(':month has :days weekdays', ['month' => $monthStart->translatedFormat('F Y'), 'days' => $days]) }}</p>
        </div>

        <dl class="salary-calculator-breakdown">
            <div><dt>Daytime pay per day</dt><dd data-estimate="daytime">${{ number_format($daytimeCents / 100, 2) }}</dd></div>
            <div><dt>Evening pay per day</dt><dd data-estimate="evening">$0.00</dd></div>
            <div><dt>Total hours per day</dt><dd data-estimate="hours">{{ $dailyHours }} h/day</dd></div>
        </dl>
        <div class="salary-calculator-total">
            <label for="salary-monthly-estimate">Estimated monthly base salary</label>
            <output id="salary-monthly-estimate" for="salary-morning-hours salary-afternoon-hours salary-evening-hours salary-days" data-estimate="total">${{ number_format($daytimeCents * $days / 100, 2) }}</output>
            <p class="salary-calculator-formula"><span data-estimate="daily">${{ number_format($daytimeCents / 100, 2) }}</span>/day × <span data-estimate="formula-days">{{ $days }} days</span></p>
        </div>

        <footer class="salary-calculator-actions">
            <button class="btn btn-outline-secondary" type="reset"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reset calculator</button>
            <button class="btn btn-primary" type="submit">Close</button>
        </footer>
    </form>
    @include('school.salaries._weekend-calculator')
</dialog>
