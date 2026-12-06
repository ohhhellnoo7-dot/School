<?php

namespace App\Services;

use App\Models\EmployeeSalaryPayment;
use App\Models\EmployeeSalaryProfile;
use App\Models\TeacherAttendance;
use App\Models\User;
use App\Support\AttendanceSession;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class EmployeeSalaryDeductions
{
    public const FIRST_CARRY_FORWARD_MONTH = '2026-12-01';
    public const FORGOT_SCAN_START = '2026-12-01';

    public function attendanceMonth(Carbon $salaryMonth): Carbon
    {
        return $salaryMonth->gte(self::FIRST_CARRY_FORWARD_MONTH)
            ? $salaryMonth->copy()->subMonthNoOverflow()->startOfMonth()
            : $salaryMonth->copy()->startOfMonth();
    }

    public function payroll(array $salary, ?EmployeeSalaryProfile $profile, Collection $daily, Collection $scans, Collection $overrides, Carbon $salaryMonth, Carbon $asOf, bool $attendanceAlreadyCharged, int $combinedClassCents = 0): array
    {
        $coverage = app(CombinedClassPay::class);
        $withAllowances = function (array $salary) use ($coverage, $combinedClassCents): array {
            $homeroomCents = $salary['homeroom_cents'] ?? 0;
            $salary['gross_cents'] += $homeroomCents;
            $salary['total_cents'] += $homeroomCents;

            return $coverage->addToSalary($salary, $combinedClassCents);
        };
        if (!$profile) {
            return $withAllowances($salary + ['gross_cents' => $salary['total_cents'], 'deduction_cents' => 0, 'deduction_details' => []]);
        }
        $month = $this->attendanceMonth($salaryMonth);
        $weekdaySalary = app(TeacherWeekdaySalary::class);
        $earnings = $weekdaySalary->earnings($profile, $month, $asOf);
        $hourlyRate = app(EmployeeSalaryRates::class)->weekdayHourly($salaryMonth);
        if ($earnings === null && ! $attendanceAlreadyCharged && $hourlyRate !== null) {
            $minutes = array_sum($weekdaySalary->verifiedEveningMinutes($profile, $month, $asOf, $scans, $overrides, $daily));
            if ($minutes > 0) {
                $extra = (int) round($minutes * $hourlyRate / 60);
                $salary['base_cents'] += $extra;
                $salary['total_cents'] += $extra;
                $salary['verified_evening_cents'] = $extra;
            }
        }
        if ($earnings !== null) {
            $weekdayBase = $attendanceAlreadyCharged ? 0 : $earnings['cents'];
            $difference = $weekdayBase - ($salary['base_cents'] - $salary['weekend_cents']);
            $salary['base_cents'] += $difference;
            $salary['total_cents'] += $difference;
            $salary['full_salary_cents'] = $earnings['full_cents'] + $salary['weekend_cents'];
            $salary['weekday_earnings_cents'] = $weekdayBase;
        }
        $marks = fn (Collection $records) => ! $attendanceAlreadyCharged
            ? $records->filter(fn ($record) => $record->date->isSameMonth($month)
                && ($earnings === null || ($earnings['scheduled_daily'] ?? false) || $record->date->isWeekend()))
            : collect();
        $salary = $this->apply(
            $salary, $profile, $marks($daily), $marks($scans), $marks($overrides),
            $month->copy()->endOfMonth()->min($asOf), $attendanceAlreadyCharged ? null : $month,
        );
        if ($earnings !== null && !$attendanceAlreadyCharged) {
            $lateRate = app(EmployeeSalaryRates::class)->amounts()['late'];
            $available = $earnings['cents'];
            foreach ($earnings['late_dates'] as $date) {
                $amount = min($lateRate, $available);
                if ($amount === 0) {
                    break;
                }
                $available -= $amount;
                $salary['deduction_cents'] += $amount;
                $salary['deduction_details'][] = ['date' => $date, 'statuses' => ['late'],
                    'absence_cents' => 0, 'late_cents' => $amount, 'excused_cents' => 0, 'total_cents' => $amount];
            }
            $salary['total_cents'] = max(0, $salary['gross_cents'] - $salary['deduction_cents']);
        }

        foreach ($this->forgotScanDeductions($profile, $salaryMonth, today(), $scans, $overrides, $daily) as $detail) {
            $salary['deduction_cents'] += $detail['total_cents'];
            $salary['deduction_details'][] = $detail;
            $salary['total_cents'] = max(0, $salary['gross_cents'] - $salary['deduction_cents']);
        }

        return $withAllowances($salary);
    }

    public function forgotScanDeductions(EmployeeSalaryProfile $profile, Carbon $month, Carbon $asOf, Collection $scans, Collection $overrides, Collection $daily): Collection
    {
        $rate = app(EmployeeSalaryRates::class)->amounts()['forgot_scan'];
        if (!$rate) {
            return collect();
        }
        $weekdaySalary = app(TeacherWeekdaySalary::class);
        $manual = $overrides->groupBy(fn ($mark) => $mark->date->toDateString());
        $paidDates = $daily->filter->isPaidExcuse()->keyBy(fn ($mark) => $mark->date->toDateString());

        return $scans->filter(fn ($scan) => $scan->date->isSameMonth($month) && $scan->date->isWeekday()
            && $scan->date->toDateString() >= self::FORGOT_SCAN_START
            && $scan->date->gte($profile->service_started_on) && $scan->date->lte($asOf)
            && ! $paidDates->has($scan->date->toDateString())
            && $weekdaySalary->missedCheckout($scan)
            && ! $manual->get($scan->date->toDateString(), collect())->contains(
                fn ($mark) => in_array($mark->session, [$scan->session, AttendanceSession::baseScanName($scan->session), 'All'], true),
            ))->map(fn ($scan) => [
                'date' => $scan->date->toDateString(), 'statuses' => [$scan->session => 'forgot scan'],
                'absence_cents' => 0, 'late_cents' => 0, 'excused_cents' => 0,
                'forgot_scan_cents' => $rate, 'total_cents' => $rate,
            ]);
    }

    public function counts(Collection $daily, Collection $scans, Collection $overrides): Collection
    {
        return $this->attendanceStatuses($daily, $scans, $overrides)
            ->map(fn ($statuses) => $statuses->map(fn ($status) => $status === 'paid_excuse' ? 'excused' : $status))
            ->map(fn ($statuses) => collect(['absent', 'late', 'excused', 'present'])->first(fn ($status) => $statuses->contains($status)))
            ->filter()->countBy();
    }

    public function slipCounts(Collection $daily, Collection $scans, Collection $overrides, EmployeeSalaryProfile|EmployeeSalaryPayment|null $settings): Collection
    {
        $assigned = ['Morning', 'Afternoon', ...AttendanceSession::scanNames('Evening')];
        if ($settings && $settings->day_sessions + $settings->evening_sessions > 0) {
            $assigned = match ($settings->day_sessions) {
                2 => ['Morning', 'Afternoon'],
                1 => [app(EmployeeSalaryCalculator::class)->singleDaySession($settings->teacher_id)],
                default => [],
            };
            if ($settings->evening_sessions) {
                $assigned = [...$assigned, ...AttendanceSession::scanNames('Evening')];
            }
        }

        $sessionsByDay = $this->attendanceStatuses($daily, $scans, $overrides)
            ->map(fn (Collection $statuses) => $statuses->only($assigned));
        $counts = $sessionsByDay
            ->map(fn (Collection $statuses) => $this->slipStatus($statuses))
            ->filter()->countBy();

        return $counts
            ->put('present', $sessionsByDay->sum(
                fn (Collection $statuses) => $statuses->filter(fn ($status) => $status === 'present')->count(),
            ))
            ->put('worked', $sessionsByDay->filter(
                fn (Collection $statuses) => $statuses->contains('present') || $statuses->contains('late'),
            )->count());
    }

    private function slipStatus(Collection $statuses): ?string
    {
        $absences = $statuses->filter(fn ($status) => $status === 'absent')->count();
        if ($absences) {
            return $absences === $statuses->count() ? 'absent_full' : 'absent_partial';
        }

        return collect(['late', 'excused', 'paid_excuse', 'present'])->first(fn ($status) => $statuses->contains($status));
    }

    public function weekendSlipCounts(User $teacher, Collection $periods, Collection $daily, Collection $scans, Collection $overrides, Carbon $asOf, ?Carbon $from = null): Collection
    {
        $byDate = fn (Collection $records) => $records
            ->filter(fn ($record) => $record->date->isWeekend() && $record->date->lte($asOf))
            ->groupBy(fn ($record) => $record->date->toDateString());
        [$daily, $scans, $overrides] = array_map($byDate, [$daily, $scans, $overrides]);

        return $daily->keys()->merge($scans->keys())->merge($overrides->keys())
            ->merge($from ? $this->scheduledWeekendDates($periods, $from, $asOf) : [])->unique()
            ->flatMap(function ($date) use ($teacher, $periods, $daily, $scans, $overrides, $from) {
                $work = $periods->where('weekday', Carbon::parse($date)->format('l'));
                [$statuses] = $this->weekendAttendance($teacher, $date, $work, $daily->get($date)?->first(),
                    $overrides->get($date, collect())->keyBy('session'), $scans->get($date, collect())->keyBy('session'), $from !== null);

                $statuses = collect($statuses);
                return [
                    $this->slipStatus($statuses),
                    $statuses->contains('present') || $statuses->contains('late') ? 'worked' : null,
                ];
            })->filter()->countBy();
    }

    private function scheduledWeekendDates(Collection $periods, Carbon $from, Carbon $asOf): array
    {
        $dates = [];
        $days = $periods->groupBy('weekday')->filter(fn ($day) => TeacherManagementService::workingMinutes($day) > 0);
        $end = $asOf->copy()->min(today());
        for ($date = $from->copy(); $date->lte($end); $date->addDay()) {
            if ($days->has($date->format('l'))) {
                $dates[] = $date->toDateString();
            }
        }

        return $dates;
    }

    public function usesLeaveAllowance(Collection $daily, Collection $scans, Collection $overrides): bool
    {
        return $this->attendanceStatuses($daily, $scans, $overrides)
            ->contains(fn ($statuses) => $statuses->contains('absent') || $statuses->contains('excused') || $statuses->contains('paid_excuse'));
    }

    private function attendanceStatuses(Collection $daily, Collection $scans, Collection $overrides): Collection
    {
        $dates = collect($daily->all())->concat($scans)->concat($overrides)->map(fn ($r) => $r->date->toDateString())->unique();
        return $dates->map(function ($date) use ($daily, $scans, $overrides) {
            $record = $daily->first(fn ($r) => $r->date->toDateString() === $date);
            $marks = $overrides->filter(fn ($r) => $r->date->toDateString() === $date)->keyBy('session');
            $sessionRecords = $scans->filter(fn ($r) => $r->date->toDateString() === $date)->keyBy('session');
            $evenings = $sessionRecords->whereIn('session', ['Evening 1', 'Evening 2'])->keys()->all() ?: ['Evening'];

            return collect(['Morning', 'Afternoon', ...$evenings])->mapWithKeys(fn ($s) => [
                $s => $record?->isPaidExcuse() ? 'paid_excuse'
                    : ($marks->get($s)?->status ?? $marks->get(AttendanceSession::baseScanName($s))?->status
                        ?? $marks->get('All')?->status
                        ?? (str_starts_with($s, 'Evening ') && $record?->recorded_by === $record?->teacher_id ? null : $record?->status)
                        ?? $sessionRecords->get($s)?->status),
            ]);
        });
    }

    public function apply(array $salary, EmployeeSalaryProfile $profile, Collection $daily, Collection $scans, Collection $overrides, Carbon $asOf, ?Carbon $inferWeekendFrom = null): array
    {
        $rates = app(EmployeeSalaryRates::class)->amounts();
        $singleSession = null;
        if ($rates['absence_single_session'] > 0 && $profile->day_sessions + $profile->evening_sessions === 1) {
            $singleSession = $profile->evening_sessions
                ? 'Evening'
                : app(EmployeeSalaryCalculator::class)->singleDaySession($profile->teacher_id);
        }
        $weekend = $inferWeekendFrom && !empty($salary['weekend_cents'])
            ? app(EmployeeSalaryCalculator::class)->weekendWorkPeriods([$profile->teacher_id])->get($profile->teacher_id, collect())
            : null;
        $days = collect($daily->all())->concat($scans)->concat($overrides)->map(fn ($r) => $r->date->toDateString());
        if ($weekend) {
            $days = $days->merge($this->scheduledWeekendDates($weekend, $inferWeekendFrom, $asOf));
        }
        $days = $days->unique()->sort();
        $details = [];
        $total = 0;
        $freeExcuseUsed = [];
        foreach ($days as $date) {
            if ($date > $asOf->toDateString() || $date < $profile->service_started_on->toDateString()) continue;
            $day = $daily->first(fn ($r) => $r->date->toDateString() === $date);
            if ($day?->isPaidExcuse()) continue;
            $custom = $overrides->filter(fn ($r) => $r->date->toDateString() === $date)->keyBy('session');
            $sessions = $scans->filter(fn ($r) => $r->date->toDateString() === $date)->keyBy('session');
            if (Carbon::parse($date)->isWeekend()) {
                $weekend ??= app(EmployeeSalaryCalculator::class)->weekendWorkPeriods([$profile->teacher_id])->get($profile->teacher_id, collect());
                $month = substr($date, 0, 7);
                $detail = $this->weekendDeduction($profile, $date, $weekend, $day, $custom, $sessions, $rates, !isset($freeExcuseUsed[$month]), $inferWeekendFrom !== null);
                if ($detail) {
                    if (in_array('excused', $detail['statuses'], true)) {
                        $freeExcuseUsed[$month] = true;
                    }
                    $details[] = $detail;
                    $total += $detail['total_cents'];
                }
                continue;
            }
            $statuses = [];
            foreach (['Morning', 'Afternoon', 'Evening'] as $session) {
                if ($session === 'Evening' && ! $profile->evening_sessions) continue;
                if ($session !== 'Evening' && ! $profile->day_sessions) continue;
                $split = $sessions->whereIn('session', ['Evening 1', 'Evening 2']);
                if ($session === 'Evening' && $split->isNotEmpty() && !$custom->has('Evening') && !$custom->has('All')
                    && ($day === null || $day->recorded_by === $profile->teacher_id)) {
                    foreach ($split as $name => $record) {
                        $statuses[$name] = $record->status;
                    }
                    continue;
                }
                $scan = $session === 'Evening' ? AttendanceSession::eveningScan($sessions) : $sessions->get($session);
                $statuses[$session] = $custom->get($session)?->status ?? $custom->get('All')?->status
                    ?? $day?->status ?? $scan?->status;
            }
            $absent = $profile->day_sessions === 2 ? count(array_filter([
                $statuses['Morning'] ?? null, $statuses['Afternoon'] ?? null,
            ], fn ($status) => $status === 'absent')) : 0;
            $absence = $absent === 2 ? $rates['absence_two'] : ($absent === 1 ? $rates['absence_one'] : 0);
            if ($singleSession !== null && collect(AttendanceSession::scanNames($singleSession))
                ->contains(fn ($name) => ($statuses[$name] ?? null) === 'absent')) {
                $absence = $rates['absence_single_session'];
            }
            $late = in_array('late', $statuses, true) ? $rates['late'] : 0;
            $hasExcuse = in_array('excused', $statuses, true);
            $month = substr($date, 0, 7);
            $freeExcuse = $hasExcuse && !isset($freeExcuseUsed[$month]);
            if ($hasExcuse) {
                $freeExcuseUsed[$month] = true;
            }
            $excused = $hasExcuse && !$freeExcuse ? $rates['excused'] : 0;
            $amount = $absence + $late + $excused;
            if ($amount || $freeExcuse) {
                $details[] = ['date' => $date, 'statuses' => $statuses, 'absence_cents' => $absence,
                    'late_cents' => $late, 'excused_cents' => $excused, 'total_cents' => $amount, 'free_excuse' => $freeExcuse];
                $total += $amount;
            }
        }

        $salary['gross_cents'] = $salary['total_cents'];
        $salary['deduction_cents'] = $total;
        $salary['deduction_details'] = $details;
        $salary['total_cents'] = max(0, $salary['gross_cents'] - $total);

        return $salary;
    }

    private function weekendDeduction(EmployeeSalaryProfile $profile, string $date, Collection $periods, ?TeacherAttendance $day, Collection $overrides, Collection $scans, array $rates, bool $excuseAvailable, bool $inferAbsence): ?array
    {
        $attendanceDate = Carbon::parse($date);
        $periods = $periods->where('weekday', $attendanceDate->format('l'));
        $scheduledMinutes = TeacherManagementService::workingMinutes($periods);
        if (!$scheduledMinutes || !$profile->teacher) {
            return null;
        }

        [$statuses, $minutesByStatus] = $this->weekendAttendance($profile->teacher, $date, $periods, $day, $overrides, $scans, $inferAbsence);
        if (!array_intersect_key($minutesByStatus, array_flip(['absent', 'late', 'excused']))) {
            return null;
        }

        $setting = app(TeacherWeekendSalary::class)->settingsFor([$profile->teacher_id], $attendanceDate)->get($profile->teacher_id);
        $dailyPay = min($scheduledMinutes, $setting->daily_minutes ?? $scheduledMinutes) * ($setting->hourly_cents ?? $rates['weekend_hourly']) / 60;
        $payFor = fn ($status) => (int) round($dailyPay * min(1, ($minutesByStatus[$status] ?? 0) / $scheduledMinutes));
        $absence = $this->slipStatus(collect($statuses)) === 'absent_full' ? (int) round($dailyPay) : $payFor('absent');
        $late = min($rates['late'], $payFor('late'), max(0, (int) round($dailyPay) - $absence));
        $freeExcuse = $excuseAvailable && isset($minutesByStatus['excused']);
        $excused = $freeExcuse ? 0 : min($rates['excused'], $payFor('excused'), max(0, (int) round($dailyPay) - $absence - $late));
        $total = $absence + $late + $excused;

        return $total || $freeExcuse ? ['date' => $date, 'statuses' => $statuses, 'absence_cents' => $absence,
            'late_cents' => $late, 'excused_cents' => $excused, 'total_cents' => $total, 'free_excuse' => $freeExcuse, 'weekend' => true] : null;
    }

    private function weekendAttendance(User $teacher, string $date, Collection $periods, ?TeacherAttendance $day, Collection $overrides, Collection $scans, bool $inferAbsence = false): array
    {
        if ($periods->isEmpty() || app(SchoolHolidayClosure::class)->holiday($date)) {
            return [[], []];
        }
        $windows = app(TeacherScanAttendance::class)->sessions($teacher, $date);
        if ($windows->has('Weekend') || $windows->isEmpty()) {
            $windows = collect([
                'Morning' => ['00:00', '12:00'],
                'Afternoon' => ['12:00', config('classrooms.sessions.Evening.starts_at')],
                'Evening' => [config('classrooms.sessions.Evening.starts_at'), '24:00'],
            ]);
        } else {
            $windows = $windows->map(fn ($window) => [
                ($window['work_start'] ?? $window['start'])->format('H:i'), ($window['work_end'] ?? $window['end'])->format('H:i'),
            ]);
        }

        $statuses = [];
        $minutesByStatus = [];
        foreach ($windows as $session => [$start, $end]) {
            $sessionPeriods = $periods->map(fn ($period) => (object) [
                'weekday' => $period->weekday, 'unavailable' => $period->unavailable,
                'start_time' => max(substr($period->start_time, 0, 5), $start),
                'end_time' => min(substr($period->end_time, 0, 5), $end),
            ])->filter(fn ($period) => $period->start_time < $period->end_time);
            $minutes = TeacherManagementService::workingMinutes($sessionPeriods);
            if (!$minutes) {
                continue;
            }
            $sessionEnd = $sessionPeriods->where('unavailable', false)->max('end_time');
            $missingStatus = $inferAbsence && $date.' '.$sessionEnd <= now()->format('Y-m-d H:i') ? 'absent' : null;
            $status = $day?->isPaidExcuse() ? 'paid_excuse' : ($overrides->get($session)?->status ?? $overrides->get(AttendanceSession::baseScanName($session))?->status ?? $overrides->get('Weekend')?->status ?? $overrides->get('All')?->status
                ?? ($day?->recorded_by !== $teacher->id ? $day?->status : null)
                ?? $scans->get($session)?->status ?? $scans->get('Weekend')?->status ?? $missingStatus);
            $statuses[$session] = $status;
            if ($status !== null) {
                $minutesByStatus[$status] = ($minutesByStatus[$status] ?? 0) + $minutes;
            }
        }
        return [$statuses, $minutesByStatus];
    }

    public static function weekendNet(?int $gross, ?int $total, Collection $details): ?int
    {
        if ($gross === null || $total === null) {
            return null;
        }

        return min($total, max(0, $gross - $details->where('weekend', true)->sum('total_cents')));
    }
}
