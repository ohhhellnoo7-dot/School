<?php

namespace App\Support;

use App\Models\EveningStudyPeriod;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\TeacherManagementService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class TeacherSessionPrograms
{
    /** Split the proposed session and existing lessons into non-overlapping rows, omitting gaps. */
    public static function sessionTimeRows(int $start, int $end, iterable $lessons): array
    {
        $ranges = [[$start, $end]];
        foreach ($lessons as $lesson) {
            $ranges[] = [TeacherManagementService::minute($lesson->starts_at), TeacherManagementService::minute($lesson->ends_at)];
        }

        $edges = [];
        foreach ($ranges as [$from, $to]) {
            for ($minute = $from; $minute < $to; $minute += 60) {
                $edges[$minute] = ($edges[$minute] ?? 0) + 1;
                $stop = min($minute + 60, $to);
                $edges[$stop] = ($edges[$stop] ?? 0) - 1;
            }
        }
        ksort($edges);
        $rows = [];
        $previous = $start;
        $active = 0;
        foreach ($edges as $minute => $change) {
            if ($active > 0) $rows[] = [$previous, $minute];
            $active += $change;
            $previous = $minute;
        }

        return $rows;
    }

    /** Index the first overlapping lesson by row start and day, including partial hours. */
    public static function gridMatches(array $rows, iterable $lessons): array
    {
        $matches = [];
        foreach ($lessons as $lesson) {
            $from = TeacherManagementService::minute($lesson->starts_at);
            $to = TeacherManagementService::minute($lesson->ends_at);
            $day = $lesson->day;
            foreach ($rows as [$start, $end]) {
                if ($start >= $to) break;
                if ($end > $from) $matches[$start][$day] ??= $lesson;
            }
        }

        return $matches;
    }

    public function slots(): array
    {
        $slots = ['Morning' => [], 'Afternoon' => [], 'evening_1' => [], 'evening_2' => []];
        $evening = EveningStudyPeriod::orderBy('id')->get()->groupBy('program');
        foreach (Program::sessionMap() as $program => $sessions) {
            foreach (array_intersect(['Morning', 'Afternoon'], $sessions) as $session) {
                $hours = config("classrooms.program_session_hours.$program.$session", config("classrooms.sessions.$session"));
                $slots[$session][$program] = ['start' => $hours['starts_at'], 'end' => $hours['ends_at'], 'period' => null];
            }
            if (! in_array('Evening', $sessions, true)) continue;
            foreach ($evening->get($program, collect())->values() as $index => $period) {
                $slots['evening_'.($index + 1)][$program] = [
                    'start' => substr($period->starts_at, 0, 5),
                    'end' => substr($period->ends_at, 0, 5),
                    'period' => $period->id,
                ];
            }
        }

        return $slots;
    }

    public function assignments(array $input, array $previous = [], bool $weekend = false): ?array
    {
        $slots = $this->slots();
        $assignments = [];
        foreach ($input as $slot => $program) {
            if ($program === null || $program === '') continue;
            if (! is_string($program) || ! isset($slots[$slot][$program])) {
                throw ValidationException::withMessages(['teacher_session_programs' => __('Choose a program offered during the selected session.')]);
            }
            $period = $slots[$slot][$program]['period'];
            $existing = $previous[$slot] ?? [];
            $unchanged = ($existing['program'] ?? null) === $program && ($existing['period'] ?? null) === $period;
            $startsOn = today();
            if ($weekend && $startsOn->isWeekday()) $startsOn->next('Saturday');
            if (! $weekend && $startsOn->isWeekend()) $startsOn->nextWeekday();
            $assignments[$slot] = [
                'program' => $program,
                'period' => $period,
                'attendance_starts_on' => $unchanged
                    ? ($existing['attendance_starts_on'] ?? $startsOn->toDateString())
                    : $startsOn->toDateString(),
            ];
            if ($unchanged && isset($existing['subjects'])) {
                $assignments[$slot]['subjects'] = array_values($existing['subjects']);
            } elseif ($unchanged && isset($existing['subject'])) {
                $assignments[$slot]['subjects'] = [$existing['subject']];
            }
            if (! $unchanged || ! empty($existing['assigned_lessons_only'])) {
                $assignments[$slot]['assigned_lessons_only'] = true;
            }
        }

        return $assignments ?: null;
    }

    public function overview(User $teacher, array $slots): array
    {
        if (! $teacher->exists || $teacher->role !== 'teacher') return [];

        $lessons = Schedule::where('teacher_id', $teacher->id)->forAcademicYear(AcademicYear::current())
            ->whereNotNull('subject_id')->with('schoolClass')->get();
        $work = app(TeacherManagementService::class)->periods($teacher)->where('unavailable', false);
        $classes = SchoolClass::where('teacher_id', $teacher->id)->get()
            ->concat(Subject::forTeaching()->where('teacher_id', $teacher->id)->with('schoolClass')->get()->pluck('schoolClass')->filter());
        $overview = [];
        foreach ($slots as $slot => $programs) {
            $session = str_starts_with($slot, 'evening_') ? 'Evening' : $slot;
            $slotLessons = $lessons->filter(function (Schedule $lesson) use ($session, $programs) {
                $class = $lesson->schoolClass;
                if ($class?->session !== $session) return false;
                if ($session !== 'Evening') return true;
                $hours = $programs[$class->program] ?? null;
                return $hours && TeacherManagementService::overlaps($hours['start'], $hours['end'], $lesson->starts_at, $lesson->ends_at);
            });
            $isWorking = $session !== 'Evening' && collect($programs)->contains(fn ($hours) => $work->contains(
                fn ($period) => TeacherManagementService::overlaps($hours['start'], $hours['end'], $period->start_time, $period->end_time)
            ));
            $current = $slotLessons->pluck('schoolClass.program')->filter();
            if ($session !== 'Evening') $current = $current->merge($classes->where('session', $session)->pluck('program')->filter());
            $primaryHours = $programs[$teacher->program] ?? null;
            if ($current->isEmpty() && $isWorking && $primaryHours && $work->contains(
                fn ($period) => TeacherManagementService::overlaps($primaryHours['start'], $primaryHours['end'], $period->start_time, $period->end_time)
            )) {
                $current->push($teacher->program);
            }
            $overview[$slot] = ['busy' => $slotLessons->isNotEmpty() || $isWorking, 'programs' => $current->unique()->values()->all()];
        }

        return $overview;
    }

    public function covers(User $teacher, SchoolClass $class, string $start, string $end, bool $weekend = false, ?string $subject = null): bool
    {
        $assignments = $weekend ? ($teacher->weekend_teaching['sessions'] ?? []) : ($teacher->teacher_session_programs ?? []);
        if ($subject !== null) {
            $assignments = array_filter($assignments, fn ($entry) => in_array(
                $subject,
                $entry['subjects'] ?? array_filter([$entry['subject'] ?? null]),
                true,
            ));
        }
        if ($class->session !== 'Evening') {
            return ($assignments[$class->session]['program'] ?? null) === $class->program;
        }
        $periodIds = collect($assignments)->where('program', $class->program)->pluck('period')->filter();

        return $periodIds->isNotEmpty() && EveningStudyPeriod::whereIn('id', $periodIds)
            ->where('program', $class->program)->where('starts_at', '<=', $start)->where('ends_at', '>=', $end)->exists();
    }

    public function attendanceStartForLesson(User $teacher, Schedule $lesson): string
    {
        $class = $lesson->schoolClass;
        $weekend = in_array($lesson->day, TeacherManagementService::WEEKEND_DAYS, true);
        $assignments = collect($weekend && $teacher->weekend_teaching ? ($teacher->weekend_teaching['sessions'] ?? []) : ($teacher->teacher_session_programs ?? []))
            ->where('program', $class?->program);
        if ($class?->session === 'Evening') {
            $periods = EveningStudyPeriod::whereKey($assignments->pluck('period')->filter()->all())
                ->where('starts_at', '<=', $lesson->starts_at)->where('ends_at', '>=', $lesson->ends_at)->pluck('id')->all();
            $configured = $assignments->whereIn('period', $periods)->min('attendance_starts_on');
        } else {
            $configured = data_get($assignments->get($class?->session), 'attendance_starts_on');
        }

        $date = Carbon::parse(max(today()->toDateString(), $configured ?? ''));
        if ($date->englishDayOfWeek !== $lesson->day) $date->next($lesson->day);

        return $date->toDateString();
    }
}
