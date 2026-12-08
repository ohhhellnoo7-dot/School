<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TimetableRenewalService
{
    private const SEARCH_SECONDS = 15;

    public function __construct(
        private LessonManagementService $lessons,
        private TeacherManagementService $teachers,
    ) {}

    public function renew(string $batch, ?int $focusClass = null, ?string $focusYear = null): int
    {
        $started = microtime(true);
        $now = now();
        Schedule::withoutGlobalScope('active')->where('reset_batch', $batch)
            ->chunkById(200, function ($originals) use ($batch, $now) {
                DB::table('schedules')->insert($originals->map(fn (Schedule $original) => array_replace(
                    $original->replicate()->getAttributes(),
                    ['cancelled_at' => null, 'reset_batch' => null, 'renewal_batch' => $batch, 'created_at' => $now, 'updated_at' => $now],
                ))->all());
            });

        $focusChanged = $focusClass && $this->swapClassSlots($batch, $focusClass, $focusYear, $started + 8);
        $reassigned = $this->reassignTeachers($batch, $started + 13, $focusClass);
        $copies = Schedule::where('renewal_batch', $batch)->orderBy('id')->get();
        $weekdayChanged = ! $focusChanged && $this->rearrange($copies, TeacherManagementService::DAYS, min(microtime(true) + 2, $started + 14));
        $weekendChanged = $this->rearrange($copies, TeacherManagementService::WEEKEND_DAYS, min(microtime(true) + 1, $started + 14));
        $hoursChanged = $this->moveLessonHours($batch, $started + self::SEARCH_SECONDS, $focusClass, $focusChanged);

        if ($focusClass && ! $this->classChanged($batch, $focusClass, $focusYear)) {
            throw ValidationException::withMessages(['renew' => __('No conflict-free subject change was found for the selected class. The saved timetable is still available to restore.')]);
        }
        if (! $reassigned && ! $weekdayChanged && ! $weekendChanged && ! $hoursChanged && ! $focusChanged) {
            throw ValidationException::withMessages(['renew' => __('No alternative schedule fits the current teacher and classroom constraints. You can still restore the original schedule.')]);
        }

        return $reassigned;
    }

    private function classChanged(string $batch, int $class, ?string $year): bool
    {
        $query = Schedule::withoutGlobalScope('active')->where('school_class_id', $class)
            ->when($year, fn ($lessons) => $lessons->forAcademicYear($year));
        $columns = ['day', 'starts_at', 'subject_id', 'academic_year'];
        $key = fn (Schedule $lesson) => implode('|', [$lesson->academic_year, $lesson->day, $lesson->starts_at]);
        $original = (clone $query)->where('reset_batch', $batch)->whereNotNull('subject_id')->get($columns)->keyBy($key);
        $renewed = (clone $query)->where('renewal_batch', $batch)->whereNull('cancelled_at')
            ->whereNotNull('subject_id')->get($columns)->keyBy($key);

        if ($original->pluck('subject_id')->unique()->count() === 1) {
            return $renewed->keys()->diff($original->keys())->isNotEmpty();
        }

        return $renewed->contains(fn (Schedule $lesson, string $slot) => $original->has($slot)
            && $original[$slot]->subject_id !== $lesson->subject_id);
    }

    private function swapClassSlots(string $batch, int $class, ?string $year, float $deadline): bool
    {
        $week = Schedule::where('renewal_batch', $batch)->whereIn('day', TeacherManagementService::DAYS)
            ->orderBy('starts_at')->orderBy('id')->get();
        $schoolWeek = $week->groupBy('day');
        $dayOrder = array_flip(TeacherManagementService::DAYS);
        $entries = $schoolWeek->collapse()->where('school_class_id', $class)->whereNotNull('classroom_id')
            ->whereNotNull('teacher_id')->whereNotNull('subject_id')
            ->filter(fn ($lesson) => ! $year || ! $lesson->academic_year || $year === $lesson->academic_year)
            ->sortBy([['starts_at', 'asc'], fn ($a, $b) => $dayOrder[$a->day] <=> $dayOrder[$b->day]])
            ->values();
        $moved = [];

        foreach ($entries as $index => $left) {
            if (isset($moved[$left->id])) {
                continue;
            }
            foreach ($entries->slice($index + 1) as $right) {
                if (microtime(true) >= $deadline) {
                    return $moved !== [];
                }
                if (isset($moved[$right->id]) || $left->subject_id === $right->subject_id || $left->academic_year !== $right->academic_year
                    || TeacherManagementService::duration($left->starts_at, $left->ends_at)
                        !== TeacherManagementService::duration($right->starts_at, $right->ends_at)) {
                    continue;
                }
                $moves = $this->linkedSlotMoves($left, $right, $schoolWeek);
                if ($moves === null || array_intersect_key($moves, $moved)) {
                    continue;
                }
                try {
                    DB::transaction(function () use ($moves, $deadline) {
                        $ids = array_keys($moves);
                        Schedule::whereKey($ids)->update(['cancelled_at' => now()]);
                        foreach ($moves as [$lesson, $slot]) {
                            Schedule::withoutGlobalScope('active')->whereKey($lesson->id)->update(
                                $slot->only(['day', 'starts_at', 'ends_at']) + [
                                    'cancelled_at' => null,
                                    'teacher_attendance_starts_on' => max($lesson->teacher_attendance_starts_on, today()->toDateString()),
                                ],
                            );
                        }
                        foreach (Schedule::whereKey($ids)->get() as $candidate) {
                            if (microtime(true) >= $deadline) {
                                throw ValidationException::withMessages(['renew' => __('Schedule search time elapsed.')]);
                            }
                            $this->lessons->validate($candidate);
                        }
                    });

                } catch (ValidationException) {
                    // Try the next pair if either lesson cannot use the proposed slot.
                    continue;
                }

                $destinations = [];
                foreach ($moves as $id => [$lesson, $slot]) {
                    $destinations[$id] = $slot->only(['day', 'starts_at', 'ends_at']);
                    if ($lesson->school_class_id === $class) {
                        $moved[$id] = true;
                    }
                }
                foreach ($moves as $id => [$lesson]) {
                    $lesson->forceFill($destinations[$id]);
                }
                $schoolWeek = $week->groupBy('day');
                break;
            }
        }

        return $moved !== [];
    }

    private function linkedSlotMoves(Schedule $left, Schedule $right, Collection $schoolWeek): ?array
    {
        $moves = [$left->id => [$left, $right], $right->id => [$right, $left]];
        $pending = array_values($moves);
        for ($index = 0; $index < count($pending); $index++) {
            [$lesson, $destination] = $pending[$index];
            $resources = $this->resourceKeys($lesson);
            foreach ($schoolWeek[$destination->day] as $other) {
                if (isset($moves[$other->id])
                    || ($lesson->academic_year && $other->academic_year && $lesson->academic_year !== $other->academic_year)
                    || ! TeacherManagementService::overlaps($destination->starts_at, $destination->ends_at, $other->starts_at, $other->ends_at)
                    || ! array_intersect($resources, $this->resourceKeys($other))) {
                    continue;
                }
                if (! $other->classroom_id || ! $other->school_class_id
                    || $other->starts_at !== $destination->starts_at || $other->ends_at !== $destination->ends_at) {
                    return null;
                }
                $moves[$other->id] = $pending[] = [$other, $lesson];
            }
        }

        return $moves;
    }

    private function reassignTeachers(string $batch, float $deadline, ?int $focusClass): int
    {
        $teachers = User::where('role', 'teacher')->where('status', 'active')->orderBy('id')->get();
        $primary = DB::table('teacher_qualifications')->get(['teacher_id', 'subject_name'])->groupBy('teacher_id');
        $candidates = [];
        foreach ($teachers as $teacher) {
            $programs = $teacher->teachingPrograms();
            $names = $primary->get($teacher->id, collect())->pluck('subject_name')
                ->merge(collect($teacher->secondary_teacher_qualifications ?? [])->only($programs)->flatten())->unique();
            foreach ($names as $name) {
                foreach ($programs as $program) {
                    $candidates[$program][$name][] = $teacher->id;
                }
            }
        }

        $lessons = Schedule::where('renewal_batch', $batch)->whereNotNull('subject_id')
            ->whereNotNull('teacher_id')->with(['subject', 'schoolClass'])->orderBy('id')->get();
        $load = $lessons->groupBy('teacher_id')->map(fn ($entries) => $entries->sum(
            fn ($lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at)
        ));
        $units = $lessons->groupBy(fn ($lesson) => implode('|', [
            $lesson->subject_id, $lesson->academic_year,
            in_array($lesson->day, TeacherManagementService::WEEKEND_DAYS, true) ? 'weekend' : 'weekday',
        ]))->sortBy([
            fn ($a, $b) => (int) ($b->first()->school_class_id === $focusClass) <=> (int) ($a->first()->school_class_id === $focusClass),
            fn ($a, $b) => $load->get($b->first()->teacher_id, 0) <=> $load->get($a->first()->teacher_id, 0),
        ]);
        $unitByLesson = [];
        foreach ($units as $key => $unit) {
            foreach ($unit as $lesson) {
                $unitByLesson[$lesson->id] = $key;
            }
        }
        $teacherDays = [];
        foreach ($lessons as $lesson) {
            $teacherDays[$lesson->teacher_id][$lesson->day][$lesson->id] = $lesson;
        }

        $count = 0;
        $moved = [];
        foreach ($units as $key => $unit) {
            $first = $unit->first();
            $oldTeacher = $first->teacher_id;
            if (isset($moved[$key]) || ! $first->schoolClass || ! $unit->every(fn ($lesson) => $lesson->classroom_id && $lesson->teacher_id === $oldTeacher)) {
                continue;
            }

            $alternatives = collect($candidates[$first->schoolClass->program][$first->subject?->name] ?? [])
                ->reject(fn ($id) => $id === $oldTeacher)->sortBy(fn ($id) => $load->get($id, 0));
            foreach ($alternatives as $teacher) {
                if (microtime(true) >= $deadline) {
                    return $count;
                }
                $work = [[$unit, $oldTeacher, $teacher]];
                $conflicts = $this->teacherConflicts($unit, $teacherDays[$teacher] ?? [], $unitByLesson);
                if (count($conflicts) > 1) {
                    continue;
                }
                $swapKey = $conflicts[0] ?? null;
                if ($swapKey !== null) {
                    $swap = $units[$swapKey];
                    $other = $swap->first();
                    if (isset($moved[$swapKey]) || $other->school_class_id === $first->school_class_id
                        || ! in_array($oldTeacher, $candidates[$other->schoolClass?->program][$other->subject?->name] ?? [], true)
                        || ! $swap->every(fn ($lesson) => $lesson->classroom_id && $lesson->teacher_id === $teacher)
                        || array_diff($this->teacherConflicts($swap, $teacherDays[$oldTeacher] ?? [], $unitByLesson), [$key])) {
                        continue;
                    }
                    $work[] = [$swap, $teacher, $oldTeacher];
                }
                if (! $this->applyTeachers($work, $deadline)) {
                    continue;
                }

                foreach ($work as [$entries, $from, $to]) {
                    $minutes = $entries->sum(fn ($lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at));
                    $load[$from] -= $minutes;
                    $load[$to] = $load->get($to, 0) + $minutes;
                    foreach ($entries as $lesson) {
                        unset($teacherDays[$from][$lesson->day][$lesson->id]);
                        $lesson->teacher_id = $to;
                        $teacherDays[$to][$lesson->day][$lesson->id] = $lesson;
                    }
                    $count += $entries->count();
                }
                $moved[$key] = true;
                if ($swapKey !== null) {
                    $moved[$swapKey] = true;
                }
                break;
            }
        }

        return $count;
    }

    private function teacherConflicts(Collection $unit, array $teacherDays, array $unitByLesson): array
    {
        $keys = [];
        foreach ($unit as $lesson) {
            foreach ($teacherDays[$lesson->day] ?? [] as $other) {
                if ((! $lesson->academic_year || ! $other->academic_year || $lesson->academic_year === $other->academic_year)
                    && TeacherManagementService::overlaps($lesson->starts_at, $lesson->ends_at, $other->starts_at, $other->ends_at)) {
                    $keys[$unitByLesson[$other->id]] = true;
                }
            }
        }

        return array_keys($keys);
    }

    private function applyTeachers(array $work, float $deadline): bool
    {
        try {
            DB::transaction(function () use ($work, $deadline) {
                foreach ($work as [$unit, , $teacher]) {
                    Schedule::whereKey($unit->modelKeys())->update([
                        'teacher_id' => $teacher,
                        'teacher_attendance_starts_on' => today()->toDateString(),
                    ]);
                }
                foreach ($work as [$unit, , $teacher]) {
                    foreach ($unit as $lesson) {
                        if (microtime(true) >= $deadline) {
                            throw ValidationException::withMessages(['renew' => __('Schedule search time elapsed.')]);
                        }
                        $candidate = clone $lesson;
                        $candidate->teacher_id = $teacher;
                        $this->lessons->validate($candidate);
                    }
                }
            });
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    private function moveLessonHours(string $batch, float $deadline, ?int $focusClass, bool $preserveFocusSlots): bool
    {
        $changed = false;
        $lessons = Schedule::where('renewal_batch', $batch)
            ->whereIn('day', TeacherManagementService::DAYS)
            ->with('schoolClass')->orderBy('id')->get()
            ->sortByDesc(fn ($lesson) => $lesson->school_class_id === $focusClass);
        $occupancy = [];
        foreach ($lessons as $lesson) {
            foreach ($this->resourceKeys($lesson) as $key) {
                $occupancy[$lesson->day][$key][] = $lesson;
            }
        }

        $hoursByClass = [];
        foreach ($lessons as $lesson) {
            if (microtime(true) >= $deadline) {
                break;
            }
            if (! $lesson->classroom_id || ! $lesson->schoolClass
                || ($preserveFocusSlots && $lesson->school_class_id === $focusClass)) {
                continue;
            }
            [$opens, $closes] = $hoursByClass[$lesson->school_class_id] ??= $lesson->schoolClass->sessionHours();
            $start = TeacherManagementService::minute($lesson->starts_at);
            $end = TeacherManagementService::minute($lesson->ends_at);
            $first = TeacherManagementService::minute($opens);
            $last = TeacherManagementService::minute($closes) - ($end - $start);
            if ($end <= $start || $start < $first || $start > $last) {
                continue;
            }

            $slots = range($first, $last, 60);
            usort($slots, fn (int $a, int $b) => abs($b - $start) <=> abs($a - $start));
            foreach ($slots as $slot) {
                if (microtime(true) >= $deadline) {
                    return $changed;
                }
                if ($slot === $start) {
                    continue;
                }

                $candidate = clone $lesson;
                $candidate->starts_at = $this->clockTime($slot);
                $candidate->ends_at = $this->clockTime($slot + $end - $start);
                if ($this->occupied($candidate, $occupancy[$lesson->day])) {
                    continue;
                }
                try {
                    $this->lessons->validate($candidate, teacherRules: (bool) $candidate->teacher_id);
                } catch (ValidationException) {
                    continue;
                }

                Schedule::whereKey($lesson->id)->update([
                    'starts_at' => $candidate->starts_at,
                    'ends_at' => $candidate->ends_at,
                    'teacher_attendance_starts_on' => max($lesson->teacher_attendance_starts_on, today()->toDateString()),
                ]);
                $lesson->starts_at = $candidate->starts_at;
                $lesson->ends_at = $candidate->ends_at;
                $changed = true;
                break;
            }
        }

        return $changed;
    }

    private function resourceKeys(Schedule $lesson): array
    {
        return array_keys(array_filter([
            'class:'.$lesson->school_class_id => $lesson->school_class_id,
            'room:'.$lesson->classroom_id => $lesson->classroom_id,
            'teacher:'.$lesson->teacher_id => $lesson->teacher_id,
        ]));
    }

    private function occupied(Schedule $candidate, array $day): bool
    {
        foreach ($this->resourceKeys($candidate) as $key) {
            foreach ($day[$key] ?? [] as $lesson) {
                if ($lesson->id !== $candidate->id
                    && (! $candidate->academic_year || ! $lesson->academic_year || $candidate->academic_year === $lesson->academic_year)
                    && TeacherManagementService::overlaps($lesson->starts_at, $lesson->ends_at, $candidate->starts_at, $candidate->ends_at)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function clockTime(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function rearrange(Collection $copies, array $days, float $deadline): bool
    {
        $lessons = $copies->whereIn('day', $days);
        if ($lessons->isEmpty()) {
            return false;
        }

        // Moving a whole day together preserves the relationships between concurrent lessons.
        foreach ($this->dayMappings($days) as $mapping) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $moving = $lessons->filter(fn (Schedule $lesson) => $mapping[$lesson->day] !== $lesson->day);
            if ($moving->isEmpty()) {
                continue;
            }

            try {
                DB::transaction(function () use ($moving, $mapping, $deadline) {
                    $ids = $moving->modelKeys();
                    Schedule::whereKey($ids)->update(['cancelled_at' => now()]);
                    foreach ($moving->groupBy('day') as $day => $group) {
                        Schedule::withoutGlobalScope('active')->whereKey($group->modelKeys())
                            ->update(['day' => $mapping[$day]]);
                    }
                    Schedule::withoutGlobalScope('active')->whereKey($ids)->update(['cancelled_at' => null]);

                    foreach (Schedule::with('subject')->whereKey($ids)->get() as $lesson) {
                        if (microtime(true) >= $deadline) {
                            throw ValidationException::withMessages(['renew' => __('Schedule search time elapsed.')]);
                        }
                        if ($lesson->classroom_id && $lesson->school_class_id) {
                            $this->lessons->validate($lesson, teacherRules: (bool) $lesson->teacher_id);
                        } elseif ($lesson->subject?->teacher_id && $this->teachers->managed($lesson->subject->teacher_id)) {
                            $this->teachers->validateLesson($lesson->subject, $lesson);
                        }
                    }

                    Schedule::whereKey($ids)->where(fn ($query) => $query->whereNull('teacher_attendance_starts_on')
                        ->orWhere('teacher_attendance_starts_on', '<', today()->toDateString()))
                        ->update(['teacher_attendance_starts_on' => today()->toDateString()]);
                });

                return true;
            } catch (ValidationException) {
                // The candidate was rolled back. Try another arrangement.
            }
        }

        return false;
    }

    private function dayMappings(array $days): iterable
    {
        $count = count($days);
        for ($offset = 1; $offset < $count; $offset++) {
            yield array_combine($days, [...array_slice($days, $offset), ...array_slice($days, 0, $offset)]);
        }

        if ($count > 2) {
            for ($first = 0; $first < $count - 1; $first++) {
                for ($second = $first + 1; $second < $count; $second++) {
                    $swapped = $days;
                    [$swapped[$first], $swapped[$second]] = [$days[$second], $days[$first]];
                    yield array_combine($days, $swapped);
                }
            }
        }
    }
}
