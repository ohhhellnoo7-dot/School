<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Subject extends Model
{
    use SoftDeletes;

    protected static function booted(): void
    {
        static::saved(fn (Subject $subject) => app(\App\Services\NonKhmerClassTeacherAssignments::class)->syncSubject($subject));
    }

    protected $guarded = [];

    protected $casts = ['schedule_targets' => 'array'];

    // Null keeps the original curriculum. Zero explicitly stops this offering.
    public function scheduleTarget(string $year, string $week): ?int
    {
        return $this->schedule_targets[$year][$week] ?? $this->schedule_targets['default'] ?? null;
    }

    public function scopeForTeaching($query)
    {
        return $query->where(fn ($q) => $q->whereNull('required_weekly_minutes')->orWhere('required_weekly_minutes', '>', 0));
    }

    public function save(array $options = [])
    {
        $service = app(\App\Services\TeacherManagementService::class);
        return $service->locked(function () use ($options, $service) {
            if ($this->teacher_id && $service->managed($this->teacher_id) && $this->isDirty(['teacher_id', 'name', 'school_class_id'])) {
                $this->unsetRelation('schoolClass');
                $service->validateSubject($this);
            }
            $result = parent::save($options);
            if ($result && $this->wasChanged('teacher_id')) {
                Schedule::where('subject_id', $this->id)->update([
                    'teacher_id' => $this->teacher_id, 'teacher_attendance_starts_on' => today()->toDateString(),
                ]);
            }
            return $result;
        });
    }

    public function curriculumRequirement()
    {
        return $this->belongsTo(CurriculumRequirement::class);
    }

    public function schoolClass()
    {
        return $this->belongsTo(SchoolClass::class)->withoutGlobalScope('unmerged');
    }

    public function teacher()
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    public function schedules()
    {
        return $this->hasMany(Schedule::class);
    }
}
