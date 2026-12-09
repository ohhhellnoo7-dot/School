<?php

namespace App\Services;

use App\Models\ClassGroup;
use App\Models\Schedule;
use App\Models\SchoolClass;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TimetableTeachingAssignments
{
    private const TABLES = ['subjects', 'school_classes', 'class_groups', 'classroom_bookings'];

    private const HOMEROOM_FIELDS = ['homeroom_teacher_id', 'second_homeroom_teacher_id', 'homeroom_sessions', 'homeroom_starts_on'];

    public function clearClass(SchoolClass $owner, array $scope): array
    {
        $ids = $scope['class_ids'];
        $snapshot = ['class_scope' => $scope, 'rows' => [], 'bookings' => []];
        // Assignments and reservations have no year field and can still serve another year.
        if (Schedule::whereIn('school_class_id', $ids)->exists()) {
            return $snapshot;
        }

        $queries = [
            'subjects' => DB::table('subjects')->whereIn('school_class_id', $ids),
            'school_classes' => DB::table('school_classes')->whereIn('id', $ids),
        ];
        if ($group = $owner->classGroup) {
            $siblings = SchoolClass::where('class_group_id', $group->id)->whereNotIn('id', $ids);
            if (! (clone $siblings)->where('session', $owner->session)->exists()) {
                $bookings = DB::table('classroom_bookings')->where('class_group_id', $group->id)
                    ->whereIn('class_session_id', DB::table('class_sessions')->where('class_group_id', $group->id)
                        ->where('session', $owner->session)->select('id'));
                $snapshot['bookings'] = $bookings->get()->all();
                $bookings->delete();
            }
            if (! $siblings->exists()) {
                $queries['class_groups'] = DB::table('class_groups')->where('id', $group->id);
                if ($group->homeroomAssignments()) {
                    $snapshot['homerooms'][$group->id] = $group->only(self::HOMEROOM_FIELDS);
                    $snapshot['homeroom_history'][$group->id] = DB::table('homeroom_assignment_history')
                        ->where('class_group_id', $group->id)->get()->map(fn ($row) => (array) $row)->all();
                    app(KhmerHomerooms::class)->changeAssignment($group, []);
                }
            }
        }

        foreach ($queries as $table => $query) {
            $assigned = $query->whereNotNull('teacher_id');
            if ($rows = $assigned->pluck('teacher_id', 'id')->all()) {
                $snapshot['rows'][$table] = $rows;
                $assigned->update(['teacher_id' => null]);
            }
        }

        return $snapshot;
    }

    public function restoreClass(string $batch, array $snapshot): void
    {
        $scope = $snapshot['class_scope'];
        $message = __('The previous class schedule could not be restored because a classroom, teacher, or class assignment has changed.');
        $active = Schedule::forAcademicYear($scope['academic_year']);
        if ((clone $active)->whereIn('school_class_id', $scope['class_ids'])->exists()) {
            throw ValidationException::withMessages(['restore' => $message]);
        }
        $cancelled = Schedule::withoutGlobalScope('active')->where('reset_batch', $batch);
        foreach ($cancelled->get() as $lesson) {
            if (! $lesson->teacher_id && ! $lesson->classroom_id) {
                continue;
            }
            $conflicts = (clone $active)->where('day', $lesson->day)
                ->where('starts_at', '<', $lesson->ends_at)->where('ends_at', '>', $lesson->starts_at)
                ->where(function ($query) use ($lesson) {
                    if ($lesson->teacher_id) $query->orWhere('teacher_id', $lesson->teacher_id);
                    if ($lesson->classroom_id) $query->orWhere('classroom_id', $lesson->classroom_id);
                });
            if ($conflicts->exists()) {
                throw ValidationException::withMessages(['restore' => $message]);
            }
        }
        foreach ($snapshot['rows'] as $table => $rows) {
            if (DB::table($table)->whereIn('id', array_keys($rows))->whereNotNull('teacher_id')->exists()) {
                throw ValidationException::withMessages(['restore' => $message]);
            }
            $this->write($table, $rows);
        }
        if (ClassGroup::whereKey(array_keys($snapshot['homerooms'] ?? []))
            ->where(fn ($query) => $query->whereNotNull('homeroom_teacher_id')->orWhereNotNull('second_homeroom_teacher_id'))->exists()) {
            throw ValidationException::withMessages(['restore' => $message]);
        }
        try {
            if ($snapshot['bookings']) DB::table('classroom_bookings')->insert($snapshot['bookings']);
            $cancelled->update(['cancelled_at' => null, 'reset_batch' => null]);
            $this->restoreHomerooms($snapshot);
        } catch (QueryException $exception) {
            if (! str_starts_with((string) $exception->getCode(), '23')) throw $exception;
            throw ValidationException::withMessages(['restore' => $message]);
        }
    }

    public function clear(?string $program = null): array
    {
        $snapshot = ['program' => $program];
        foreach (self::TABLES as $table) {
            $assigned = $this->assignments($table, $program)->whereNotNull('teacher_id');
            $snapshot[$table] = $assigned->pluck('teacher_id', 'id')->all();
            $assigned->update(['teacher_id' => null]);
        }

        $groups = $this->assignments('class_groups', $program)->where(fn ($query) => $query->whereNotNull('homeroom_teacher_id')
            ->orWhereNotNull('second_homeroom_teacher_id'));
        $snapshot['homerooms'] = $groups->get(['id', ...self::HOMEROOM_FIELDS])->keyBy('id')
            ->map(fn ($row) => array_diff_key((array) $row, ['id' => true]))->all();
        $groups->update(['homeroom_teacher_id' => null, 'second_homeroom_teacher_id' => null, 'homeroom_starts_on' => null]);

        return $snapshot;
    }

    public function restore(array $snapshot): void
    {
        foreach (self::TABLES as $table) {
            $this->assignments($table, $snapshot['program'] ?? null)->whereNotNull('teacher_id')->update(['teacher_id' => null]);
            $this->write($table, $snapshot[$table] ?? []);
        }
        $this->restoreHomerooms($snapshot);
    }

    public function restoreHomerooms(array $snapshot): void
    {
        foreach ($snapshot['homerooms'] ?? [] as $id => $fields) {
            DB::table('class_groups')->where('id', $id)->update($fields);
        }
        foreach ($snapshot['homeroom_history'] ?? [] as $id => $rows) {
            DB::table('homeroom_assignment_history')->where('class_group_id', $id)->delete();
            DB::table('homeroom_assignment_history')->insert($rows);
        }
    }

    public function swapHomerooms(?int $left, ?int $right, array &$snapshot): void
    {
        $this->restoreHomerooms($snapshot);
        $groups = ClassGroup::whereKey([$left, $right])->get()->keyBy('id');
        $a = $groups[$left]->homeroomAssignments();
        $b = $groups[$right]->homeroomAssignments();
        if ($a === $b) {
            return;
        }

        foreach ([$left => $b, $right => $a] as $id => $assignments) {
            $group = $groups[$id];
            $snapshot['homerooms'][$id] ??= $group->only(self::HOMEROOM_FIELDS);
            $snapshot['homeroom_history'][$id] = DB::table('homeroom_assignment_history')
                ->where('class_group_id', $id)->get()->map(fn ($row) => (array) $row)->all();
            app(KhmerHomerooms::class)->changeAssignment($group, $assignments);
        }
    }

    public function publish(string $batch, array $snapshot): void
    {
        $lessons = Schedule::where('renewal_batch', $batch)->whereNotNull('teacher_id')
            ->where('entry_type', Schedule::TYPE_ACADEMIC)->with('schoolClass')->get()->toBase();
        $subjectTeachers = $lessons->whereNotNull('subject_id')->groupBy('subject_id')
            ->map(fn ($entries) => $entries->pluck('teacher_id')->countBy()->sortDesc()->keys()->first());

        $aliases = DB::table('subjects as alias')->join('school_classes as class', 'class.id', '=', 'alias.school_class_id')
            ->join('subjects as owner', fn ($join) => $join->on('owner.school_class_id', '=', 'class.shared_timetable_class_id')
                ->on('owner.name', '=', 'alias.name'))
            ->whereIn('owner.id', $subjectTeachers->keys())
            ->select(['owner.id as owner_id', 'alias.id as alias_id'])->get()->pluck('owner_id', 'alias_id');
        $this->write('subjects', $subjectTeachers->union($aliases->map(fn ($id) => $subjectTeachers->get($id))->filter())->all());

        $byClass = $lessons->groupBy('school_class_id');
        $byGroup = $lessons->filter(fn ($lesson) => $lesson->schoolClass?->class_group_id)
            ->groupBy(fn ($lesson) => $lesson->schoolClass->class_group_id);
        foreach (['school_classes' => $byClass, 'class_groups' => $byGroup] as $table => $groups) {
            $teachers = $groups->only(array_keys($snapshot[$table] ?? []))
                ->map(fn ($entries) => $entries->pluck('teacher_id')->countBy()->sortDesc()->keys()->first());
            $this->write($table, $teachers->all());
        }

        $bookings = DB::table('classroom_bookings')->whereIn('id', array_keys($snapshot['classroom_bookings'] ?? []))->get();
        $bookingTeachers = $bookings->mapWithKeys(function ($booking) use ($byGroup) {
            $teachers = $byGroup->get($booking->class_group_id, collect())->where('day', $booking->day_of_week)
                ->where('classroom_id', $booking->classroom_id)->filter(fn ($lesson) => TeacherManagementService::overlaps(
                    $lesson->starts_at, $lesson->ends_at, $booking->starts_at, $booking->ends_at,
                ))->pluck('teacher_id')->unique();

            return $teachers->count() === 1 ? [$booking->id => $teachers->first()] : [];
        });
        $this->write('classroom_bookings', $bookingTeachers->all());
    }

    private function assignments(string $table, ?string $program)
    {
        $query = DB::table($table);
        if ($program === null) {
            return $query;
        }

        return match ($table) {
            'subjects' => $query->whereIn('school_class_id', DB::table('school_classes')->where('program', $program)->select('id')),
            'classroom_bookings' => $query->whereIn('class_group_id', DB::table('class_groups')->where('program', $program)->select('id')),
            default => $query->where('program', $program),
        };
    }

    private function write(string $table, array $assignments): void
    {
        $available = DB::table('users')->whereIn('id', array_unique($assignments))->pluck('id')->flip();
        foreach (collect($assignments)->groupBy(fn ($teacher) => $teacher, preserveKeys: true) as $teacher => $rows) {
            if ($available->has($teacher)) {
                DB::table($table)->whereIn('id', $rows->keys())->update(['teacher_id' => $teacher]);
            }
        }
    }
}
