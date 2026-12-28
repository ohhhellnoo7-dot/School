<?php

namespace App\Services;

use App\Models\ClassGroup;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;

class NonKhmerClassTeacherAssignments
{
    public function syncSubject(Subject $subject): void
    {
        $class = $subject->schoolClass;
        if (! $class || $class->program === 'Khmer') return;

        $owner = $class->timetableOwner()->loadMissing(['teacher', 'classGroup.teacher']);
        $teacher = $owner->sessionTeacher();
        if (! $teacher) return;

        DB::table('subjects')->where('id', $subject->id)->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('teacher_id')->orWhere('teacher_id', '!=', $teacher->id))
            ->update(['teacher_id' => $teacher->id, 'updated_at' => now()]);

        Schedule::where('subject_id', $subject->id)->where('entry_type', Schedule::TYPE_ACADEMIC)
            ->where(fn ($query) => $query->whereNull('teacher_id')->orWhere('teacher_id', '!=', $teacher->id))
            ->update(['teacher_id' => $teacher->id, 'teacher_attendance_starts_on' => today()->toDateString()]);
    }

    public function syncClass(SchoolClass $class): void
    {
        if ($class->program === 'Khmer') return;

        $owner = $class->timetableOwner()->loadMissing(['teacher', 'classGroup.teacher']);
        $teacher = $owner->sessionTeacher();
        if (! $teacher) return;

        $subjectIds = Subject::where('school_class_id', $owner->id)->pluck('id');
        if ($subjectIds->isEmpty()) return;

        DB::table('subjects')->whereIn('id', $subjectIds)->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('teacher_id')->orWhere('teacher_id', '!=', $teacher->id))
            ->update(['teacher_id' => $teacher->id, 'updated_at' => now()]);

        Schedule::where('school_class_id', $owner->id)->whereIn('subject_id', $subjectIds)
            ->where('entry_type', Schedule::TYPE_ACADEMIC)
            ->where(fn ($query) => $query->whereNull('teacher_id')->orWhere('teacher_id', '!=', $teacher->id))
            ->update(['teacher_id' => $teacher->id, 'teacher_attendance_starts_on' => today()->toDateString()]);
    }

    public function syncGroup(ClassGroup $group): void
    {
        if ($group->program === 'Khmer') return;

        $group->schoolClasses()->get()->each(fn (SchoolClass $class) => $this->syncClass($class));
    }
}
