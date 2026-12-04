<?php

namespace App\Services;

use App\Models\{EmployeeSalaryAttendance, EmployeeSalaryProfile, Schedule, TeacherAttendance, TeacherSessionAttendance};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class TeacherWeekdaySalary
{
    public const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    public function settings(int $teacherId, Carbon $month): ?object
    {
        return DB::table('teacher_weekday_salary_settings')->where('teacher_id', $teacherId)
            ->where('effective_month', '<=', $month->toDateString())->orderByDesc('effective_month')->first();
    }

    public function earnings(EmployeeSalaryProfile $profile, Carbon $month, Carbon $through): ?array
    {
        $settings = $this->settings($profile->teacher_id, $month);
        if (!$settings) {
            return null;
        }

        if ($settings->type === 'scheduled_daily') {
            return $this->scheduledDailyEarnings($settings, $month, $through);
        }

        $days = json_decode($settings->days, true, flags: JSON_THROW_ON_ERROR);
        $start = $month->copy()->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $through = $through->copy()->min($end)->min(today());
        $records = fn (string $model) => $model::withoutGlobalScope('school-holiday')
            ->where('teacher_id', $profile->teacher_id)
            ->whereDate('date', '>=', $start->toDateString())->whereDate('date', '<=', $through->toDateString())
            ->get()->groupBy(fn ($mark) => $mark->date->toDateString());
        $daily = $records(TeacherAttendance::class);
        $scans = $records(TeacherSessionAttendance::class);
        $overrides = $records(EmployeeSalaryAttendance::class);
        $holidays = app(SchoolHolidayClosure::class);
        $closedDates = $holidays->enabled() ? array_flip($holidays->calendarDates()) : [];

        $lessons = $settings->type === 'hourly'
            ? Schedule::withoutGlobalScope('active')->where('teacher_id', $profile->teacher_id)
                ->where(fn ($query) => $query->whereNull('entry_type')->orWhere('entry_type', Schedule::TYPE_ACADEMIC))
                ->whereIn('day', $days)->where(fn ($query) => $query->whereNull('cancelled_at')->orWhere('cancelled_at', '>=', $start))
                ->with('schoolClass:id,session')->get()->groupBy('day')
            : collect();
        $sessionMinutes = [];
        if ((int) $settings->day_sessions === 2) {
            $sessionMinutes = ['Morning' => 240, 'Afternoon' => 240];
        } elseif ((int) $settings->day_sessions === 1) {
            $sessionMinutes = [$settings->single_day_session => 240];
        }
        if ($settings->evening_sessions) {
            $sessionMinutes['Evening'] = 60 * $settings->evening_sessions;
        }

        $scheduledDays = 0;
        $scheduledMinutes = 0;
        $earned = 0;
        $lateDates = [];
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $weekday = $date->format('l');
            if (!in_array($weekday, $days, true)) {
                continue;
            }
            $scheduledDays++;
            $key = $date->toDateString();
            $minutesBySession = $settings->type === 'hourly'
                ? $lessons->get($weekday, collect())->filter(fn ($lesson) => $lesson->schoolClass?->session
                    && (!$lesson->cancelled_at || $lesson->cancelled_at->toDateString() > $key))
                    ->groupBy(fn ($lesson) => $lesson->schoolClass->session)
                    ->map(fn ($entries) => TeacherManagementService::workingMinutes($entries->map(fn ($lesson) => [
                        'weekday' => $weekday, 'start_time' => $lesson->starts_at, 'end_time' => $lesson->ends_at, 'unavailable' => false,
                    ])))->all()
                : $sessionMinutes;
            $scheduledMinutes += min(array_sum($minutesBySession), $settings->daily_minutes);
            if ($date->gt($through) || $key < $settings->service_started_on) {
                continue;
            }

            $holiday = isset($closedDates[$key]);
            $custom = $overrides->get($key, collect())->keyBy('session');
            $day = $daily->get($key)?->first();
            $sessions = $scans->get($key, collect())->keyBy('session');
            $paidMinutes = 0;
            foreach ($minutesBySession as $session => $minutes) {
                $status = $custom->get($session)?->status ?? $custom->get('All')?->status
                    ?? $day?->status ?? $sessions->get($session)?->status;
                if (in_array($status, ['present', 'late'], true)
                    || ($holiday && $settings->paid_holidays)
                    || ($status === 'excused' && $settings->paid_leave)) {
                    $paidMinutes += $minutes;
                }
                if ($minutes > 0 && $status === 'late') {
                    $lateDates[$key] = true;
                }
            }
            if ($settings->type === 'hourly') {
                $earned += min($paidMinutes, $settings->daily_minutes) * $settings->hourly_cents / 60;
            } elseif ($minutesBySession) {
                $dailyFraction = $paidMinutes / array_sum($minutesBySession);
                $earned += $dailyFraction * ($settings->type === 'daily' ? $settings->daily_cents : $settings->monthly_cents);
            }
        }

        if ($settings->type === 'monthly') {
            $earned /= max(1, $scheduledDays);
        }

        $full = match ($settings->type) {
            'monthly' => $settings->monthly_cents,
            'daily' => $scheduledDays * $settings->daily_cents,
            'hourly' => $scheduledMinutes * $settings->hourly_cents / 60,
        };

        return ['cents' => (int) round($earned), 'full_cents' => (int) round($full), 'late_dates' => array_keys($lateDates)];
    }

    private function scheduledDailyEarnings(object $settings, Carbon $month, Carbon $through): array
    {
        $days = json_decode($settings->days, true, flags: JSON_THROW_ON_ERROR);
        $start = $month->copy()->startOfMonth();
        $end = $start->copy()->endOfMonth();
        $through = $through->copy()->min($end)->min(today());
        $full = 0;
        $earned = 0;
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            if (!in_array($date->format('l'), $days, true)) {
                continue;
            }
            $full += $settings->daily_cents;
            if ($date->lte($through) && $date->toDateString() >= $settings->service_started_on) {
                $earned += $settings->daily_cents;
            }
        }

        return ['cents' => $earned, 'full_cents' => $full, 'late_dates' => [], 'scheduled_daily' => true];
    }
}
