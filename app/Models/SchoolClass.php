<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SchoolClass extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        // Merged records remain available for history, but cannot be selected or enrolled again.
        static::addGlobalScope('unmerged', fn ($query) => $query->whereNull('school_classes.merged_into_class_id'));
        static::saved(function (SchoolClass $class) {
            if ($class->wasChanged('class_group_id') && \Illuminate\Support\Facades\Schema::hasTable('student_class_enrollments')) {
                StudentClassEnrollment::where('school_class_id', $class->id)->update(['class_group_id' => $class->class_group_id]);
            }
            if ($class->wasRecentlyCreated || $class->wasChanged(['teacher_id', 'class_group_id', 'session', 'program', 'shared_timetable_class_id'])) {
                app(\App\Services\NonKhmerClassTeacherAssignments::class)->syncClass($class);
            }
        });
        static::saving(function (SchoolClass $class) {
            if (! $class->shared_timetable_class_id) return;
            $owner = self::findOrFail($class->shared_timetable_class_id);
            if ($owner->id === $class->id || $owner->shared_timetable_class_id || ! $class->class_group_id || $owner->class_group_id !== $class->class_group_id || $owner->program !== $class->program || $owner->session !== $class->session) {
                throw \Illuminate\Validation\ValidationException::withMessages(['shared_timetable_class_id'=>'Shared timetables must use the same class group, program and session, without circular links.']);
            }
        });
    }

    public function timetableOwnerId(): int
    {
        return (int) ($this->shared_timetable_class_id ?: $this->id);
    }

    public function timetableOwner(): SchoolClass
    {
        return $this->shared_timetable_class_id ? self::findOrFail($this->shared_timetable_class_id) : $this;
    }

    public const SESSION_HOURS = ['Morning' => ['07:00', '11:00'], 'Afternoon' => ['13:00', '17:00'], 'Evening' => ['16:30', '18:30']];

    public function sessionHours(): array
    {
        $session = ClassSession::where('class_group_id',$this->class_group_id)->where('session',$this->session)->first();
        if ($session) return [substr($session->starts_at,0,5),substr($session->ends_at,0,5)];
        return $this->program === 'Chinese' && $this->session === 'Evening' ? ['17:30','19:30'] : (self::SESSION_HOURS[$this->session] ?? ['00:00','00:00']);
    }

    public function getLabelAttribute(): string
    {
        return collect([$this->name, $this->section, $this->program, $this->session, ClassGroup::STREAMS[$this->classGroup?->stream] ?? null])->filter()->join(' · ');
    }

    public function sessionTeacher(): ?User
    {
        $group = $this->classGroup;
        $lead = $group?->status === 'active' && $group->program === $this->program ? $group->teacher : null;
        if (!$lead?->teacher_session_programs) {
            return $this->teacher ?? $lead;
        }
        foreach ($lead->teacher_session_programs as $key => $slot) {
            $session = str_starts_with($key, 'evening_') ? 'Evening' : $key;
            if ($session === $this->session && ($slot['program'] ?? null) === $this->program) {
                return $lead;
            }
        }
        return $this->teacher;
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function timetableGrade(): ?int
    {
        $grade = $this->classGroup?->grade;
        if ($grade === null && preg_match('/^(?:Grade\s+)?(\d{1,2})(?:[A-Z]?\b)/i', $this->name, $match)) {
            $grade = $match[1];
        }

        return $grade === null ? null : (int) $grade;
    }

    public function getGradeSectionAttribute(): string
    {
        $name = trim($this->name);
        $section = trim($this->section ?? '');
        if ($section === '' || preg_match('/(?:\s|\d)'.preg_quote($section, '/').'$/i', $name)) {
            return $name;
        }

        return $name.(preg_match('/\d$/', $name) ? '' : ' ').$section;
    }

    public function classGroup()
    {
        return $this->belongsTo(ClassGroup::class);
    }

    public function students()
    {
        return $this->belongsToMany(Student::class, 'student_class_enrollments');
    }

    public function scopeEnrolledFor($query, User $user)
    {
        return $query->whereHas('students', fn ($students) => $students->visibleTo($user));
    }

    public function scopeScheduledForTeacher($query, User $teacher)
    {
        $scheduledClasses = Schedule::forTeachingTimetable($teacher)
            ->forAcademicYear(\App\Support\AcademicYear::current())
            ->whereNotNull('subject_id')
            ->select('school_class_id');

        return $query->where(fn ($classes) => $classes
            ->whereIn('school_classes.id', $scheduledClasses)
            ->orWhereIn('school_classes.shared_timetable_class_id', $scheduledClasses));
    }

    public function subjects()
    {
        return $this->hasMany(Subject::class);
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class);
    }
}
