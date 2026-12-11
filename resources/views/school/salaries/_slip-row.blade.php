@php
    $displaySalary = $payment ? $payment->only(['base_cents', 'raise_cents', 'deduction_cents', 'total_cents', 'combined_class_cents', 'homeroom_cents']) : $salary;
    $homeroomCents = $displaySalary['homeroom_cents'] ?? 0;
    $homeroomSessions = $homeroomCents > 0
        ? intdiv($homeroomCents, \App\Services\KhmerHomerooms::CENTS_PER_SESSION)
        : ($work['homeroomSessions'] ?? 0);
    $outstandingHomeroomCents = $payment && !$homeroomCents
        ? $homeroomSessions * \App\Services\KhmerHomerooms::CENTS_PER_SESSION
        : 0;
    $deductions = collect($payment ? $payment->deduction_details : ($salary['deduction_details'] ?? []));
    $earlyPayout ??= null;
    $earlySalary = $earlyPayout || ($earlyPayoutAwaiting ?? false);
    $fullSalary = $work['fullSalaryCents'] ?? null;
    $hasCalculatedWeekdayPay = isset($salary['weekday_earnings_cents']) || ($salary['uses_weekday_hourly_rate'] ?? false);
    if ($hasCalculatedWeekdayPay) {
        $fullSalary = $salary['full_salary_cents'];
    }
    $baseSalary = $displaySalary['base_cents'] ?? null;
    $netSalary = $displaySalary['total_cents'] ?? null;
    if ($slip === 'salary' && !empty($weekdayOnly)) {
        $fullSalary = $weekendCents === null ? null : ($payment || $hasCalculatedWeekdayPay ? $fullSalary - $weekendCents : $fullSalary);
        $baseSalary = $weekendCents === null ? null : $baseSalary - $weekendCents;
        $weekendNet = \App\Services\EmployeeSalaryDeductions::weekendNet($weekendCents, $netSalary, $deductions);
        $netSalary = $weekendNet === null ? null : $netSalary - $weekendNet;
        if ($displaySalary) {
            $displaySalary['deduction_cents'] -= $deductions->where('weekend', true)->sum('total_cents');
        }
        $deductions = $deductions->reject(fn ($detail) => !empty($detail['weekend']));
    }
    if ($slip === 'salary' && $payment && isset($work['weekdayEstimate']) && $baseSalary !== null && $netSalary !== null
        && (empty($weekdayOnly) || $weekendCents !== null)) {
        [$weekdayBase, $weekdayFull] = $work['weekdayEstimate'];
        $displayedWeekend = empty($weekdayOnly) ? ($payment->weekend_cents ?? 0) : 0;
        $recalculatedBase = $weekdayBase + $displayedWeekend;
        $netSalary = max(0, $netSalary + $recalculatedBase - $baseSalary);
        $baseSalary = $recalculatedBase;
        $fullSalary = $weekdayFull + $displayedWeekend;
    }
    $money = fn ($cents) => $cents === null ? '—' : '$'.\App\Support\Money::decimal($cents).' USD';
    $gender = match (strtolower(trim($teacher->gender ?? ''))) {
        'male' => 'ប្រុស',
        'female' => 'ស្រី',
        'other' => 'ផ្សេងទៀត',
        default => 'មិនបានបញ្ជាក់',
    };
    $statementSessions = $work['sessions'] ?? null;
    $showCurrentSessions = $isBatch && ($payment || ($slip === 'salary' && ($hasConfiguredSessions ?? false)))
        && isset($currentSessionCount) && $currentSessionCount !== $statementSessions;
    $showCurrentHours = $isBatch && ($payment || ($hasClassTimetableHours ?? false) || ($hasConfiguredSessions ?? false)) && isset($currentWeeklyHours)
        && ($currentWeeklyHours !== ($work['weeklyHours'] ?? null) || $currentScheduledHours !== $work['scheduledHours']);
    if ($slip === 'salary' && !empty($pendingForgotScanCents) && $displaySalary) {
        $displaySalary['deduction_cents'] += $pendingForgotScanCents;
        $netSalary = $netSalary === null ? null : max(0, $netSalary - $pendingForgotScanCents);
    }
    $showTimetableEstimate = $isBatch && ! $earlySalary && isset($timetableSalaryEstimate)
        && $baseSalary !== null && $netSalary !== null;
    $estimatedNet = $showTimetableEstimate
        ? max(0, $timetableSalaryEstimate + ($netSalary - $baseSalary) + $outstandingHomeroomCents)
        : null;
