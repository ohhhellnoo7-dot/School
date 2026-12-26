<?php

namespace App\Services;

use App\Models\{Classroom, ClassroomBooking, EveningStudyPeriod, Schedule, SchoolClass, Subject, User};
use App\Support\TeacherSessionPrograms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClassScheduleTemplateCopy
{
    public function __construct(private TeacherManagementService $rules) {}

    /** Copy one class's lesson pattern to other classes in the same program and session. */
    public function copy(string $year, string $week, int $sourceId, array $targetIds, ?int $periodId): int
    {
        return $this->rules->locked(function () use ($year, $week, $sourceId, $targetIds, $periodId) {
            return DB::transaction(function () use ($year, $week, $sourceId, $targetIds, $periodId) {
                $source = SchoolClass::with('classGroup')->findOrFail($sourceId)->timetableOwner();
                $targets = SchoolClass::with(['classGroup', 'subjects'])->whereKey($targetIds)->get();
                $ids = collect($targetIds)->map(fn ($id) => (int) $id)->unique()->values();

                if ($source->program === 'Khmer' || ! $source->program || $source->classGroup?->status === 'inactive'
                    || $this->hasReset($source->id) || $this->hasBatchReset()) {
                    $this->fail('This class cannot be used as a schedule template.');
                }
                if ($ids->isEmpty() || $targets->count() !== $ids->count()) {
                    $this->fail('Choose at least one available class.');
                }
                if ($source->session === 'Evening') {
                    $period = EveningStudyPeriod::where('program', $source->program)->find($periodId);
                    if (! $period) $this->fail('Choose one evening session before copying the schedule.');
                } else {
                    if ($periodId !== null) $this->fail('The selected session does not match this class.');
                    $period = null;
                }

                $days = $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
                $sourceLessons = $this->sessionLessons($source, $year, $days, $period)
                    ->with('subject')->orderBy('day')->orderBy('starts_at')->orderBy('id')->get();
                if ($sourceLessons->isEmpty() || $sourceLessons->contains(fn (Schedule $lesson) => $lesson->subject_id && ! $lesson->subject)) {
                    $this->fail('The source class has no lessons to copy in this session.');
                }

                $ownerIds = [];
                foreach ($targets as $target) {
                    $owner = $target->timetableOwner();
                    if ($owner->id === $source->id || isset($ownerIds[$owner->id])
                        || $owner->program !== $source->program || $owner->session !== $source->session
                        || $owner->classGroup?->status === 'inactive'
                        || ($owner->classGroup?->class_days && $owner->classGroup->class_days !== $week)
                        || ! in_array($owner->timetableGrade(), range(1, 12), true)
                        || $this->hasReset($owner->id)) {
                        $this->fail('Every target must be an active Grade 1–12 class in the same program and session.');
                    }
                    $ownerIds[$owner->id] = $owner;
                }

                foreach ($ownerIds as $target) {
                    $this->copyToClass($sourceLessons, $target, $year, $week, $days, $period);
                }

                return count($ownerIds);
            });
        });
    }

    private function copyToClass($sourceLessons, SchoolClass $target, string $year, string $week, array $days, ?EveningStudyPeriod $period): void
    {
        $oldLessons = $this->sessionLessons($target, $year, $days, $period)->with('subject')->get();
        $outsideLessons = $target->session === 'Evening' && $period
            ? Schedule::forAcademicYear($year)->where('school_class_id', $target->id)->whereIn('day', $days)
                ->where(fn ($query) => $query->where('ends_at', '<=', $period->starts_at)->orWhere('starts_at', '>=', $period->ends_at))
                ->whereNotNull('subject_id')->with('subject')->get()
            : collect();
        $oldIds = $oldLessons->modelKeys();

        $subjects = $target->subjects->keyBy(fn (Subject $subject) => $this->subjectKey($subject->name));
        $sourceSubjects = $sourceLessons->filter(fn (Schedule $lesson) => $lesson->subject)
            ->map(fn (Schedule $lesson) => $lesson->subject)->unique('id');
        $targetSubjects = collect();
        foreach ($sourceSubjects as $sourceSubject) {
            $key = $this->subjectKey($sourceSubject->name);
            $subject = $subjects->get($key);
            if (! $subject) {
                $subject = Subject::create([
                    'school_class_id' => $target->id,
                    'name' => $sourceSubject->name,
                    'code' => 'SCH-'.Str::uuid(),
                    'teacher_id' => null,
                ]);
                $subjects->put($key, $subject);
            }
            $targetSubjects->put($key, $subject);
        }

        $minutesByName = $sourceLessons->filter(fn (Schedule $lesson) => $lesson->subject)
            ->groupBy(fn (Schedule $lesson) => $this->subjectKey($lesson->subject->name))
            ->map(fn ($lessons) => $lessons->sum(fn (Schedule $lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at)));
        $outsideByName = $outsideLessons->filter(fn (Schedule $lesson) => $lesson->subject)
            ->groupBy(fn (Schedule $lesson) => $this->subjectKey($lesson->subject->name))
            ->map(fn ($lessons) => $lessons->sum(fn (Schedule $lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at)));

        // Match the visible schedule and its weekly-hour totals as one operation.
        foreach ($subjects as $key => $subject) {
            $scheduleTargets = $subject->schedule_targets ?? [];
            $scheduleTargets[$year][$week] = (int) $minutesByName->get($key, 0) + (int) $outsideByName->get($key, 0);
            $subject->schedule_targets = $scheduleTargets;
            $subject->save();
        }

        if ($oldIds) {
            Schedule::whereKey($oldIds)->update(['cancelled_at' => now()]);
        }

        $oldBySlot = $oldLessons->keyBy(fn (Schedule $lesson) => $this->slotKey($lesson));
        foreach ($sourceLessons as $sourceLesson) {
            $subject = $sourceLesson->subject
                ? $targetSubjects->get($this->subjectKey($sourceLesson->subject->name))
                : null;
            $oldAtSlot = $oldBySlot->get($this->slotKey($sourceLesson));
            $sameSubjectLessons = $subject ? $oldLessons->where('subject_id', $subject->id) : collect();
            $booking = $this->bookingFor($target, $sourceLesson);
            $roomId = $booking?->classroom_id
                ?? $oldAtSlot?->classroom_id
                ?? $sameSubjectLessons->first(fn (Schedule $lesson) => $lesson->classroom_id)?->classroom_id
                ?? $oldLessons->first(fn (Schedule $lesson) => $lesson->classroom_id)?->classroom_id;
            if (! $roomId && $target->room) {
                $roomId = Classroom::where('room_number', $target->room)->where('status', 'active')->value('id');
            }
            if (! $roomId) {
                $this->fail($target->label.' needs a physical classroom before its schedule can be copied.');
            }

            $teacherId = $subject?->teacher_id
                ?? $sameSubjectLessons->first(fn (Schedule $lesson) => $lesson->teacher_id)?->teacher_id;
            if (! $teacherId && $subject && $oldAtSlot?->subject_id === $subject->id) {
                $teacherId = $oldAtSlot->teacher_id;
            }
            $attributes = [
                'academic_year' => $year,
                'school_class_id' => $target->id,
                'subject_id' => $subject?->id,
                'teacher_id' => $teacherId,
                'classroom_id' => $roomId,
                'room' => Classroom::findOrFail($roomId)->room_number,
                'entry_type' => $sourceLesson->entry_type ?: ($subject ? Schedule::TYPE_ACADEMIC : Schedule::TYPE_RELAXATION),
                'day' => $sourceLesson->day,
                'starts_at' => $sourceLesson->starts_at,
                'ends_at' => $sourceLesson->ends_at,
                'title_en' => $sourceLesson->title_en,
                'title_km' => $sourceLesson->title_km,
            ];
            $lesson = new Schedule($attributes);
            if ($teacherId) {
                $teacher = User::findOrFail($teacherId);
                $lesson->teacher_attendance_starts_on = app(TeacherSessionPrograms::class)->attendanceStartForLesson($teacher, $lesson);
            }
            app(LessonManagementService::class)->validate($lesson, teacherRules: $teacherId !== null);
            $lesson->saveQuietly();
        }
    }

    private function sessionLessons(SchoolClass $class, string $year, array $days, ?EveningStudyPeriod $period)
    {
        return Schedule::forAcademicYear($year)->where('school_class_id', $class->id)->whereIn('day', $days)
            ->where(fn ($query) => $query->whereNotNull('subject_id')->orWhere('entry_type', Schedule::TYPE_RELAXATION))
            ->when($period, fn ($query) => $query->where('starts_at', '>=', $period->starts_at)->where('ends_at', '<=', $period->ends_at));
    }

    private function bookingFor(SchoolClass $class, Schedule $lesson): ?ClassroomBooking
    {
        if (! $class->class_group_id) return null;

        return ClassroomBooking::where('class_group_id', $class->class_group_id)
            ->whereHas('classSession', fn ($query) => $query->where('session', $class->session))
            ->where('day_of_week', $lesson->day)
            ->where('starts_at', '<=', $lesson->starts_at)->where('ends_at', '>=', $lesson->ends_at)
            ->first();
    }

    private function slotKey(Schedule $lesson): string
    {
        return implode('|', [$lesson->day, substr($lesson->starts_at, 0, 5), substr($lesson->ends_at, 0, 5)]);
    }

    private function subjectKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    private function hasReset(int $ownerId): bool
    {
        return DB::table('timetable_class_resets')->where('timetable_owner_id', $ownerId)->exists();
    }

    private function hasBatchReset(): bool
    {
        return DB::table('timetable_reset_settings')->where('id', 1)->whereNotNull('batch')->exists();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['schedule_copy' => __($message)]);
    }
}
