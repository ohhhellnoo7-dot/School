<?php

namespace App\Services;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Collection;

class ClassResetDraft
{
    public const TRANSFER_MINUTES = 60;

    public function usesWeekendTargets(SchoolClass $class, Collection $days, ?string $week = null): bool
    {
        if (!in_array($class->program, ['English', 'Japan', 'Chinese'], true)) return false;
        if ($week) return $week === 'weekend';

        return $class->classGroup?->class_days === 'weekend'
            || ($days->isNotEmpty() && $days->diff(TeacherManagementService::WEEKEND_DAYS)->isEmpty());
    }

    public function target(Subject $subject, Collection $originalMinutes, array $snapshot, int $fallback = 0, bool $weekendTargets = false): int
    {
        if (isset($snapshot['draft_targets'][$subject->id])) {
            return (int) $snapshot['draft_targets'][$subject->id];
        }

        $minutes = $subject->required_weekly_minutes ?: $originalMinutes->get($subject->id, $fallback);
        return $weekendTargets && $minutes > 0 ? 60 : (int) $minutes;
    }

    public function subjects(object $reset, Collection $originalMinutes)
    {
        return Subject::where(fn ($query) => $query->where('school_class_id', $reset->timetable_owner_id)
            ->orWhereIn('id', $originalMinutes->keys()));
    }

    public function originalLessons(object $reset): Collection
    {
        return Schedule::withoutGlobalScope('active')->where('reset_batch', $reset->batch)
            ->where('school_class_id', $reset->timetable_owner_id)->forAcademicYear($reset->academic_year)
            ->orderBy('starts_at')->get(['day', 'subject_id', 'entry_type', 'starts_at', 'ends_at']);
    }

    public function availableSlots(object $reset, array $snapshot, Collection $original): Collection
    {
        if (Schedule::forAcademicYear($reset->academic_year)
            ->whereIn('school_class_id', $snapshot['class_scope']['class_ids'])->exists()) {
            return collect();
        }

        return $this->slots($original, $snapshot['draft_subjects'] ?? [], $snapshot['draft_teachers'] ?? []);
    }

    public function minutesBySubject(Collection $lessons): Collection
    {
        return $lessons->filter(fn ($lesson) => $lesson->subject_id && ! $lesson->isRelaxation())
            ->groupBy('subject_id')->map(fn ($entries) => $entries->sum(
                fn (Schedule $lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at)
            ));
    }

    public function slots(Collection $lessons, array $choices, array $teachers = []): Collection
    {
        $slots = collect();
        foreach ($lessons as $lesson) {
            $end = TeacherManagementService::minute($lesson->ends_at);
            for ($start = TeacherManagementService::minute($lesson->starts_at); $start < $end; $start += 60) {
                $key = $lesson->day.'-'.$start;
                $stop = min($start + 60, $end);
                $slots->put($key, [
                    'key' => $key, 'day' => $lesson->day, 'minutes' => $stop - $start,
                    'from' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60),
                    'to' => sprintf('%02d:%02d', intdiv($stop, 60), $stop % 60),
                    'subject_id' => $choices[$key] ?? null,
                    'teacher_id' => isset($choices[$key]) ? ($teachers[$key] ?? null) : null,
                ]);
            }
        }

        return $slots;
    }

    public function plannedMinutes(Collection $slots): Collection
    {
        return $slots->whereNotNull('subject_id')->groupBy('subject_id')->map->sum('minutes');
    }

    public function teacherNames(Collection $slots): Collection
    {
        return User::whereKey($slots->pluck('teacher_id')->filter()->unique()->all())->pluck('name', 'id');
    }
}
