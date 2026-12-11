<?php

namespace App\Services;

use App\Models\EmployeeSalaryProfile;
use App\Models\EmployeeSalaryPayment;
use App\Models\Schedule;
use App\Models\User;
use App\Support\AttendanceSession;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EmployeeSalaryCalculator
{
    public const WEEKEND_DAYS = TeacherManagementService::WEEKEND_DAYS;

    private array $afternoonOnly = [];

    private array $weekdayMinutes = [];

    public function weekendLessons(): \Illuminate\Database\Eloquent\Builder
    {
        return Schedule::where('entry_type', Schedule::TYPE_ACADEMIC)->whereIn('day', self::WEEKEND_DAYS)->whereNotNull('teacher_id');
    }

    public function weekendWorkPeriods(?array $teacherIds = null): Collection
    {
        $configured = DB::table('teacher_working_periods')->whereIn('weekday', self::WEEKEND_DAYS)
            ->when($teacherIds !== null, fn ($query) => $query->whereIn('teacher_id', $teacherIds))->get()->groupBy('teacher_id');
        $lessons = $this->weekendLessons()->when($teacherIds !== null, fn ($query) => $query->whereIn('teacher_id', $teacherIds))
            ->get(['teacher_id', 'day', 'starts_at', 'ends_at'])->groupBy('teacher_id');

        return $configured->keys()->merge($lessons->keys())->unique()->mapWithKeys(function ($id) use ($configured, $lessons) {
            $periods = $configured->get($id, collect());
            $extra = $lessons->get($id, collect())->reject(fn ($lesson) => $periods->contains(fn ($period) =>
                ! $period->unavailable && $period->weekday === $lesson->day
                && TeacherManagementService::minute($period->start_time) <= TeacherManagementService::minute($lesson->starts_at)
                && TeacherManagementService::minute($period->end_time) >= TeacherManagementService::minute($lesson->ends_at)))
                ->unique(fn ($lesson) => implode('|', [$lesson->day, $lesson->starts_at, $lesson->ends_at]))
                ->map(fn ($lesson) => (object) ['weekday' => $lesson->day, 'start_time' => $lesson->starts_at, 'end_time' => $lesson->ends_at, 'unavailable' => false]);

            return [$id => $periods->concat($extra)];
        });
    }

    public function assignedMinutes(array $teacherIds): Collection
    {
        $lessons = Schedule::where('entry_type', Schedule::TYPE_ACADEMIC)
            ->whereNotIn('day', self::WEEKEND_DAYS)
            ->whereIn('teacher_id', $teacherIds)->get(['teacher_id', 'day', 'starts_at', 'ends_at'])
            ->groupBy('teacher_id');

        foreach ($teacherIds as $id) {
            $this->weekdayMinutes[$id] = $lessons->get($id, collect())->groupBy('day')
                ->map(fn ($entries) => $entries->sum(fn ($lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at)));
        }

        return $lessons->map(fn ($entries, $id) => $this->weekdayMinutes[$id]->sum());
    }

    public function weeklyWorkHours(int $daySessions, int $eveningSessions): int
    {
        return 5 * (4 * $daySessions + $eveningSessions);
    }

    public function baseCents(int $weeklyMinutes): int
    {
        return (int) round($weeklyMinutes * 25000 / (40 * 60));
    }

    public function estimatedWeekdayBaseCents(int $weeklyMinutes, Carbon $month): int
    {
        $rate = app(EmployeeSalaryRates::class)->weekdayHourly($month);
        if ($rate === null) {
            return $this->baseCents($weeklyMinutes);
        }

        $start = $month->copy()->startOfMonth();
        $days = $start->diffInWeekdays($start->copy()->addMonth());

        return (int) round($weeklyMinutes / (5 * 60) * $days * $rate);
    }

    public function fullSalaryCents(EmployeeSalaryProfile|EmployeeSalaryPayment $settings): int
    {
        if ($settings instanceof EmployeeSalaryPayment) {
            return $settings->full_salary_cents ?? $this->baseCents(
                $this->weeklyWorkHours($settings->day_sessions, $settings->evening_sessions) * 60
            );
        }

        $rates = app(EmployeeSalaryRates::class)->amounts();
        $daySalary = match ($settings->day_sessions) {
            2 => $rates['morning'] + $rates['afternoon'],
            1 => $this->singleDaySalary($settings->teacher_id, $rates),
            default => 0,
        };

        return $daySalary + $settings->evening_sessions * $rates['evening'];
    }

    private function singleDaySalary(?int $teacherId, array $rates): int
    {
        if ($teacherId === null || $rates['morning'] === $rates['afternoon']) {
            return $rates['morning'];
        }

        return $rates[strtolower($this->singleDaySession($teacherId))];
    }

    public function singleDaySession(?int $teacherId): string
    {
        if ($teacherId === null) {
            return 'Morning';
        }

        $afternoonOnly = $this->afternoonOnly[$teacherId] ??= AttendanceSession::teachers(User::whereKey($teacherId), 'Afternoon')->exists()
            && ! AttendanceSession::teachers(User::whereKey($teacherId), 'Morning')->exists();

        return $afternoonOnly ? 'Afternoon' : 'Morning';
    }

    public function settledTransitionWeekend(Carbon $month, array $teacherIds): Collection
    {
        $first = Carbon::parse(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH);
        $previous = $first->copy()->subMonthNoOverflow();
        $other = match ($month->toDateString()) {
            $first->toDateString() => $previous,
            $previous->toDateString() => $first,
            default => null,
        };

        return $other
            ? EmployeeSalaryPayment::whereIn('teacher_id', $teacherIds)->whereDate('salary_month', $other)
                ->where('weekend_cents', '>', 0)->pluck('teacher_id')->flip()
            : collect();
    }

    public function calculate(EmployeeSalaryProfile $profile, Carbon $asOf, int $assignedMinutes, ?Collection $workPeriods = null, ?Collection $weekendSettings = null, ?Carbon $weekendMonth = null): array
    {
        $started = $profile->service_started_on;
        $months = max(0, ($asOf->year - $started->year) * 12 + $asOf->month - $started->month);
        if ($started->copy()->addMonthsNoOverflow($months)->gt($asOf)) {
            $months = max(0, $months - 1);
        }
        $quarters = intdiv($months, 3);
        $weeklyMinutes = $this->weeklyWorkHours($profile->day_sessions, $profile->evening_sessions) * 60;
        $workMonth = $asOf->copy()->startOfMonth();
        $rateSettings = app(EmployeeSalaryRates::class);
        $weekdayRate = $rateSettings->weekdayHourly($workMonth);
        if ($weekdayRate !== null) {
            $base = $this->weekdayHourlyPay($profile, $workMonth, $assignedMinutes, $weekdayRate);
            $fullSalary = $this->estimatedWeekdayBaseCents($weeklyMinutes, $workMonth);
        } else {
            $fullSalary = $this->fullSalaryCents($profile);
            $base = $weeklyMinutes > 0 ? (int) round($assignedMinutes * $fullSalary / $weeklyMinutes) : 0;
        }
        $workPeriods ??= $this->weekendWorkPeriods([$profile->teacher_id])->get($profile->teacher_id, collect());
        $minutesByDay = $workPeriods->whereIn('weekday', self::WEEKEND_DAYS)->groupBy('weekday')
            ->map(fn ($periods) => TeacherManagementService::workingMinutes($periods));
        $weekendMonth ??= $asOf;
        $weekendSettings ??= $profile->teacher_id !== null && $minutesByDay->sum() > 0
            ? app(TeacherWeekendSalary::class)->settingsFor([$profile->teacher_id], $weekendMonth)
            : collect();
        $weekendSetting = $weekendSettings->get($profile->teacher_id);
        $weekendMinutes = 0;
        $end = $weekendMonth->copy()->endOfMonth();
        for ($date = $weekendMonth->copy()->startOfMonth(); $date->lte($end); $date->addDay()) {
            if ($date->gte($started)) {
                $scheduledMinutes = $minutesByDay->get($date->format('l'), 0);
                $weekendMinutes += min($scheduledMinutes, $weekendSetting->daily_minutes ?? $scheduledMinutes);
            }
        }
        $weekendRate = $weekendSetting->hourly_cents ?? $rateSettings->amounts()['weekend_hourly'];
        $weekendCents = (int) round($weekendMinutes * $weekendRate / 60);
        $weekdayEligible = $weeklyMinutes > 0 && $started->lte($weekdayRate === null ? $asOf : $workMonth->copy()->endOfMonth());
        $eligible = ($weekdayEligible && $assignedMinutes > 0) || $weekendMinutes > 0;
        $base = ($weekdayEligible ? $base : 0) + $weekendCents;

        $homeroomCents = $started->lte($asOf) ? app(KhmerHomerooms::class)->allowance($profile->teacher_id, $asOf) : 0;

        return ['base_cents' => $eligible ? $base : 0, 'weekend_cents' => $weekendCents, 'homeroom_cents' => $homeroomCents, 'full_salary_cents' => $fullSalary + $weekendCents, 'uses_weekday_hourly_rate' => $weekdayRate !== null, 'raise_cents' => $eligible ? $quarters * 500 : 0,
            'total_cents' => $eligible ? $base + $quarters * 500 : 0, 'completed_quarters' => $quarters,
            'next_raise_on' => $started->copy()->addMonthsNoOverflow(($quarters + 1) * 3), 'eligible' => $eligible];
    }

    public function recordedWeekdayEstimate(EmployeeSalaryPayment $payment, int $assignedMinutes): ?array
    {
        $month = $payment->salary_month;
        $rate = app(EmployeeSalaryRates::class)->weekdayHourly($month);
        $attendanceMonth = app(EmployeeSalaryDeductions::class)->attendanceMonth($month);
        if ($rate === null || $assignedMinutes === 0 || $payment->verified_evening_cents > 0
            || app(TeacherWeekdaySalary::class)->settings($payment->teacher_id, $attendanceMonth)) {
            return null;
        }

        $weeklyMinutes = $this->weeklyWorkHours($payment->day_sessions, $payment->evening_sessions) * 60;

        return [
            $this->weekdayHourlyPay($payment, $month, $assignedMinutes, $rate),
            $this->estimatedWeekdayBaseCents($weeklyMinutes, $month),
        ];
    }

    private function weekdayHourlyPay(EmployeeSalaryProfile|EmployeeSalaryPayment $profile, Carbon $month, int $assignedMinutes, int $rate): int
    {
        return (int) round($this->scheduledWeekdayMinutes($profile, $month, $assignedMinutes) * $rate / 60);
    }

    public function scheduledWeekdayMinutes(EmployeeSalaryProfile|EmployeeSalaryPayment $profile, Carbon $month, int $assignedMinutes): float
    {
        $teacherId = $profile->teacher_id;
        if ($teacherId !== null && !isset($this->weekdayMinutes[$teacherId])) {
            $this->assignedMinutes([$teacherId]);
        }
        $minutesByDay = $this->weekdayMinutes[$teacherId] ?? collect();
        $hasDailyBreakdown = $minutesByDay->sum() === $assignedMinutes;
        // Older session-stop snapshots store only the weekly total.
        $minutes = 0;
        $end = $month->copy()->endOfMonth()->startOfDay();
        $start = $month->copy()->max($profile->service_started_on);
        for ($date = $start; $date->lte($end); $date->addDay()) {
            if ($date->isWeekday()) {
                $minutes += $hasDailyBreakdown ? $minutesByDay->get($date->format('l'), 0) : $assignedMinutes / 5;
            }
        }

        return $minutes;
    }
}
