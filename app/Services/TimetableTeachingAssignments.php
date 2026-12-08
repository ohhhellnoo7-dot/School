<?php

namespace App\Services;

use App\Models\Schedule;
use Illuminate\Support\Facades\DB;

class TimetableTeachingAssignments
{
    private const TABLES = ['subjects', 'school_classes', 'class_groups', 'classroom_bookings'];

    public function clear(): array
    {
        $snapshot = [];
        foreach (self::TABLES as $table) {
            $assigned = DB::table($table)->whereNotNull('teacher_id');
            $snapshot[$table] = $assigned->pluck('teacher_id', 'id')->all();
            $assigned->update(['teacher_id' => null]);
        }

        return $snapshot;
    }

    public function restore(array $snapshot): void
    {
        foreach (self::TABLES as $table) {
            DB::table($table)->whereNotNull('teacher_id')->update(['teacher_id' => null]);
            $this->write($table, $snapshot[$table] ?? []);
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
        $this->write('subjects', $subjectTeachers->union($aliases->map(fn ($id) => $subjectTeachers[$id]))->all());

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
