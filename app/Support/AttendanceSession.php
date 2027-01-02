<?php

namespace App\Support;

use App\Models\Schedule;
use App\Services\TeacherManagementService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AttendanceSession
{
    public const OPTIONS = ['Morning', 'Afternoon', 'Evening'];

    public static function scanNames(string $session): array
    {
        return $session === 'Evening' ? ['Evening', 'Evening 1', 'Evening 2'] : [$session];
    }

    public static function baseScanName(string $session): string
    {
        return in_array($session, ['Evening 1', 'Evening 2'], true) ? 'Evening' : $session;
    }

    public static function eveningScan(Collection $records)
    {
        $records = $records->whereIn('session', self::scanNames('Evening'));
        foreach (['absent', 'late', 'excused', 'present'] as $status) {
            if ($record = $records->firstWhere('status', $status)) return $record;
        }

        return null;
    }

    public static function selected(Request $request, string $key = 'session'): ?string
    {
        return $request->validate([$key => ['nullable', Rule::in(self::OPTIONS)]])[$key] ?? null;
    }

    public static function students(Builder $query, ?string $session): Builder
    {
        return $query->when($session, fn ($q) => $q->whereHas('studyClasses', fn ($classes) => $classes->where('session', $session)));
    }

    public static function classesForDate(Builder $classes, CarbonInterface $date, ?string $session): Builder
    {
        return $classes->when($session, fn ($query) => $query->where('session', $session))
            ->when($date->isWeekend(),
                fn ($query) => $query->whereHas('classGroup', fn ($groups) => $groups->where('class_days', 'weekend')),
                fn ($query) => $query->whereDoesntHave('classGroup', fn ($groups) => $groups->where('class_days', 'weekend')));
    }

    public static function studentsForDate(Builder $query, CarbonInterface $date, ?string $session): Builder
    {
        return $query->where(function ($students) use ($date, $session) {
            $students->whereHas('studyClasses', fn ($classes) => self::classesForDate($classes, $date, $session));
            if (! $date->isWeekend() && $session === null) {
                $students->orWhereDoesntHave('studyClasses');
            }
        });
    }

    public static function teachers(Builder $query, ?string $session): Builder
    {
        return $query->when($session, fn ($q) => $q->where(function ($teachers) use ($session) {
            $teachers->whereHas('classes', fn ($classes) => $classes->where('session', $session))
                ->orWhereHas('subjects.schoolClass', fn ($classes) => $classes->where('session', $session))
                ->orWhereIn('users.id', Schedule::whereHas('schoolClass', fn ($classes) => $classes->where('session', $session))->select('teacher_id'));
        }));
    }

    public static function teachersForDate(Builder $query, CarbonInterface $date, ?string $session): Builder
    {
        if ($date->isWeekend()) {
            return $query->whereIn('users.id', self::scheduledTeacherIds($date, [$date->englishDayOfWeek], $session));
        }

        $weekend = self::scheduledTeacherIds($date, TeacherManagementService::WEEKEND_DAYS, null);
        if ($weekend->isNotEmpty()) {
            $weekday = self::scheduledTeacherIds($date, TeacherManagementService::DAYS, null);
            $query->whereNotIn('users.id', $weekend->diff($weekday));
        }

        return self::teachers($query, $session);
    }

    private static function scheduledTeacherIds(CarbonInterface $date, array $days, ?string $session): Collection
    {
        $schedulesForYear = fn (string $year) => Schedule::whereIn('day', $days)->forAcademicYear($year)
            ->forTeacherAttendanceOn($date->toDateString())
            ->where(fn ($query) => $query->whereNull('entry_type')->orWhere('entry_type', Schedule::TYPE_ACADEMIC))
            ->when($session, fn ($query) => $query->whereHas('schoolClass', fn ($classes) => $classes->where('session', $session)))
            ->whereNotNull('teacher_id');

        $academicYear = $date->year.'-'.($date->year + 1);
        $ids = $schedulesForYear($academicYear)->distinct()->pluck('teacher_id');
        if ($ids->isEmpty()) {
            $previousAcademicYear = ($date->year - 1).'-'.$date->year;
            $ids = $schedulesForYear($previousAcademicYear)->distinct()->pluck('teacher_id');
        }

        if ($session !== null) {
            return $ids;
        }

        $working = DB::table('teacher_working_periods')->whereIn('weekday', $days)->get()->groupBy('teacher_id')
            ->filter(fn ($periods) => TeacherManagementService::workingMinutes($periods) > 0);

        return $ids->merge($working->keys())->unique();
    }
}
