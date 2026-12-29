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

    public function swapSubjects(array $data): void
    {
        $this->rules->locked(function () use ($data) {
            $class = SchoolClass::findOrFail($data['class'])->timetableOwner();
            $year = $data['academic_year'];
            $days = $data['class_days'] === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
            if (!$class->program || $class->program === 'Khmer' || $class->classGroup?->status === 'inactive'
                || DB::table('timetable_class_resets')->where('academic_year', $year)->where('timetable_owner_id', $class->id)->exists()) {
                throw ValidationException::withMessages(['lessons' => __('This class cannot swap subjects.')]);
            }
            $expected = collect($data['lessons'])->keyBy('id');
            $slots = Schedule::withoutGlobalScope('active')->forAcademicYear($year)->where('school_class_id', $class->id)
                ->whereIn('day', $days)->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->where(fn ($query) => $query->whereNull('cancelled_at')->orWhere(fn ($vacancy) => $vacancy
                    ->whereNotNull('cancelled_at')->where(fn ($reason) => $reason
                        ->where('vacated_by_subject_stop', true)->orWhereNotNull('binned_at'))))
                ->whereKey($expected->keys()->all())->with('subject')->lockForUpdate()->get();
            $isVacancy = fn ($slot) => $slot->cancelled_at !== null && ($slot->vacated_by_subject_stop || $slot->binned_at !== null);
            if ($slots->count() !== 2 || $slots->contains(fn ($slot) =>
                (! $isVacancy($slot) && $slot->subject_id && $slot->subject?->school_class_id != $class->id)
                || ($isVacancy($slot) ? null : $slot->subject_id) != $expected[$slot->id]['subject']
                || $slot->day !== $expected[$slot->id]['day'])) {
                throw ValidationException::withMessages(['lessons' => __('The lessons changed. Refresh the schedule and try again.')]);
            }
            [$a, $b] = $slots->all();
            $aSubject = $isVacancy($a) ? null : $a->subject;
            $bSubject = $isVacancy($b) ? null : $b->subject;
            $aTeacher = $a->teacher_id;
            $bTeacher = $b->teacher_id;
            if (($a->academic_year && $b->academic_year && $a->academic_year !== $b->academic_year) ||
                TeacherManagementService::duration($a->starts_at, $a->ends_at) !== TeacherManagementService::duration($b->starts_at, $b->ends_at)) {
                throw ValidationException::withMessages(['lessons' => __('Choose lessons of equal length in the same academic year.')]);
            }
            if ($class->session === 'Evening') {
                $periods = \App\Models\EveningStudyPeriod::where('program', $class->program)->get();
                $period = fn ($slot) => $periods->first(fn ($row) => substr($row->starts_at, 0, 5) <= substr($slot->starts_at, 0, 5)
                    && substr($row->ends_at, 0, 5) >= substr($slot->ends_at, 0, 5))?->id;
                if ($period($a) !== $period($b)) {
                    throw ValidationException::withMessages(['lessons' => __('Choose lessons in the same evening session.')]);
                }
            }
            // Empty slots are valid destinations: moving a subject leaves its former slot empty.
            $movingIntoVacancy = $isVacancy($a) || $isVacancy($b);
            foreach ([[$a, $bSubject, $bTeacher], [$b, $aSubject, $aTeacher]] as [$slot, $subject, $teacherId]) {
                if ($subject) {
                    $slot->subject_id = $subject->id;
                    if ($movingIntoVacancy) $slot->teacher_id = $teacherId;
                    $this->validateTeacherAssignment($slot, $class, $subject, false, replacing: $slots->modelKeys());
                }
                $changes = [];
                if ($movingIntoVacancy) {
                    if ($subject) {
                        $changes += ['subject_id' => $subject->id, 'teacher_id' => $teacherId,
                            'cancelled_at' => null, 'binned_at' => null, 'vacated_by_subject_stop' => false];
                    } else {
                        // Keep the subject on cancelled rows; the database requires it for academic entries.
                        $changes += ['cancelled_at' => now(), 'binned_at' => null, 'vacated_by_subject_stop' => true];
                    }
                } else {
                    $changes['subject_id'] = $subject?->id;
                }
                Schedule::withoutGlobalScope('active')->whereKey($slot->id)->update($changes);
            }
        });
    }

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
        $programSubjects = [$subject->schoolClass->program => [$subject->name]];
        $teachers = User::where('role', 'teacher')->where('status', 'active')
            ->where(fn ($query) => $query->whereIn('id', DB::table('teacher_qualifications')
                ->where('subject_name', $subject->name)->select('teacher_id'))->orWhereNotNull('secondary_teacher_qualifications')
                ->orWhere('program', $subject->schoolClass->program)
                ->orWhereNotNull($days === 'weekend' ? 'weekend_teaching' : 'teacher_session_programs'))
            ->orderBy('name')->get()->filter(fn (User $teacher) => $this->rules->timetableSubjects($teacher, $days === 'weekend', $programSubjects)->contains($subject->name));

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
        $subjectLimit = $subject->scheduleTarget((string) $lesson->academic_year, $weekend ? 'weekend' : 'weekday') ?? $subjectLimit;
        if ($subjectLimit === 0 && $subject->schedule_targets) {
            $this->rules->fail('This subject is not active for the selected academic year and week.');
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

    public function checkUnassignedTeacher(Schedule $lesson, User $teacher, string $year, array $replacing = [], bool $wholeReplacement = false): void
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
        // A one-way replacement can span an unused evening period in the same program.
        // Validate it as assigned for this lesson only, leaving the staff profile unchanged.
        if ($wholeReplacement && $lesson->schoolClass->session === 'Evening'
            && in_array($lesson->day, TeacherManagementService::DAYS, true)) {
            $program = $lesson->schoolClass->program;
            $assigned = $teacher->teacher_session_programs ?? [];
            $evenings = collect($assigned)->filter(fn ($entry, $key) => str_starts_with($key, 'evening_'));
            if ($program !== 'Khmer' && $evenings->contains('program', $program)) {
                foreach (app(\App\Support\TeacherSessionPrograms::class)->slots() as $key => $choices) {
                    $period = $choices[$program]['period'] ?? null;
                    if (!$period || isset($assigned[$key])) continue;
                    if (TeacherManagementService::minute($choices[$program]['start']) <= TeacherManagementService::minute($lesson->starts_at)
                        && TeacherManagementService::minute($choices[$program]['end']) >= TeacherManagementService::minute($lesson->ends_at)) {
                        $teacher = clone $teacher;
                        $teacher->teacher_session_programs = $assigned + [$key => compact('program', 'period')];
                        break;
                    }
                }
            }
        }
        $this->validateTeacherAssignment($candidate, $lesson->schoolClass, $lesson->subject, teacher: $teacher, replacing: $replacing);
    }

    public function classTeacherSessions(SchoolClass $owner, string $year, string $days = 'weekday'): Collection
    {
        $ids = [$owner->id];
        if ($owner->class_group_id && in_array($owner->session, ['Morning', 'Afternoon'], true)) {
            $ids = SchoolClass::where('class_group_id', $owner->class_group_id)->where('program', $owner->program)
                ->whereIn('session', ['Morning', 'Afternoon'])->whereNull('shared_timetable_class_id')->pluck('id');
        }
        return Schedule::forAcademicYear($year)->whereIn('school_class_id', $ids)
            ->whereIn('day', $days === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS)
            ->where('entry_type', Schedule::TYPE_ACADEMIC)->whereNotNull('teacher_id')->whereHas('subject')
            ->with(['subject', 'schoolClass'])->get()
            ->filter(fn ($slot) => $slot->schoolClass && $slot->subject->school_class_id === $slot->school_class_id)
            ->groupBy(['teacher_id', 'subject.name', 'subject_id'])
            ->map(fn ($subjects) => $subjects->map(fn ($groups) => $groups->map(fn ($slots) => [
                'session' => $slots->first()->schoolClass->session,
                'version' => $this->assignmentVersion($slots),
            ])));
    }

    public function stopClassSessions(Subject $subject, string $year, int $teacher, array $versions, string $days = 'weekday'): void
    {
        $this->rules->locked(function () use ($subject, $year, $teacher, $versions, $days) {
            $groups = $this->classTeacherSessions($subject->schoolClass, $year, $days)->get($teacher)?->get($subject->name);
            if (!$groups?->has($subject->id) || !$groups->has(array_keys($versions))) {
                $this->rules->fail('These teaching sessions changed. Reopen the class schedule.');
            }
            foreach ($versions as $id => $version) {
                $this->changeClassTeacher(Subject::findOrFail($id), $year, $teacher, null, $version, $days);
            }
        });
    }

    public function classSwapSlots(SchoolClass $class, string $year, int $current, ?string $days, bool $lock = false, ?int $periodId = null): Collection
    {
        $slots = $this->classSessionLessons($class, $year, $periodId)->where('school_class_id', $class->id)
            ->where('entry_type', Schedule::TYPE_ACADEMIC)->whereNotNull('subject_id')
            ->when($days, fn ($query) => $query->whereIn('day', $days === 'weekend'
                ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS))
            ->with(['teacher', 'subject', 'schoolClass'])->when($lock, fn ($query) => $query->lockForUpdate())
            ->orderByDesc('teacher_id')->orderBy('id')->get();
        if (!$class->program || $class->program === 'Khmer' || $slots->isEmpty()
            || ($current ? !$slots->contains('teacher_id', $current) : $slots->whereNotNull('teacher_id')->isNotEmpty())
            || $slots->contains(fn ($slot) => ($slot->teacher_id && $slot->teacher_id != $current)
                || $slot->subject?->school_class_id != $class->id)) {
            $this->rules->fail('The class teacher changed. Reopen the class schedule.');
        }

        return $slots;
    }

    private function classSessionLessons(SchoolClass $class, string $year, ?int $periodId)
    {
        $query = Schedule::forAcademicYear($year);
        if (!$periodId) return $query;

        $period = \App\Models\EveningStudyPeriod::where('program', $class->program)->find($periodId);
        if (!$period || $class->session !== 'Evening') {
            $this->rules->fail('Choose an evening period for this program.');
        }
        return $query->where('starts_at', '>=', substr($period->starts_at, 0, 5))
            ->where('ends_at', '<=', substr($period->ends_at, 0, 5).':00');
    }

    public function exchangeOptions(SchoolClass $source, string $year, string $days, ?int $periodId = null): Collection
    {
        $options = collect();
        $classes = $this->classSessionLessons($source, $year, $periodId)->forProgram($source->program)
            ->when($periodId, fn ($q) => $q->whereHas('schoolClass', fn ($class) => $class->where('session', 'Evening')))
            ->where('school_class_id', '!=', $source->id)
            ->whereIn('day', $days === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS)
            ->where('entry_type', Schedule::TYPE_ACADEMIC)->whereNotNull('subject_id')
            ->with('schoolClass.classGroup')->get()->groupBy('school_class_id');

        foreach ($classes as $slots) {
            $teachers = $slots->pluck('teacher_id')->filter()->unique();
            if ($teachers->count() !== 1) continue;
            $class = $slots->first()->schoolClass;
            $options->push(['teacher' => $teachers->first(), 'class' => $class, 'slots' => $slots,
                'version' => $this->assignmentVersion($slots)]);
        }

        return $options->groupBy('teacher');
    }

    /**
     * Find lessons that a busy replacement teacher can exchange with the
     * selected subject lesson. An exchange is only offered for an exact
     * subject, weekday, and time match in another class of the same program.
     */
    public function subjectExchangeOptions(Collection $sourceSlots, Collection $teachers, string $year): Collection
    {
        if ($sourceSlots->isEmpty() || $teachers->isEmpty()) return collect();

        $teacherIds = $teachers->modelKeys();
        $options = collect();
        $subjectGroups = $sourceSlots->groupBy(fn (Schedule $slot) => implode('|', [
            $slot->school_class_id, $slot->subject_id, $slot->teacher_id,
        ]));
        foreach ($subjectGroups as $block) {
            $block = $block->sortBy(fn (Schedule $slot) => $slot->day.'|'.$slot->starts_at)->values();
            $source = $block->first();
            $sourceClass = $source->schoolClass;
            $sourceSubject = $source->subject;
            if (!$sourceClass || !$sourceSubject || !$source->teacher_id) continue;

            $destinationGroups = Schedule::forAcademicYear($year)
                ->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->where('school_class_id', '!=', $sourceClass->id)
                ->whereIn('teacher_id', $teacherIds)
                ->whereHas('subject', fn ($query) => $query->where('name', $sourceSubject->name))
                ->whereHas('schoolClass', fn ($query) => $query->where('program', $sourceClass->program))
                ->with(['teacher', 'subject', 'schoolClass'])
                ->orderBy('school_class_id')->orderBy('day')->orderBy('starts_at')->get()
                ->filter(fn (Schedule $destination) => $destination->schoolClass
                    && $destination->subject?->school_class_id === $destination->school_class_id
                    && $destination->schoolClass->timetableOwnerId() !== $sourceClass->timetableOwnerId())
                ->groupBy('teacher_id');

            $signature = fn (Schedule $lesson) => $lesson->day.'|'.$lesson->starts_at.'|'.$lesson->ends_at;
            foreach ($destinationGroups as $candidates) {
                $destinationBlock = collect();
                $matchesEverySourceLesson = true;
                foreach ($block as $sourceLesson) {
                    $matches = $candidates->filter(fn (Schedule $lesson) => $signature($lesson) === $signature($sourceLesson));
                    if ($matches->count() !== 1) {
                        $matchesEverySourceLesson = false;
                        break;
                    }
                    $destinationBlock->push($matches->first());
                }
                if (!$matchesEverySourceLesson || $destinationBlock->unique('id')->count() !== $block->count()) continue;
                $destinationBlock = $destinationBlock->sortBy(fn (Schedule $slot) => $slot->day.'|'.$slot->starts_at)->values();
                $destination = $destinationBlock->first();
                if ($this->hasSubjectTeacherConflict($sourceClass, $year, $sourceSubject->name,
                        $block->pluck('id')->all(), $destination->teacher_id)) continue;
                $destinationConflict = $destinationBlock->groupBy('school_class_id')->contains(
                    fn (Collection $classLessons) => $this->hasSubjectTeacherConflict(
                        $classLessons->first()->schoolClass, $year, $sourceSubject->name,
                        $classLessons->pluck('id')->all(), $source->teacher_id
                    )
                );
                if ($destinationConflict) continue;
                $options->push([
                    'teacher' => $destination->teacher_id,
                    'source' => $block,
                    'destination' => $destinationBlock,
                    'source_version' => $this->assignmentVersion($block),
                    'destination_version' => $this->assignmentVersion($destinationBlock),
                ]);
            }
        }

        return $options->groupBy('teacher')->map(fn (Collection $matches) => $matches->values());
    }

    public function exchangeSubjectLesson(Subject $subject, string $year, int $current, User $replacement,
        array $sourceIds, string $sourceVersion, array $destinationIds, string $destinationVersion, ?string $days = null): void
    {
        $this->rules->locked(function () use ($subject, $year, $current, $replacement, $sourceIds, $sourceVersion, $destinationIds, $destinationVersion, $days) {
            $subject = Subject::whereKey($subject->id)->lockForUpdate()->firstOrFail();
            $slots = Schedule::forAcademicYear($year)->whereIn('id', array_merge($sourceIds, $destinationIds))
                ->where('entry_type', Schedule::TYPE_ACADEMIC)->with(['subject', 'schoolClass'])
                ->orderBy('id')->lockForUpdate()->get();
            $sourceBlock = $slots->whereIn('id', $sourceIds)->sortBy('starts_at')->values();
            $destinationBlock = $slots->whereIn('id', $destinationIds)->sortBy('starts_at')->values();
            $source = $sourceBlock->first();
            $destination = $destinationBlock->first();
            $teacher = $replacement->fresh();
            $validDays = $days === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;

            if (!$source || !$destination || $sourceBlock->count() !== count($sourceIds) || $destinationBlock->count() !== count($destinationIds)
                || $sourceBlock->count() !== $destinationBlock->count() || $sourceBlock->intersect($destinationBlock)->isNotEmpty()
                || !$teacher || $teacher->id === $current
                || $teacher->role !== 'teacher' || $teacher->status !== 'active'
                || $source->subject_id !== $subject->id || $source->teacher_id !== $current
                || $destination->teacher_id !== $teacher->id || !$source->subject || !$destination->subject
                || !$source->schoolClass || !$destination->schoolClass
                || $source->schoolClass->program !== 'Khmer'
                || $source->subject->school_class_id !== $source->school_class_id
                || $sourceBlock->contains(fn (Schedule $slot) => $slot->subject_id !== $subject->id || $slot->teacher_id !== $current || $slot->school_class_id !== $source->school_class_id)
                || $destinationBlock->contains(fn (Schedule $slot) => !$slot->subject || !$slot->schoolClass
                    || $slot->subject->school_class_id !== $slot->school_class_id
                    || $slot->subject->name !== $source->subject->name
                    || $slot->teacher_id !== $teacher->id
                    || $slot->schoolClass->program !== $source->schoolClass->program
                    || $slot->schoolClass->timetableOwnerId() === $source->schoolClass->timetableOwnerId())
                || $this->hasSubjectTeacherConflict($source->schoolClass, $year, $source->subject->name,
                    $sourceBlock->pluck('id')->all(), $teacher->id)
                || $destinationBlock->groupBy('school_class_id')->contains(
                    fn (Collection $classLessons) => $this->hasSubjectTeacherConflict(
                        $classLessons->first()->schoolClass, $year, $source->subject->name,
                        $classLessons->pluck('id')->all(), $current
                    )
                )
                || $sourceBlock->map(fn (Schedule $slot) => $slot->day.'|'.$slot->starts_at.'|'.$slot->ends_at)->sort()->values()->all()
                    !== $destinationBlock->map(fn (Schedule $slot) => $slot->day.'|'.$slot->starts_at.'|'.$slot->ends_at)->sort()->values()->all()
                || ($days && $sourceBlock->contains(fn (Schedule $slot) => !in_array($slot->day, $validDays, true)))
                || !hash_equals($this->assignmentVersion($sourceBlock), $sourceVersion)
                || !hash_equals($this->assignmentVersion($destinationBlock), $destinationVersion)) {
                $this->rules->fail('The matching lessons changed. Reopen the class schedule and try again.');
            }

            $outgoing = User::findOrFail($current);
            $sourceAttendance = $sourceBlock->pluck('teacher_attendance_starts_on', 'id')->all();
            $destinationAttendance = $destinationBlock->pluck('teacher_attendance_starts_on', 'id')->all();

            // Free both lessons first so each teacher can take the other class
            // without the temporary overlap being treated as a conflict.
            Schedule::whereKey($sourceBlock->merge($destinationBlock)->modelKeys())->update([
                'teacher_id' => null,
                'teacher_attendance_starts_on' => null,
            ]);
            $this->setClassTeacher($sourceBlock, $year, $teacher);
            $this->setClassTeacher($destinationBlock, $year, $outgoing);

            $exchangeSnapshots = [];
            foreach ($destinationBlock->groupBy('school_class_id') as $classId => $classLessons) {
                $classIds = $classLessons->pluck('id')->all();
                $exchangeSnapshots[$classId] = [
                    'changed_at' => now()->timestamp,
                    'class_assignment' => collect($destinationAttendance)->only($classIds)->all(),
                    'teacher' => $teacher->id,
                    'sync_default' => false,
                    'version' => $this->assignmentVersion(Schedule::whereKey($classIds)->get()),
                ];
            }
            DB::table('schedule_follow_changes')->insert([
                'school_class_id' => $source->school_class_id,
                'academic_year' => $year,
                'snapshot' => json_encode([
                    'changed_at' => now()->timestamp,
                    'class_assignment' => $sourceAttendance,
                    'teacher' => $current,
                    'sync_default' => false,
                    'version' => $this->assignmentVersion(Schedule::whereKey($sourceBlock->modelKeys())->get()),
                    'exchange_classes' => $exchangeSnapshots,
                ], JSON_THROW_ON_ERROR),
            ]);
        });
    }

    private function hasSubjectTeacherConflict(SchoolClass $class, string $year, string $subjectName,
        array $changingIds, int $assignedTeacherId): bool
    {
        return Schedule::forAcademicYear($year)
            ->where('school_class_id', $class->id)
            ->whereIn('day', TeacherManagementService::DAYS)
            ->whereNotNull('teacher_id')
            ->where('teacher_id', '!=', $assignedTeacherId)
            ->whereNotIn('id', $changingIds)
            ->whereHas('subject', fn ($query) => $query->where('name', $subjectName))
            ->exists();
    }

    public function swapClassTeacher(Subject $subject, string $year, int $current, ?User $replacement, string $version,
        ?string $days, ?int $exchangeId = null, ?string $exchangeVersion = null, ?int $periodId = null, ?int $coverTeacher = null): void
    {
        $this->rules->locked(function () use ($subject, $year, $current, $replacement, $version, $days, $exchangeId, $exchangeVersion, $periodId, $coverTeacher) {
            $class = $subject->schoolClass;
            $slots = $this->classSwapSlots($class, $year, $current, $days, true, $periodId);
            if ((!$current && (!$replacement || !$days || ($exchangeId && ($coverTeacher === null || $days !== 'weekend')))) || $replacement?->id === $current || !$slots->contains('subject_id', $subject->id)
                || !hash_equals($this->assignmentVersion($slots), $version)) {
                $this->rules->fail('The assignment changed. Refresh the class schedule and try again.');
            }

            $snapshot = [];
            if ($exchangeId !== null) {
                $other = SchoolClass::whereKey($exchangeId)->lockForUpdate()->firstOrFail();
                if (!$days || $other->timetableOwnerId() === $class->timetableOwnerId() || $other->program !== $class->program) {
                    $this->rules->fail('Choose a different class in the same program.');
                }
                $otherSlots = $this->classSwapSlots($other, $year, $replacement->id, $days, true, $periodId);
                if (!hash_equals($this->assignmentVersion($otherSlots), $exchangeVersion ?? '')) {
                    $this->rules->fail('The other class changed. Reopen the class schedule.');
                }
                // Free the outgoing teacher before checking the incoming lessons. Both writes roll back together.
                Schedule::whereKey($slots->modelKeys())->update(['teacher_id' => null]);
                $outgoing = $current || $coverTeacher ? User::findOrFail($current ?: $coverTeacher) : null;
                if (!$current && ($outgoing?->id === $replacement->id || $other->session !== $class->session
                    || ($outgoing && !$outgoing->weekend_teaching && !Schedule::forAcademicYear($year)
                        ->whereIn('day', TeacherManagementService::WEEKEND_DAYS)->whereNotNull('subject_id')
                        ->where('teacher_id', $outgoing->id)->exists()))) {
                    $this->rules->fail('Choose another weekend teacher for the other class.');
                }
                $snapshot['exchange'] = $this->assignWholeClass($otherSlots, $year, $replacement->id, $outgoing);
                $snapshot['exchange_class'] = $other->id;
            }
            $snapshot += $this->assignWholeClass($slots, $year, $current, $replacement ? User::findOrFail($replacement->id) : null, $exchangeId === null);
            DB::table('schedule_follow_changes')->insert([
                'school_class_id' => $class->id, 'academic_year' => $year,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
        });
    }

    private function assignWholeClass(Collection $slots, string $year, int $current, ?User $replacement, bool $wholeReplacement = false): array
    {
        $previous = $slots->pluck('teacher_attendance_starts_on', 'id')->all();
        $open = $slots->whereNull('teacher_id')->modelKeys();
        $this->setClassTeacher($slots, $year, $replacement, $wholeReplacement);
        $defaults = [];
        foreach ($slots->pluck('subject')->unique('id') as $item) {
            if ($item->schedules()->whereNotIn('id', $slots->modelKeys())->exists()) continue;
            $defaults[$item->id] = $item->teacher_id;
            Subject::whereKey($item->id)->update(['teacher_id' => $replacement?->id]);
        }

        return [
            'changed_at' => now()->timestamp, 'class_assignment' => $previous,
            'teacher' => $current ?: null, 'sync_default' => false, 'class_defaults' => $defaults, 'open_slots' => $open,
            'version' => $this->assignmentVersion(Schedule::whereKey($slots->modelKeys())->get()),
        ];
    }

    public function changeClassTeacher(Subject $subject, string $year, ?int $current, ?User $replacement, string $version, ?string $days = null): void
    {
        $this->rules->locked(function () use ($subject, $year, $current, $replacement, $version, $days) {
            $subject->refresh();
            $slots = Schedule::forAcademicYear($year)->where('school_class_id', $subject->school_class_id)
                ->when($days, fn ($query) => $query->whereIn('day', $days === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS))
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
        if (isset($snapshot['exchange_classes'])) {
            Schedule::whereKey($slots->modelKeys())->update(['teacher_id' => null]);
            foreach ($snapshot['exchange_classes'] as $exchangeClassId => $exchangeSnapshot) {
                $this->undoClassTeacher((int) $exchangeClassId, $year, $exchangeSnapshot);
            }
        } elseif (isset($snapshot['exchange'])) {
            Schedule::whereKey($slots->modelKeys())->update(['teacher_id' => null]);
            $this->undoClassTeacher($snapshot['exchange_class'], $year, $snapshot['exchange']);
        }
        foreach ($snapshot['class_defaults'] ?? [] as $id => $original) {
            $item = Subject::whereKey($id)->lockForUpdate()->first();
            if (!$item || $item->teacher_id !== $slots->first()->teacher_id) {
                $this->rules->fail('The class assignment has changed. Refresh the timetable.');
            }
            Subject::whereKey($id)->update(['teacher_id' => $original]);
        }
        if (!empty($snapshot['open_slots'])) {
            Schedule::whereKey($snapshot['open_slots'])->update(['teacher_id' => null]);
            $slots = $slots->whereNotIn('id', $snapshot['open_slots']);
        }
        $this->setClassTeacher($slots, $year, $snapshot['teacher'] ? User::findOrFail($snapshot['teacher']) : null);
        foreach ($previous as $id => $date) {
            Schedule::whereKey($id)->update(['teacher_attendance_starts_on' => $date]);
        }
        if ($snapshot['sync_default']) Subject::whereKey($subject->id)->update(['teacher_id' => $snapshot['teacher']]);
    }

    private function setClassTeacher(Collection $slots, string $year, ?User $teacher, bool $wholeReplacement = false): void
    {
        Schedule::whereKey($slots->modelKeys())->update(['teacher_id' => $teacher?->id, 'teacher_attendance_starts_on' => null]);
        if (!$teacher) return;
        foreach ($slots as $slot) {
            $slot->teacher_id = $teacher->id;
            $this->checkUnassignedTeacher($slot, $teacher, $year, wholeReplacement: $wholeReplacement);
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

    // Read-only preview. Saving still checks each lesson inside the assignment lock.
    public function classTeacherErrors(Collection $teachers, Collection $slots, string $year, bool $firstOnly): array
    {
        $class = $slots->first()->schoolClass;
        $ids = $teachers->modelKeys();
        $days = $slots->pluck('day')->unique();
        $busy = Schedule::forAcademicYear($year)->whereIn('teacher_id', $ids)->whereIn('day', $days)
            ->toBase()->get(['teacher_id', 'day', 'starts_at', 'ends_at'])
            ->concat(ClassroomBooking::whereIn('teacher_id', $ids)->whereIn('day_of_week', $days)
                ->toBase()->get(['teacher_id', 'day_of_week as day', 'starts_at', 'ends_at']))
            ->groupBy(['teacher_id', 'day']);
        $periods = DB::table('teacher_working_periods')->whereIn('teacher_id', $ids)
            ->whereIn('weekday', $days)->get()->groupBy('teacher_id');
        $breaks = DB::table('teacher_breaks')->join('teacher_break_plans', 'teacher_break_plans.id', '=', 'teacher_breaks.teacher_break_plan_id')
            ->whereIn('teacher_id', $ids)->whereIn('weekday', $days)->get(['teacher_id', 'weekday', 'start_time', 'end_time'])->groupBy('teacher_id');
        $sessions = $class->program === 'English' && $class->session
            ? Schedule::with('schoolClass')->whereIn('teacher_id', $ids)->whereIn('day', $days)
                ->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->whereHas('schoolClass', fn ($q) => $q->where('session', $class->session))
                ->get()->groupBy(['teacher_id', 'day'])
            : collect();

        $replacing = $slots->modelKeys();
        $errors = [];
        $subjectOwners = [];
        $empty = collect();
        foreach ($slots as $slot) {
            $lesson = clone $slot;
            $lesson->academic_year = $year;
            $week = in_array($slot->day, TeacherManagementService::WEEKEND_DAYS, true) ? 'weekend' : 'weekday';
            $assigned = $subjectOwners[$week][$slot->subject_id] ??= $this->subjectTeachers($lesson, $class, $slot->subject, $replacing)
                ->distinct()->pluck('teacher_id');
            foreach ($teachers as $teacher) {
                $id = $teacher->id;
                if ($firstOnly && isset($errors[$id])) continue;
                $commitments = $busy->get($id)?->get($slot->day);
                if ($commitments?->contains(fn ($other) => TeacherManagementService::overlaps(
                    $slot->starts_at, $slot->ends_at, $other->starts_at, $other->ends_at))) {
                    $errors[$id][$slot->id] = 'Teacher is busy during this lesson.';
                    continue;
                }
                if ($assigned->contains(fn ($owner) => $owner != $id)) {
                    $errors[$id][$slot->id] = 'Another teacher is assigned to this subject.';
                    continue;
                }
                try {
                    $this->validateTeacherEligibility($lesson, $class, $lesson->subject, $teacher,
                        $periods->get($id, $empty), $breaks->get($id, $empty),
                        $sessions->get($id)?->get($lesson->day) ?? $empty);
                } catch (ValidationException $exception) {
                    $errors[$id][$slot->id] = $exception->validator->errors()->first();
                }
            }
        }
        return $errors;
    }

    private function subjectTeachers(Schedule $lesson, SchoolClass $class, Subject $subject, array $replacing)
    {
        $weekend = in_array($lesson->day, TeacherManagementService::WEEKEND_DAYS, true);
        $days = $weekend ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
        $studyPeriod = $class->session === 'Evening' ? \App\Models\EveningStudyPeriod::where('program', $class->program)->where('starts_at', '<=', $lesson->starts_at)->where('ends_at', '>=', $lesson->ends_at)->first() : null;
        $otherTeachers = Schedule::where('school_class_id', $class->id)
            ->whereNotIn('id', $replacing)
            ->whereIn('day', $days)
            ->whereHas('subject', fn ($query) => $query->where('name', $subject->name))
            ->whereNotNull('teacher_id')
            ->when($lesson->id, fn ($query) => $query->where('id', '!=', $lesson->id))
            ->when($lesson->academic_year, fn ($query) => $query->where(fn ($year) => $year
                ->where('academic_year', $lesson->academic_year)->orWhereNull('academic_year')));
        if ($class->program === 'Japan' && $studyPeriod) $otherTeachers->where('starts_at', '<', $studyPeriod->ends_at)->where('ends_at', '>', $studyPeriod->starts_at);
        return $otherTeachers;
    }

    private function validateTeacherAssignment(Schedule $lesson, SchoolClass $class, Subject $subject, bool $teacherRules = true, ?User $teacher = null, array $replacing = []): void
    {
        if ($lesson->teacher_id && $this->subjectTeachers($lesson, $class, $subject, $replacing)->where('teacher_id', '!=', $lesson->teacher_id)->exists()) {
            $weekend = in_array($lesson->day, TeacherManagementService::WEEKEND_DAYS, true);
            $schedule = $weekend ? 'weekend' : 'weekday';
            $this->rules->fail('Each subject must have one teacher per '.$schedule.' timetable. Use the same teacher for all '.$schedule.' '.$subject->name.' lessons in this class, academic year, and study time, or reassign those lessons together.');
        }
        if (! $teacherRules) return;
        $teacher ??= User::findOrFail($lesson->teacher_id);
        $this->validateTeacherEligibility($lesson, $class, $subject, $teacher);
    }

    private function validateTeacherEligibility(Schedule $lesson, SchoolClass $class, Subject $subject, User $teacher,
        ?Collection $periods = null, ?Collection $breaks = null, ?Collection $sameSession = null): void
    {
        $weekend = in_array($lesson->day, TeacherManagementService::WEEKEND_DAYS, true);
        $sessions = app(\App\Support\TeacherSessionPrograms::class);
        $profile = $weekend ? $teacher->weekend_teaching : null;
        $primary = $profile ? ($profile['program'] ?? null) : $teacher->program;
        if ($primary !== $class->program
            && ! $sessions->covers($teacher, $class, $lesson->starts_at, $lesson->ends_at, $weekend && $profile !== null)) {
            $this->rules->fail('Choose a teacher assigned to this program and session.');
        }
        $qualified = ($class->program && $class->program !== 'Khmer')
            || $this->rules->qualifications($teacher)->contains($subject->name)
            || $sessions->covers($teacher, $class, $lesson->starts_at, $lesson->ends_at, $weekend, $subject->name);
        if ($teacher->role !== 'teacher' || $teacher->status !== 'active' || ! $qualified) $this->rules->fail('Select an active qualified teacher.');
        $this->rules->validateEnglishSession($teacher, $lesson, $class, $sameSession);
        $periods ??= $this->rules->periods($teacher);
        $unavailable = $periods->contains(fn ($period) => $period->weekday === $lesson->day && $period->unavailable
            && $this->rules::overlaps($lesson->starts_at, $lesson->ends_at, $period->start_time, $period->end_time));
        $soleClassTeacher = $class->program !== 'Khmer' && ! $unavailable
            && $this->isSoleClassTeacher($teacher, $class, $lesson->academic_year);
        if (! $this->rules->onDuty($teacher, $lesson->day, $lesson->starts_at, $lesson->ends_at, $periods)
            && ! $this->rules->canWorkAssignedSession($teacher, $class, $lesson->day, $lesson->starts_at, $lesson->ends_at, $periods)
            && ! $this->rules->canAddWeekendWork($teacher, $class, $lesson->day, $lesson->starts_at, $lesson->ends_at, $periods)
            && ! $soleClassTeacher) $this->rules->fail('Teacher is unavailable during this lesson.');
        if (($breaks ?? $this->rules->breaks($teacher))->contains(fn ($b) => $b->weekday === $lesson->day && $this->rules::overlaps($lesson->starts_at, $lesson->ends_at, $b->start_time, $b->end_time))) $this->rules->fail('Teacher has a designated free period.');
        if ($class->program !== 'Khmer') return;
        $others = Schedule::with('subject')->where('teacher_id', $teacher->id)->when($lesson->academic_year,fn ($q)=>$q->where(fn ($year)=>$year->where('academic_year',$lesson->academic_year)->orWhereNull('academic_year')))->when($lesson->id, fn ($q) => $q->where('id', '!=', $lesson->id))->get();
        if ($this->rules->exceedsSubjectLimit($teacher, $subject, $others)) $this->rules->fail('Khmer teacher exceeds the two-subject limit.');
    }

    private function isSoleClassTeacher(User $teacher, SchoolClass $class, ?string $year): bool
    {
        $teacherIds = Schedule::where('school_class_id', $class->id)
            ->where('entry_type', Schedule::TYPE_ACADEMIC)
            ->whereNotNull('subject_id')->whereNotNull('teacher_id')
            ->when($year, fn ($query) => $query->where(fn ($scope) => $scope->where('academic_year', $year)->orWhereNull('academic_year')))
            ->distinct()->pluck('teacher_id');

        return $teacherIds->count() === 1 && (int) $teacherIds->first() === (int) $teacher->id;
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
