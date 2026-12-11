<?php

namespace App\Services;

use App\Models\{EmployeeSalaryAttendance, EmployeeSalaryProfile, Schedule, TeacherAttendance, TeacherSessionAttendance, User};
use App\Support\AttendanceSession;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TeacherWeekdaySalary
{
    public const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    public function settings(int $teacherId, Carbon $month): ?object
    {
        return DB::table('teacher_weekday_salary_settings')->where('teacher_id', $teacherId)
            ->where('effective_month', '<=', $month->toDateString())->orderByDesc('effective_month')->first();
    }

    public function completedSessionPay(User $teacher, EmployeeSalaryProfile $profile, Carbon $month, Collection $daily, Collection $scans, Collection $overrides): int
    {
        $settings = $this->settings($teacher->id, $month);
        $rate = $settings?->type === 'hourly' ? $settings->hourly_cents
            : app(EmployeeSalaryRates::class)->weekdayHourly($month);
        if ($rate === null) return 0;

        $daySessions = match ($profile->day_sessions) {
            2 => ['Morning', 'Afternoon'],
            1 => [app(EmployeeSalaryCalculator::class)->singleDaySession($teacher->id)],
            default => [],
        };
        $assignments = collect($teacher->teacher_session_programs ?? []);
        $evening = $assignments->filter(fn (array $assignment, string $slot) => str_starts_with($slot, 'evening_'));
        $sessions = $profile->evening_sessions ? [...$daySessions, 'Evening'] : $daySessions;
        $lessonsBySession = $this->sessionLessons($teacher, $month, $sessions);
        if ($lessonsBySession->isEmpty()) return 0;
        $today = today();
        $holidays = app(SchoolHolidayClosure::class);
        $closedDates = array_flip($holidays->closedDates());
        $minutes = 0;

        // Scans also create daily summaries. Only a staff-entered daily mark confirms the full day.
        $confirmedDays = $daily->filter(fn (TeacherAttendance $mark) => $mark->recorded_by !== null
            && (int) $mark->recorded_by !== $teacher->id);
        foreach ($scans->concat($overrides)->concat($confirmedDays)->filter(fn ($mark) => $mark->date->isSameMonth($month)
            && $mark->date->isWeekday() && $mark->date->lte($today) && $mark->date->gte($profile->service_started_on))
            ->groupBy(fn ($mark) => $mark->date->toDateString()) as $date => $marks) {
            if (isset($closedDates[$date])) continue;
            $manual = $marks->filter(fn ($mark) => $mark instanceof EmployeeSalaryAttendance)->keyBy('session');
            $scanned = $marks->filter(fn ($mark) => $mark instanceof TeacherSessionAttendance)->keyBy('session');
            $confirmedDay = $marks->first(fn ($mark) => $mark instanceof TeacherAttendance);
            $eveningCount = $evening->isEmpty() ? $profile->evening_sessions : $evening
                ->filter(fn ($assignment) => ($assignment['attendance_starts_on'] ?? $date) <= $date)->count();
            $sessionMinutes = [];
            foreach ($lessonsBySession as $session => $lessons) {
                $scheduled = $lessons->where('day', $marks->first()->date->format('l'))
                    ->filter(fn (Schedule $lesson) => (!$lesson->cancelled_at || $lesson->cancelled_at->toDateString() > $date)
                        && (!$lesson->teacher_attendance_starts_on || $lesson->teacher_attendance_starts_on <= $date));
                $limit = $session === 'Evening' ? 60 * min($profile->evening_sessions, $eveningCount) : 240;
                $sessionMinutes[$session] = min($limit, TeacherManagementService::workingMinutes($scheduled->map(fn (Schedule $lesson) => [
                    'weekday' => $lesson->day, 'start_time' => $lesson->starts_at, 'end_time' => $lesson->ends_at, 'unavailable' => false,
                ])));
            }
            foreach ($sessionMinutes as $session => $duration) {
                if (($assignments->get($session)['attendance_starts_on'] ?? $date) > $date) continue;
                if ($confirmedDay?->isPaidExcuse()) {
                    $minutes += $duration;
                    continue;
                }
                $scan = $scanned->get($session);
                $status = $manual->get($session)?->status ?? $manual->get('All')?->status ?? $confirmedDay?->status;
                $split = $scanned->whereIn('session', ['Evening 1', 'Evening 2']);
                if ($session === 'Evening' && $status === null && $split->isNotEmpty()) {
                    $minutes += $this->paidSplitMinutes($split, $duration, requireCheckout: true);
                    continue;
                }
                if ($date >= EmployeeSalaryDeductions::FORGOT_SCAN_START && $duration > 0
                    && $this->missedCheckout($scan) && $scan->status === 'late'
                    && $scan->scheduled_start && ! $manual->has($session) && ! $manual->has('All')) {
                    $lateHours = (int) floor(max(0, $scan->scheduled_start->diffInMinutes($scan->scanned_at, false)) / 60);
                    $minutes -= min($duration, $lateHours * 60);
                    continue;
                }
                if ($status === null && $scan && (! $scan->scanned_at || $scan->recordedEnd())) {
                    $status = $scan->status;
                    if ($scan->scheduled_start && $scan->scheduled_end) {
                        $duration = min($duration, (int) $scan->scheduled_start->diffInMinutes($scan->scheduled_end));
                    }
                }
                if (in_array($status, ['present', 'late'], true)) $minutes += $duration;
            }
        }

        return (int) round(max(0, $minutes) * $rate / 60);
    }

    private function sessionLessons(User $teacher, Carbon $month, array $sessions): Collection
    {
        $academicYear = $month->year.'-'.($month->year + 1);
        $ownLessons = Schedule::withoutGlobalScope('active')->where('teacher_id', $teacher->id)
            ->where(fn ($query) => $query->whereNull('entry_type')->orWhere('entry_type', Schedule::TYPE_ACADEMIC))
            ->where(fn ($query) => $query->whereNull('cancelled_at')->orWhere('cancelled_at', '>=', $month))
            ->whereIn('day', self::DAYS)->forAcademicYear($academicYear)->with('schoolClass')->get();
        $referenceLessons = app(TeachingAttendance::class)->classroomReferenceLessons($teacher, $academicYear);

        return collect($ownLessons->all())->concat($referenceLessons)->whereIn('day', self::DAYS)
            ->filter(fn (Schedule $lesson) => in_array($lesson->schoolClass?->session, $sessions, true))
            ->groupBy(fn (Schedule $lesson) => $lesson->schoolClass->session);
    }

    public function missedCheckout(?TeacherSessionAttendance $scan): bool
    {
        return $scan?->scanned_at && ! $scan->recordedEnd()
            && now()->gt($scan->scheduled_end ?? $scan->date->copy()->endOfDay());
    }

    private function paidSplitMinutes(Collection $marks, int $maximum, bool $requireCheckout = false): int
    {
        $minutes = $marks->filter(fn ($mark) => in_array($mark->status, ['present', 'late'], true)
            && (!$requireCheckout || !$mark->scanned_at || $mark->recordedEnd()))
            ->sum(fn ($mark) => $mark->scheduled_start && $mark->scheduled_end
                ? max(0, (int) $mark->scheduled_start->diffInMinutes($mark->scheduled_end, false)) : 60);

        return min($maximum, $minutes);
    }

    public function verifiedEveningMinutes(EmployeeSalaryProfile $profile, Carbon $month, Carbon $through, Collection $scans, Collection $overrides, Collection $daily): array
    {
        if (! $profile->evening_sessions) return [];
        $teacher = User::find($profile->teacher_id);
        if (! collect($teacher?->teacher_session_programs)->keys()->contains(fn ($slot) => str_starts_with($slot, 'evening_'))) return [];

        $through = $through->copy()->min(today());
        $marks = $scans->concat($overrides)->concat($daily->filter->isPaidExcuse())->filter(
            fn ($mark) => ($mark instanceof TeacherAttendance || in_array($mark->session, [...AttendanceSession::scanNames('Evening'), 'All'], true))
            && $mark->date->isWeekday() && $mark->date->isSameMonth($month)
            && $mark->date->gte($profile->service_started_on) && $mark->date->lte($through));
        $attendance = app(TeachingAttendance::class);
        $holidays = app(SchoolHolidayClosure::class);
        $paidDates = collect(array_keys($holidays->daysOff()))->filter(function ($date) use ($profile, $month, $through) {
            $day = Carbon::parse($date);

            return $day->isWeekday() && $day->isSameMonth($month)
                && $day->gte($profile->service_started_on) && $day->lte($through);
        });
        $byDate = $marks->groupBy(fn ($mark) => $mark->date->toDateString());
        $verified = [];
        foreach ($byDate->keys()->merge($paidDates)->unique() as $date) {
            $dayMarks = $byDate->get($date, collect());
            $manual = $dayMarks->filter(fn ($mark) => $mark instanceof EmployeeSalaryAttendance)->keyBy('session');
            $split = $dayMarks->whereIn('session', ['Evening 1', 'Evening 2'])->keyBy('session');
            $paidDayOff = $paidDates->contains($date);
            $status = $manual->get('Evening')?->status ?? $manual->get('All')?->status
                ?? $dayMarks->first(fn ($mark) => $mark instanceof TeacherSessionAttendance && $mark->scanned_at)?->status;
            $paidExcuse = $dayMarks->contains(fn ($mark) => $mark instanceof TeacherAttendance);
            if (!$paidDayOff
                && ((!$paidExcuse && !in_array($status, ['present', 'late'], true)) || $holidays->holiday($date))) continue;

            $day = \Illuminate\Support\Carbon::parse($date);
            $ownLessons = $attendance->periods($teacher, $day)->get();
            $periods = collect($attendance->assignedSessionPrograms($teacher, $day))
                ->filter(fn ($assignment) => $assignment['session'] === 'Evening'
                    && $assignment['attendanceStartsOn'] && $assignment['attendanceStartsOn'] <= $date)
                ->filter(function ($assignment) use ($split, $manual, $paidDayOff, $paidExcuse) {
                    if ($split->isEmpty() || $manual->isNotEmpty() || $paidDayOff || $paidExcuse) return true;
                    $scan = $split->get('Evening '.substr($assignment['slot'], -1));

                    return $scan?->scanned_at && in_array($scan->status, ['present', 'late'], true);
                })
                ->pluck('classLessons')->flatten(1)->reject(fn ($lesson) => $ownLessons->contains(fn ($own) =>
                    TeacherManagementService::overlaps($own->starts_at, $own->ends_at, $lesson->starts_at, $lesson->ends_at)));
            $minutes = TeacherManagementService::workingMinutes($periods->map(fn ($lesson) => [
                'weekday' => $lesson->day, 'start_time' => $lesson->starts_at, 'end_time' => $lesson->ends_at, 'unavailable' => false,
            ]));
            if ($minutes) $verified[$date] = min($profile->evening_sessions * 60, $minutes);
        }

        return $verified;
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
        $verifiedEvening = $settings->type === 'hourly'
            ? $this->verifiedEveningMinutes($profile, $month, $through, $scans->collapse(), $overrides->collapse(), $daily->collapse()) : [];
        $holidays = app(SchoolHolidayClosure::class);
        $closedDates = $holidays->enabled() ? array_flip($holidays->calendarDates()) : [];
        $paidDaysOff = $holidays->daysOff();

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
            $paidDayOff = isset($paidDaysOff[$key]);
            $custom = $overrides->get($key, collect())->keyBy('session');
            $day = $daily->get($key)?->first();
            $sessions = $scans->get($key, collect())->keyBy('session');
            $paidMinutes = $verifiedEvening[$key] ?? 0;
            foreach ($minutesBySession as $session => $minutes) {
                $status = $custom->get($session)?->status ?? $custom->get('All')?->status
                    ?? $day?->status ?? $sessions->get($session)?->status;
                $split = $sessions->whereIn('session', ['Evening 1', 'Evening 2']);
                if ($session === 'Evening' && $split->isNotEmpty() && !$paidDayOff && !$day?->isPaidExcuse()
                    && !($holiday && $settings->paid_holidays) && !$custom->has('Evening') && !$custom->has('All')
                    && ($day === null || (int) $day->recorded_by === $profile->teacher_id)) {
                    $paidMinutes += $this->paidSplitMinutes($split, $minutes);
                    if ($minutes > 0 && $split->contains('status', 'late')) $lateDates[$key] = true;
                    continue;
                }
                if ($paidDayOff || $day?->isPaidExcuse() || in_array($status, ['present', 'late'], true)
                    || ($holiday && $settings->paid_holidays)
                    || ($status === 'excused' && $settings->paid_leave)) {
                    $paidMinutes += $minutes;
                }
                if (!$paidDayOff && !$day?->isPaidExcuse() && $minutes > 0 && $status === 'late') {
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