@endphp
<tr>
    <th scope="row" title="{{ $teacher->name }}">
        @if($isBatch)
            <a href="{{ route('employee-salaries.show', ['teacher' => $teacher, 'month' => $month->format('Y-m'), 'slip' => $slip]) }}" title="{{ __('Open printable report') }}">{{ $teacher->name }}</a>
        @else
            {{ $teacher->name }}
        @endif
    </th>
    <td>{{ $gender }}</td>
    @if($slip === 'salary')
        <td>@if($showCurrentSessions)
                <strong>{{ $currentSessionCount }}</strong>
            @else{{ $statementSessions ?? '—' }}@endif</td>
        <td>
            @if($showCurrentHours)
                <strong class="text-nowrap">{{ $currentScheduledHours }}/{{ $currentWeeklyHours }}</strong>
            @else
                {{ $work['scheduledHours'] }}/{{ $work['weeklyHours'] ?? '—' }} ម៉ោង
            @endif
        </td>
        @empty($weekdayOnly)
            @foreach(\App\Services\EmployeeSalaryCalculator::WEEKEND_DAYS as $day)
                @php
                    $dayWork = $weekendWork->get($day, ['sessions' => 0, 'hours' => 0]);
                @endphp
                <td>{{ $dayWork['sessions'] }} / {{ $dayWork['hours'] }}</td>
            @endforeach
        @endempty
        <td>{{ $hasWeekdayWork ? $workingDays : 0 }}</td>
        <td>{{ $workedDays }}</td>
        @foreach(['present', 'late', 'absent_full', 'absent_partial', 'excused'] as $status)
            <td>{{ $counts->get($status, 0) }}</td>
        @endforeach
        <td data-paid-excuse-days>{{ $paidExcuseDays ?? 0 }}</td>
        @if($isBatch && !empty($weekdayOnly))
            <td class="payroll-strip-amount" data-completed-session-pay><strong>{{ $money($completedSessionPay ?? null) }}</strong></td>
        @endif
        <td class="payroll-strip-amount">
            @if($showCurrentHours && isset($currentFullSalaryEstimate) && $currentWeeklyHours !== ($work['weeklyHours'] ?? null))
                <strong>{{ $money($currentFullSalaryEstimate) }}</strong>
            @else
                {{ $money($fullSalary) }}
            @endif
        </td>
        <td class="payroll-strip-amount">
            @if($showTimetableEstimate)
                @php
                    $timetableRate = app(\App\Services\EmployeeSalaryRates::class)->weekdayHourly($month);
                    $timetableHours = $currentTimetableMinutes * $workingDays / (5 * 60);
                @endphp
                <strong>{{ $money($timetableSalaryEstimate) }}</strong>
                <small class="d-block">{{ __(':hours h × $:rate/h', [
                    'hours' => rtrim(rtrim(number_format($timetableHours, 2, '.', ''), '0'), '.'),
                    'rate' => \App\Support\Money::decimal($timetableRate),
                ]) }}</small>
            @elseif($baseSalary !== null && (!empty($weekdayOnly) || empty($weekendCents))
                && empty($salary['verified_evening_cents'])
                && (isset($work['weekdayEstimate']) || (($salary['uses_weekday_hourly_rate'] ?? false) && !isset($salary['weekday_earnings_cents']) && !$payment))
                && ($work['scheduledHours'] ?? 0) > 0)
                <a href="{{ route('employee-salaries.index', ['month' => $month->format('Y-m'), 'calculator_teacher' => $teacher->id]) }}"
                    data-salary-breakdown aria-haspopup="dialog" aria-controls="teacher-salary-breakdown"
                    data-teacher="{{ $teacher->name }}" data-month="{{ $month->translatedFormat('F Y') }}"
                    data-weekly-hours="{{ $work['scheduledHours'] }} h" data-month-hours="{{ $work['scheduledMonthHours'] }} h"
                    data-rate="${{ \App\Support\Money::decimal($work['weekdayHourlyRate']) }}/h" data-pay="{{ $money($baseSalary) }}"
                    title="{{ __('Open calculator with this teacher’s schedule') }}">{{ $money($baseSalary) }}</a>
            @else
                {{ $money($baseSalary) }}
            @endif
            @if($verifiedEvening = ($payment?->verified_evening_cents ?? $salary['verified_evening_cents'] ?? 0))
                <small class="d-block">{{ __('Includes :amount verified evening pay', ['amount' => $money($verifiedEvening)]) }}</small>
            @endif
        </td>
        <td class="payroll-strip-amount">{{ $money($displaySalary['raise_cents'] ?? null) }}</td>
        <td class="payroll-strip-amount">{{ $money($displaySalary['combined_class_cents'] ?? null) }}</td>
        <td class="payroll-strip-amount payroll-strip-homeroom">
            @if($homeroomSessions)
                <span class="d-block">{{ $homeroomSessions }} {{ \Illuminate\Support\Str::plural('session', $homeroomSessions) }}</span>
                {{ $money($homeroomCents + $outstandingHomeroomCents) }}
            @else
                —
            @endif
        </td>
        @foreach(['absence_cents', 'late_cents', 'forgot_scan_cents', 'excused_cents'] as $field)
            @php
                $deductionAmount = !$earlySalary && $displaySalary && ($deductions->isNotEmpty() || !($displaySalary['deduction_cents'] ?? 0))
                    ? $deductions->sum($field) : null;
                $pendingAmount = $field === 'forgot_scan_cents' ? ($pendingForgotScanCents ?? 0) : 0;
            @endphp
            <td class="payroll-strip-deduction">@unless($earlySalary){{ $money($pendingAmount ? ($deductionAmount ?? 0) + $pendingAmount : $deductionAmount) }}@endunless</td>
        @endforeach
        <td class="payroll-strip-deduction">@unless($earlySalary){{ $money($displaySalary ? ($payment?->advance_cents ?? $salary['advance_cents'] ?? 0) : null) }}@endunless</td>
        <td class="payroll-strip-deduction">@unless($earlySalary){{ $money($displaySalary['deduction_cents'] ?? null) }}@endunless</td>
        <td @class(['payroll-strip-total', 'payroll-strip-early-paid' => $earlySalary])>
            @if($earlySalary)
                {{ $money($baseSalary ?? (empty($weekdayOnly) && $earlyPayout ? \App\Support\Money::cents($earlyPayout->amount) : null)) }}
                <small class="d-block">{{ $earlyPayout ? __('Paid early') : __('Early salary awaiting payout') }}</small>
            @elseif($showTimetableEstimate)
                <strong title="{{ __('Estimated net') }}"><span class="visually-hidden">{{ __('Estimated net') }} </span>{{ $money($estimatedNet) }}</strong>
                @if($payment)
                    <span class="visually-hidden">{{ __('Recorded paid: :amount', ['amount' => $money($payment->total_cents)]) }}</span>
                @endif
            @else
                {{ $money($netSalary === null ? null : $netSalary + $outstandingHomeroomCents) }}
            @endif
        </td>
    @else
        <td>គ្រូបង្រៀន</td>
        <td>@if($showCurrentSessions)
                <strong>{{ $currentSessionCount }}</strong>
            @else{{ $statementSessions ?? '—' }}@endif</td>
        <td class="payroll-strip-amount">{{ $money($displaySalary['base_cents'] ?? null) }}</td>
        <td class="payroll-strip-amount">{{ $money($displaySalary['raise_cents'] ?? null) }}</td>
        <td class="payroll-strip-amount">{{ $money($displaySalary ? $displaySalary['base_cents'] + $displaySalary['raise_cents'] : null) }}</td>
        @foreach($leaveMonths as $number => $days)
            @php
                $period = $month->copy()->month($number)->startOfMonth();
                $started = $work['serviceStartedOn'];
                $today = today();
                [$state, $stateLabel] = match (true) {
                    ($number < ($segmentStart ?? 1) || $number > ($segmentEnd ?? 12)) => ['not-started', __('Outside this work period')],
                    $started && $period->copy()->endOfMonth()->lt($started) => ['not-started', 'មុនថ្ងៃចូលធ្វើការ'],
                    !$started || $period->gt($today) => ['future', 'មិនទាន់ដល់ខែ ឬមិនមានថ្ងៃចូលធ្វើការ'],
                    $period->isSameMonth($today) => ['in-progress', 'កំពុងដំណើរការ'],
                    in_array($number, $attendanceBonus['qualifyingMonths'] ?? [], true) => ['complete', 'ខែបានបញ្ចប់ និងទទួលបានប្រាក់រង្វាន់'],
                    default => ['no-bonus', 'ខែបានបញ្ចប់ដោយមិនមានប្រាក់រង្វាន់'],
                };
            @endphp
            <td class="payroll-leave-{{ $state }}" title="{{ $stateLabel }}">
                <span class="visually-hidden">{{ $stateLabel }}៖ </span>{{ $days ?: '—' }}
            </td>
        @endforeach
        <td>{{ $leaveMonths->sum() }}</td><td>{{ $remainingLeave ?? ($leaveMonths->count() - $leaveMonths->sum()) }}</td>
        <td class="payroll-strip-amount">{{ $money($attendanceBonus['annualMaximum'] ?? null) }}</td>
        <td @class(['payroll-strip-total', 'payroll-strip-short-service' => $work['belowBonusServiceMinimum']])>
            @if(isset($attendanceBonus['annualMaximum']))
                @if($isBatch && !isset($closedBy))
                    <button type="button" class="payroll-bonus-edit d-print-none" aria-haspopup="dialog" aria-controls="leave-bonus-dialog"
                        title="{{ __('Edit leave bonus eligibility') }}"
                        data-bonus-months="{{ $work['requiredBonusMonths'] }}">
                        {{ $money($attendanceBonus['year']) }}
                    </button>
                    <span class="d-none d-print-inline">{{ $money($attendanceBonus['year']) }}</span>
                @else
                    {{ $money($attendanceBonus['year']) }}
                @endif
                @if($work['belowBonusServiceMinimum'])
                    <small class="d-block">ធ្វើការមិនទាន់គ្រប់ {{ $work['requiredBonusMonths'] }} ខែ</small>
                @endif
            @else
                &mdash;
            @endif
        </td>
    @endif
</tr>
