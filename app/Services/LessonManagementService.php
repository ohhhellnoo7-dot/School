<?php

namespace App\Services;

use App\Models\{Classroom, ClassroomBooking, ClassSession, Schedule, SchoolClass, Subject, User};
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Collection;

class LessonManagementService
{
    public function __construct(private TeacherManagementService $rules) {}

    public function version(Schedule $lesson): string
    {
        return hash('sha256', json_encode($lesson->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function assignmentVersion(Collection $lessons): string
    {
        return hash('sha256', $lessons->sortBy('id')->map(fn (Schedule $lesson) => $this->version($lesson))->implode(''));
    }

    private function subjectLessons(Subject $subject, string $year, string $days): Collection
    {
        return Schedule::forAcademicYear($year)
            ->whereIn('day', $days === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS)
            ->where('subject_id', $subject->id)->where('entry_type', Schedule::TYPE_ACADEMIC)->get();
    }

    public function replacementCandidates(Subject $subject, string $year, string $days): array
    {
        $lessons = $this->subjectLessons($subject, $year, $days);
        $version = $this->assignmentVersion($lessons);
        $teachers = User::where('role', 'teacher')->where('status', 'active')
            ->where(fn ($query) => $query->whereIn('id', DB::table('teacher_qualifications')
                ->where('subject_name', $subject->name)->select('teacher_id'))->orWhereNotNull('secondary_teacher_qualifications'))
            ->orderBy('name')->get()->filter(fn (User $teacher) => $this->rules->qualifications($teacher)->contains($subject->name));

        $candidates = $teachers->map(function (User $teacher) use ($subject, $year, $days, $lessons, $version) {
            $status = 'Matches';
            if ($lessons->isNotEmpty() && $lessons->every(fn ($lesson) => $lesson->teacher_id === $teacher->id)) {
                $status = 'Current teacher';
            } else {
                // Run the same checks against the entire proposed assignment, then discard the changes.
                DB::beginTransaction();
                try {
                    $this->replaceSubjectTeacher($subject, $year, $teacher->id, $version, $days);
                } catch (ValidationException $exception) {
                    $status = $exception->validator->errors()->first();
                } finally {
                    DB::rollBack();
                }
            }
            return ['id' => $teacher->id, 'name' => $teacher->name, 'matches' => $status === 'Matches', 'status' => $status];
        });

        return ['version' => $version, 'candidates' => $candidates];
    }

    public function replaceSubjectTeacher(Subject $subject, string $year, int $teacherId, string $version, string $days = 'weekday'): int
    {
        return $this->rules->locked(function () use ($subject, $year, $teacherId, $version, $days) {
            $lessons = $this->subjectLessons($subject, $year, $days);

            if ($lessons->isEmpty() || !hash_equals($this->assignmentVersion($lessons), $version)) {
                $this->rules->fail('The subject schedule changed. Reload before replacing its teacher.');
            }
            if ($lessons->contains(fn (Schedule $lesson) => !$lesson->academic_year || !$lesson->classroom_id)) {
                $this->rules->fail('Every lesson needs an academic year and physical classroom before replacing the teacher.');
            }

            $changed = $lessons->filter(fn (Schedule $lesson) => (int) $lesson->teacher_id !== $teacherId);
            Schedule::whereKey($changed->modelKeys())->update([
                'teacher_id' => $teacherId, 'teacher_attendance_starts_on' => today()->toDateString(),
            ]);
            foreach ($lessons as $lesson) {
                $lesson->teacher_id = $teacherId;
                $this->validate($lesson);
            }

            $teacher = User::findOrFail($teacherId);
            foreach ($changed as $lesson) $this->startAttendanceForAssignment($lesson, $teacher);
            if ($changed->isNotEmpty() && $this->rules->breaks($teacher)->isEmpty() && $this->rules->eligibleForBreaks($teacher)) {
                $this->rules->saveBreaks($teacher, $this->rules->proposeBreaks($teacher));
            }

            return $changed->count();
        });
    }

    public function save(array $data, ?Schedule $lesson = null, bool $strict = true): Schedule
    {
        return $this->rules->locked(function () use ($data, $lesson) {
            $lesson = $lesson ? $lesson->fresh() : new Schedule;
            if (! $lesson) $this->rules->fail('The lesson is no longer active.');
            if (isset($data['version']) && ! hash_equals($this->version($lesson), $data['version'])) $this->rules->fail('The lesson changed. Reload before editing.');
            $row = $this->validated($data);
            $subject = Subject::findOrFail($row['subject_id']);
            if ($subject->school_class_id !== $row['school_class_id']) $this->rules->fail('The subject must belong to this student cohort.');
            $lesson->fill($row + ['entry_type' => 'academic']);
            if ($lesson->isDirty('teacher_id')) {
                $lesson->teacher_attendance_starts_on = app(\App\Support\TeacherSessionPrograms::class)
                    ->attendanceStartForLesson(User::findOrFail($lesson->teacher_id), $lesson);
            }
            $this->validate($lesson);
            $lesson->saveQuietly();
            $teacher = User::findOrFail($lesson->teacher_id);
            if ($this->rules->breaks($teacher)->isEmpty() && $this->rules->eligibleForBreaks($teacher)) $this->rules->saveBreaks($teacher, $this->rules->proposeBreaks($teacher));
            return $lesson->refresh();
        });
    }

    public function startAttendanceForAssignment(Schedule $lesson, User $teacher): void
    {
        Schedule::whereKey($lesson->id)->update(['teacher_attendance_starts_on' =>
            app(\App\Support\TeacherSessionPrograms::class)->attendanceStartForLesson($teacher, $lesson)]);
    }

    private function validated(array $data): array
    {
        if (empty($data['classroom_id'])) $this->rules->fail('Select a physical classroom ID. A room label is insufficient.');
        $row = Validator::make($data, [
            'school_class_id' => 'required|integer|exists:school_classes,id', 'subject_id' => 'required|integer|exists:subjects,id',
            'teacher_id' => 'required|integer|exists:users,id', 'classroom_id' => 'required|integer|exists:classrooms,id',
            'day' => 'required|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday', 'starts_at' => 'required|date_format:H:i', 'ends_at' => 'required|date_format:H:i',
            'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
            'room_change_reason' => 'nullable|string|max:500',
        ])->validate();
        $class = SchoolClass::findOrFail($row['school_class_id']);
        if ($class->shared_timetable_class_id) {
            $subject = Subject::findOrFail($row['subject_id']);
            if ($subject->school_class_id !== $class->id) $this->rules->fail('The subject must belong to the selected student cohort.');
            $owner = $class->timetableOwner();
            $row['school_class_id'] = $owner->id;
            $row['subject_id'] = $owner->subjects()->where('name', $subject->name)->firstOrFail()->id;
        }
        if ((isset($data['program']) && $data['program'] !== $class->program) || (isset($data['session']) && $data['session'] !== $class->session)) $this->rules->fail('Program and session must match the selected cohort.');
        $row['room'] = Classroom::findOrFail($row['classroom_id'])->room_number;
        return $row;
    }

    public function validate(Schedule $lesson, bool $teacherRules = true): void
    {
        $class = SchoolClass::findOrFail($lesson->school_class_id);
        $weekend = in_array($lesson->day, ['Saturday', 'Sunday'], true);
        if ($class->program === 'Khmer' && $weekend) $this->rules->fail('Khmer classes run Monday to Friday only.');
        if ($class->classGroup?->class_days && $class->classGroup->class_days !== ($weekend ? 'weekend' : 'weekday')) {
            $this->rules->fail('Choose a day that matches the student class schedule.');
        }
        if ($class->shared_timetable_class_id) $this->rules->fail('Save lessons on the shared timetable owner.');
        $room = Classroom::findOrFail($lesson->classroom_id);
        $minutes = $this->rules::duration($lesson->starts_at, $lesson->ends_at);
        if (! $lesson->isRelaxation() && $lesson->subject_id && $class->program === 'Khmer' && $minutes !== \App\Support\KhmerLessonDuration::minutes(Subject::findOrFail($lesson->subject_id))) $this->rules->fail('This Khmer subject requires a '.(\App\Support\KhmerLessonDuration::minutes(Subject::findOrFail($lesson->subject_id)) / 60).'-hour consecutive lesson block.');
        if (! in_array($lesson->day, $this->rules::ALL_DAYS, true) || ! in_array($minutes, $lesson->isRelaxation() ? [60] : [60, 120], true)) $this->rules->fail('Choose a valid weekday and a one-hour or two-hour lesson.');
        [$start, $end] = $class->sessionHours();
        $studyPeriod = $class->session === 'Evening' ? \App\Models\EveningStudyPeriod::where('program', $class->program)->where('starts_at', '<=', $lesson->starts_at)->where('ends_at', '>=', $lesson->ends_at)->first() : null;
        if ($studyPeriod) [$start, $end] = [$studyPeriod->starts_at, $studyPeriod->ends_at];
        if (! $weekend && ($this->rules::minute($lesson->starts_at) < $this->rules::minute($start) || $this->rules::minute($lesson->ends_at) > $this->rules::minute($end) || ($this->rules::minute($lesson->starts_at) - $this->rules::minute($start)) % 60 !== 0)) $this->rules->fail('Lesson is outside its configured program/session hours.');
        if (! ClassSession::where('class_group_id', $class->class_group_id)->where('session', $class->session)->exists()) $this->rules->fail('Confirm the class session first.');
        if (! $weekend && ! $studyPeriod && ! ClassSession::where('class_group_id', $class->class_group_id)->where('session', $class->session)->where('starts_at', '<=', $lesson->starts_at)->where('ends_at', '>=', $lesson->ends_at)->exists()) $this->rules->fail('Confirm the class session first.');
        $cohortIds = SchoolClass::whereKey($class->id)->orWhere('shared_timetable_class_id', $class->id)->pluck('id');
        $studentCount = \App\Models\Student::enrolledIn($cohortIds)->where('status', 'active')->count();
        if ($room->status !== 'active' || $room->capacity < $studentCount) $this->rules->fail('The physical classroom is inactive or too small.');
        $bookings = ClassroomBooking::with('classSession')->where('day_of_week', $lesson->day)->where('starts_at', '<', $lesson->ends_at)->where('ends_at', '>', $lesson->starts_at)->get();
        if ($bookings->contains(fn ($b) => $b->classroom_id === $room->id && ($b->class_group_id !== $class->class_group_id || $b->classSession?->session !== $class->session))) $this->rules->fail('The physical classroom is reserved for another cohort.');
        $assigned = $bookings->filter(fn ($b) => $b->class_group_id === $class->class_group_id && $b->classSession?->session === $class->session);
        if ($assigned->isNotEmpty() && ! $assigned->contains('classroom_id', $room->id) && ! $lesson->getAttribute('room_change_reason')) $this->rules->fail('Room differs from the cohort reservation. Record an explicit room change reason.');
        $busy = Schedule::where('day', $lesson->day)->where('starts_at', '<', $lesson->ends_at)->where('ends_at', '>', $lesson->starts_at)->when($lesson->academic_year,fn ($q)=>$q->where(fn ($year)=>$year->where('academic_year',$lesson->academic_year)->orWhereNull('academic_year')))->when($lesson->id, fn ($q) => $q->where('id', '!=', $lesson->id))->get();
        if ($busy->contains(fn ($s) => $s->school_class_id === $class->id || $s->classroom_id === $room->id || ($lesson->teacher_id && $s->teacher_id === $lesson->teacher_id))) $this->rules->fail('This lesson overlaps a teacher, student cohort or physical classroom commitment.');
        if ($lesson->isRelaxation()) return;
        $subject = Subject::findOrFail($lesson->subject_id);
        if ($subject->school_class_id !== $class->id) $this->rules->fail('Subject does not belong to this cohort.');
        $days = $weekend ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
        $subjectLimit = $subject->required_weekly_minutes;
        // English weekday curriculum setup uses zero for subjects outside that rotation.
        if ($weekend && $class->program === 'English' && $subjectLimit === 0) {
            $subjectLimit = null;
        }
        if ($subjectLimit !== null) {
            $usedMinutes = Schedule::where('school_class_id', $class->id)->where('subject_id', $subject->id)
                ->whereIn('day', $days)
                ->when($lesson->id, fn ($query) => $query->where('id', '!=', $lesson->id))
                ->where(fn ($query) => $query->where('academic_year', $lesson->academic_year)->orWhereNull('academic_year'))
                ->get()->sum(fn ($entry) => $this->rules::duration($entry->starts_at, $entry->ends_at));
            if ($usedMinutes + $minutes > $subjectLimit) {
                $schedule = $weekend ? 'weekend' : 'weekday';
                $this->rules->fail($subject->name.' has a '.$schedule.' limit of '.($subjectLimit / 60).' hours per week. Only '.(max(0, $subjectLimit - $usedMinutes) / 60).' hours remain.');
            }
        }
        $this->validateTeacherAssignment($lesson, $class, $subject, $teacherRules);
    }

    public function checkUnassignedTeacher(Schedule $lesson, User $teacher, string $year, array $replacing = []): void
    {
        $candidate = clone $lesson;
        $candidate->academic_year = $year;
        $candidate->teacher_id = $teacher->id;
        $overlapping = fn ($query) => $query->where('starts_at', '<', $lesson->ends_at)
            ->where('ends_at', '>', $lesson->starts_at);
        if ($overlapping(Schedule::forAcademicYear($year)->where('teacher_id', $teacher->id)
            ->where('day', $lesson->day)->whereKeyNot($lesson->id))->exists()
            || $overlapping(ClassroomBooking::where('teacher_id', $teacher->id)
                ->where('day_of_week', $lesson->day))->exists()) {
            $this->rules->fail('Teacher is busy during this lesson.');
        }
        $this->validateTeacherAssignment($candidate, $lesson->schoolClass, $lesson->subject, teacher: $teacher, replacing: $replacing);
    }

    public function classTeacherSessions(SchoolClass $owner, string $year): Collection
    {
        $ids = [$owner->id];
        if ($owner->class_group_id && in_array($owner->session, ['Morning', 'Afternoon'], true)) {
            $ids = SchoolClass::where('class_group_id', $owner->class_group_id)->where('program', $owner->program)
                ->whereIn('session', ['Morning', 'Afternoon'])->whereNull('shared_timetable_class_id')->pluck('id');
        }
        return Schedule::forAcademicYear($year)->whereIn('school_class_id', $ids)
            ->where('entry_type', Schedule::TYPE_ACADEMIC)->whereNotNull('teacher_id')->whereHas('subject')
            ->with(['subject', 'schoolClass'])->get()
            ->filter(fn ($slot) => $slot->schoolClass && $slot->subject->school_class_id === $slot->school_class_id)
            ->groupBy(['teacher_id', 'subject.name', 'subject_id'])
            ->map(fn ($subjects) => $subjects->map(fn ($groups) => $groups->map(fn ($slots) => [
                'session' => $slots->first()->schoolClass->session,
                'version' => $this->assignmentVersion($slots),
            ])));
    }

    public function stopClassSessions(Subject $subject, string $year, int $teacher, array $versions): void
    {
        $this->rules->locked(function () use ($subject, $year, $teacher, $versions) {
            $groups = $this->classTeacherSessions($subject->schoolClass, $year)->get($teacher)?->get($subject->name);
            if (!$groups?->has($subject->id) || !$groups->has(array_keys($versions))) {
                $this->rules->fail('These teaching sessions changed. Reopen the class schedule.');
            }
            foreach ($versions as $id => $version) {
                $this->changeClassTeacher(Subject::findOrFail($id), $year, $teacher, null, $version);
            }
        });
    }

    public function changeClassTeacher(Subject $subject, string $year, ?int $current, ?User $replacement, string $version): void
    {
        $this->rules->locked(function () use ($subject, $year, $current, $replacement, $version) {
            $subject->refresh();
            $slots = Schedule::forAcademicYear($year)->where('school_class_id', $subject->school_class_id)
                ->where('entry_type', Schedule::TYPE_ACADEMIC)->where('subject_id', $subject->id)
                ->where('teacher_id', $current)->lockForUpdate()->get();
            if ($slots->isEmpty() || $replacement?->id === $current || !hash_equals($this->assignmentVersion($slots), $version)) {
                $this->rules->fail('The assignment changed. Refresh the subject teachers and try again.');
            }
            $previous = $slots->pluck('teacher_attendance_starts_on', 'id')->all();
            $this->setClassTeacher($slots, $year, $replacement ? User::findOrFail($replacement->id) : null);
            // Subject::save propagates to every year. Only sync the default when it is unambiguous.
            $sync = $subject->teacher_id === $current && !$subject->schedules()->whereNotIn('id', $slots->modelKeys())->exists();
            if ($sync) Subject::whereKey($subject->id)->update(['teacher_id' => $replacement?->id]);
            DB::table('schedule_follow_changes')->insert([
                'school_class_id' => $subject->school_class_id, 'academic_year' => $year,
                'snapshot' => json_encode([
                    'changed_at' => now()->timestamp, 'class_assignment' => $previous,
                    'teacher' => $current, 'sync_default' => $sync,
                    'version' => $this->assignmentVersion(Schedule::whereKey($slots->modelKeys())->get()),
                ], JSON_THROW_ON_ERROR),
            ]);
        });
    }

    public function undoClassTeacher(int $classId, string $year, array $snapshot): void
    {
        $previous = $snapshot['class_assignment'];
        $slots = Schedule::forAcademicYear($year)->where('school_class_id', $classId)
            ->whereKey(array_keys($previous))->lockForUpdate()->get();
        $subject = $slots->first()?->subject;
        if (!$subject || !hash_equals($snapshot['version'], $this->assignmentVersion($slots))
            || ($snapshot['sync_default'] && $subject->teacher_id !== $slots->first()->teacher_id)) {
            $this->rules->fail('The class assignment has changed. Refresh the timetable.');
        }
        $this->setClassTeacher($slots, $year, $snapshot['teacher'] ? User::findOrFail($snapshot['teacher']) : null);
        foreach ($previous as $id => $date) {
            Schedule::whereKey($id)->update(['teacher_attendance_starts_on' => $date]);
        }
        if ($snapshot['sync_default']) Subject::whereKey($subject->id)->update(['teacher_id' => $snapshot['teacher']]);
    }

    private function setClassTeacher(Collection $slots, string $year, ?User $teacher): void
    {
        Schedule::whereKey($slots->modelKeys())->update(['teacher_id' => $teacher?->id, 'teacher_attendance_starts_on' => null]);
        if (!$teacher) return;
        foreach ($slots as $slot) {
            $slot->teacher_id = $teacher->id;
            $this->checkUnassignedTeacher($slot, $teacher, $year);
            $this->startAttendanceForAssignment($slot, $teacher);
        }
        if ($this->rules->breaks($teacher)->isEmpty() && $this->rules->eligibleForBreaks($teacher)) {
            $this->rules->saveBreaks($teacher, $this->rules->proposeBreaks($teacher));
        }
    }

    public function assignUnassignedTeacher(int $lessonId, User $teacher, string $year, string $version): void
    {
        $this->rules->locked(function () use ($lessonId, $teacher, $year, $version) {
            $lesson = Schedule::forAcademicYear($year)->lockForUpdate()->findOrFail($lessonId);
            if ($lesson->teacher_id || $lesson->isRelaxation() || ! $lesson->subject || ! $lesson->schoolClass
                || ! hash_equals($this->version($lesson), $version)) {
                $this->rules->fail('The lesson changed. Reopen it before assigning a teacher.');
            }
            $teacher = $teacher->fresh();
            $this->checkUnassignedTeacher($lesson, $teacher, $year);
            $previousAttendance = $lesson->getRawOriginal('teacher_attendance_starts_on');
            $lesson->teacher_id = $teacher->id;
            $lesson->saveQuietly();
            $this->startAttendanceForAssignment($lesson, $teacher);
            DB::table('schedule_follow_changes')->insert([
                'school_class_id' => $lesson->school_class_id,
                'academic_year' => $year,
                'snapshot' => json_encode([
                    'changed_at' => now()->timestamp,
                    'assignment' => $lesson->id,
                    'version' => $this->version($lesson->refresh()),
                    'previous_attendance' => $previousAttendance,
                ], JSON_THROW_ON_ERROR),
            ]);
            if ($this->rules->breaks($teacher)->isEmpty() && $this->rules->eligibleForBreaks($teacher)) {
                $this->rules->saveBreaks($teacher, $this->rules->proposeBreaks($teacher));
            }
        });
    }

    private function validateTeacherAssignment(Schedule $lesson, SchoolClass $class, Subject $subject, bool $teacherRules = true, ?User $teacher = null, array $replacing = []): void
    {
        $weekend = in_array($lesson->day, TeacherManagementService::WEEKEND_DAYS, true);
        $days = $weekend ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
        $studyPeriod = $class->session === 'Evening' ? \App\Models\EveningStudyPeriod::where('program', $class->program)->where('starts_at', '<=', $lesson->starts_at)->where('ends_at', '>=', $lesson->ends_at)->first() : null;
        $otherTeachers = Schedule::where('school_class_id', $class->id)
            ->whereNotIn('id', $replacing)
            ->whereIn('day', $days)
            ->whereHas('subject', fn ($query) => $query->where('name', $subject->name))
            ->whereNotNull('teacher_id')->where('teacher_id', '!=', $lesson->teacher_id)
            ->when($lesson->id, fn ($query) => $query->where('id', '!=', $lesson->id))
            ->when($lesson->academic_year, fn ($query) => $query->where(fn ($year) => $year
                ->where('academic_year', $lesson->academic_year)->orWhereNull('academic_year')));
        if ($class->program === 'Japan' && $studyPeriod) $otherTeachers->where('starts_at', '<', $studyPeriod->ends_at)->where('ends_at', '>', $studyPeriod->starts_at);
        if ($lesson->teacher_id && $otherTeachers->exists()) {
            $schedule = $weekend ? 'weekend' : 'weekday';
            $this->rules->fail('Each subject must have one teacher per '.$schedule.' timetable. Use the same teacher for all '.$schedule.' '.$subject->name.' lessons in this class, academic year, and study time, or reassign those lessons together.');
        }
        if (! $teacherRules) return;
        $teacher ??= User::findOrFail($lesson->teacher_id);
        if ($teacher->program !== $class->program
            && ! app(\App\Support\TeacherSessionPrograms::class)->covers($teacher, $class, $lesson->starts_at, $lesson->ends_at)) {
            $this->rules->fail('Choose a teacher assigned to this program and session.');
        }
        if ($teacher->role !== 'teacher' || $teacher->status !== 'active' || ! $this->rules->qualifications($teacher)->contains($subject->name)) $this->rules->fail('Select an active qualified teacher.');
        $this->rules->validateEnglishSession($teacher, $lesson, $class);
        if (! $this->rules->onDuty($teacher, $lesson->day, $lesson->starts_at, $lesson->ends_at)
            && ! $this->rules->canWorkAssignedSession($teacher, $class, $lesson->day, $lesson->starts_at, $lesson->ends_at)
            && ! $this->rules->canAddWeekendWork($teacher, $class, $lesson->day, $lesson->starts_at, $lesson->ends_at)) $this->rules->fail('Teacher is unavailable during this lesson.');
        if ($this->rules->breaks($teacher)->contains(fn ($b) => $b->weekday === $lesson->day && $this->rules::overlaps($lesson->starts_at, $lesson->ends_at, $b->start_time, $b->end_time))) $this->rules->fail('Teacher has a designated free period.');
        $others = Schedule::with('subject')->where('teacher_id', $teacher->id)->when($lesson->academic_year,fn ($q)=>$q->where(fn ($year)=>$year->where('academic_year',$lesson->academic_year)->orWhereNull('academic_year')))->when($lesson->id, fn ($q) => $q->where('id', '!=', $lesson->id))->get();
        if ($this->rules->exceedsSubjectLimit($teacher, $subject, $others)) $this->rules->fail('Khmer teacher exceeds the two-subject limit.');
    }

    public function saveRelaxation(array $data): Schedule
    {
        return $this->rules->locked(function () use ($data) {
            $row = Validator::make($data, ['school_class_id' => 'required|integer|exists:school_classes,id', 'classroom_id' => 'required|integer|exists:classrooms,id', 'day' => 'required|in:Monday,Tuesday,Wednesday,Thursday,Friday,Saturday,Sunday', 'starts_at' => 'required|date_format:H:i', 'ends_at' => 'required|date_format:H:i', 'academic_year'=>['nullable','regex:/^\d{4}-\d{4}$/']])->validate();
            $lesson = new Schedule($row + ['room' => Classroom::findOrFail($row['classroom_id'])->room_number, 'entry_type' => 'relaxation']);
            $this->validate($lesson);
            $lesson->saveQuietly();
            return $lesson;
        });
    }

    public function cancel(Schedule $lesson, ?string $version = null): void
    {
        $this->rules->locked(function () use ($lesson, $version) {
            $fresh = $lesson->fresh();
            if (! $fresh || ($version && ! hash_equals($this->version($fresh), $version))) $this->rules->fail('Lesson changed. Reload before cancelling.');
            Schedule::whereKey($fresh->id)->update(['cancelled_at' => now()]);
        });
    }
}
