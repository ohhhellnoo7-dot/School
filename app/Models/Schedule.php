<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Schedule extends Model
{
    public const TYPE_ACADEMIC = 'academic';

    public const TYPE_RELAXATION = 'relaxation';

    protected $guarded = [];

    public function save(array $options = [])
    {
        $service = app(\App\Services\TeacherManagementService::class);
        return $service->locked(function () use ($options, $service) {
            if ($this->classroom_id && $this->school_class_id) {
                if ($this->subject_id && ! $this->teacher_id) $this->teacher_id = Subject::findOrFail($this->subject_id)->teacher_id;
                app(\App\Services\LessonManagementService::class)->validate($this);
                return parent::save($options);
            }
            if ($this->subject_id && $this->isDirty(['subject_id', 'day', 'starts_at', 'ends_at', 'room', 'classroom_id'])) {
                $subject = Subject::findOrFail($this->subject_id);
                if ($subject->teacher_id && $service->managed($subject->teacher_id)) $service->validateLesson($subject, $this);
            }
            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::addGlobalScope('active', fn ($q) => $q->whereNull('schedules.cancelled_at'));
        static::saving(function (Schedule $schedule) {
            if ($schedule->subject_id) {
                $subject = Subject::find($schedule->subject_id);
                if ($subject) {
                    $schedule->school_class_id = $subject->school_class_id;
                    if (! $schedule->teacher_id) $schedule->teacher_id = $subject->teacher_id;
                    $schedule->entry_type = self::TYPE_ACADEMIC;
                }
            }
        });
    }

    protected function casts(): array
    {
        return ['generated_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function dashboardSession(): string
    {
        $start = substr($this->starts_at, 0, 5);
        return match (true) {
            $start < '12:00' => 'Morning',
            $start >= '17:00' => 'Evening',
            $start >= '16:30' && ($this->schoolClass ?? $this->subject?->schoolClass)?->session === 'Evening' => 'Evening',
            default => 'Afternoon',
        };
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function scopeForProgram($query, string $program)
    {
        return $query->whereHas('schoolClass', fn ($classes) => $classes->where('program', $program));
    }

    public function scopeVacatedSlots($query)
    {
        return $query->withoutGlobalScope('active')->whereNotNull('cancelled_at')
            ->where(fn ($vacated) => $vacated->where('vacated_by_subject_stop', true)->orWhereNotNull('binned_at'))
            ->whereNotExists(fn ($busy) => $busy->selectRaw('1')->from('schedules as busy')
                ->whereNull('busy.cancelled_at')
                ->whereColumn('busy.school_class_id', 'schedules.school_class_id')
                ->whereColumn('busy.day', 'schedules.day')
                ->where(fn ($year) => $year->whereNull('busy.academic_year')
                    ->orWhereColumn('busy.academic_year', 'schedules.academic_year'))
                ->whereColumn('busy.starts_at', '<', 'schedules.ends_at')
                ->whereColumn('busy.ends_at', '>', 'schedules.starts_at'));
    }

    public function scopeForAcademicYear($query, string $year)
    {
        return $query->where(fn ($lessons) => $lessons->where('academic_year', $year)->orWhereNull('academic_year'));
    }

    public function scopeForTeacherAttendanceOn($query, string $date)
    {
        return $query->where(fn ($lessons) => $lessons->whereNull('teacher_attendance_starts_on')
            ->orWhere('teacher_attendance_starts_on', '<=', $date));
    }

    public function scopeForTeachingTimetable($query, User $teacher)
    {
        return $query->where('schedules.teacher_id', $teacher->id)
            ->when($teacher->teacher_session_programs,
                fn ($lessons) => $lessons->whereHas('schoolClass'),
                fn ($lessons) => $lessons->when($teacher->program, fn ($query, $program) =>
                    $query->where(fn ($days) => $days
                        ->whereHas('schoolClass', fn ($classes) => $classes->where('program', $program))
                        ->orWhere(fn ($weekend) => $weekend
                            ->whereIn('schedules.day', \App\Services\TeacherManagementService::WEEKEND_DAYS)
                            ->whereHas('schoolClass')))));
    }

    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class)->withoutGlobalScope('unmerged');
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id')->withoutGlobalScope('archived');
    }

    public function classroom()
    {
        return $this->belongsTo(Classroom::class);
    }

    public function isRelaxation(): bool
    {
        return $this->entry_type === self::TYPE_RELAXATION;
    }
}
