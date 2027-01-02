<?php

namespace App\Services;

use App\Models\ClassAttendance;
use App\Models\EveningStudyPeriod;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentExcuse;
use App\Models\User;
use App\Support\AcademicYear;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeachingAttendance
{
    public const STATUSES = ['present', 'late', 'absent', 'excused'];

    public function periods(User $teacher, Carbon $date)
    {
        return Schedule::with(['subject.schoolClass.classGroup', 'schoolClass.classGroup', 'classroom.buildingRecord'])
            ->where('teacher_id', $teacher->id)
            ->whereNotNull('subject_id')
            ->where('day', $date->format('l'))
            ->forTeacherAttendanceOn($date->toDateString())
            ->forAcademicYear(AcademicYear::forDate($date))
            ->orderBy('starts_at')->orderBy('id');
    }

    public function dashboardAssignments(User $teacher, Carbon $date): array
    {
        if (!$date->isWeekend()) return $this->assignedSessionPrograms($teacher, $date);

        $profile = $teacher->weekend_teaching ?? [];
        $sessions = $profile['sessions'] ?? [];
        if (!empty($profile['program']) && !in_array($profile['program'], array_column($sessions, 'program'), true)) {
            // A primary program alone does not imply a morning or afternoon class.
            $sessions['Weekend'] = ['program' => $profile['program']];
        }
        return $this->sessionDetails($teacher, $sessions, $date, null);
    }

    public function assignedSessionPrograms(User $teacher, ?Carbon $date = null, ?string $academicYear = null): array
    {
        return $this->sessionDetails($teacher, $teacher->teacher_session_programs ?? [], $date, $academicYear);
    }

    private function sessionDetails(User $teacher, array $assignments, ?Carbon $date, ?string $academicYear): array
    {
        $programs = array_unique(array_column($assignments, 'program'));
        if ($programs === []) return [];
        $academicYear ??= $date ? AcademicYear::forDate($date) : AcademicYear::current();

        $teacherLessons = fn ($lessons) => $lessons->where('teacher_id', $teacher->id)
            ->when($date, fn ($query) => $query->whereIn('day', $date->isWeekend() ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS))
            ->whereNotNull('subject_id')->forAcademicYear($academicYear);
        $scheduled = $date ? SchoolClass::withoutGlobalScope('unmerged')->whereIn('program', $programs)
            ->whereHas('schedules', $teacherLessons)->distinct()->pluck('program')->flip() : collect();
        $assigned = $date ? SchoolClass::withoutGlobalScope('unmerged')->whereIn('program', $programs)
            ->when($date->isWeekend(),
                fn ($classes) => $classes->whereHas('classGroup', fn ($groups) => $groups->where('class_days', 'weekend')),
                fn ($classes) => $classes->whereDoesntHave('classGroup', fn ($groups) => $groups->where('class_days', 'weekend')))
            ->where(fn ($classes) => $classes->where('teacher_id', $teacher->id)
                ->orWhereHas('classGroup', fn ($groups) => $groups->where('teacher_id', $teacher->id))
                ->orWhereHas('subjects', fn ($subjects) => $subjects->forTeaching()->where('teacher_id', $teacher->id))
                ->orWhereHas('schedules', $teacherLessons))
            ->distinct()->pluck('program')->flip() : collect();

        $periodIds = array_filter(array_column($assignments, 'period'));
        $periods = $periodIds ? EveningStudyPeriod::whereKey($periodIds)->get()->keyBy('id') : collect();

        $classIds = SchoolClass::withoutGlobalScope('unmerged')->whereIn('program', $programs)
            ->where(fn ($classes) => $classes->where('teacher_id', $teacher->id)
                ->orWhereHas('classGroup', fn ($groups) => $groups->where('teacher_id', $teacher->id)))
            ->get()->map(fn (SchoolClass $class) => $class->timetableOwnerId())->unique();
        $classLessons = $classIds->isEmpty() ? collect() : Schedule::with(['schoolClass.classGroup', 'subject', 'classroom.buildingRecord', 'teacher:id,name'])
            ->whereIn('school_class_id', $classIds)->whereNotNull('subject_id')
            ->where(fn ($lessons) => $lessons->whereNull('teacher_id')->orWhere('teacher_id', '!=', $teacher->id))
            ->when($date, fn ($lessons) => $lessons->where('day', $date->format('l')))->forAcademicYear($academicYear)
            ->orderBy('starts_at')->orderBy('id')->get()
            ->filter(fn (Schedule $lesson) => ($lesson->schoolClass?->classGroup?->class_days === 'weekend')
                === in_array($lesson->day, TeacherManagementService::WEEKEND_DAYS, true));

        return collect($assignments)->map(function (array $assignment, string $slot) use ($periods, $scheduled, $assigned, $classLessons) {
            $program = $assignment['program'];
            $period = $periods->get($assignment['period'] ?? null);
            $evening = str_starts_with($slot, 'evening_');
            $session = $evening ? 'Evening' : $slot;

            return [
                'slot' => $slot,
                'program' => $program,
                'session' => $session,
                'label' => $evening ? __('Evening :number', ['number' => substr($slot, 8)]) : __($slot),
                'start' => $period ? substr($period->starts_at, 0, 5) : null,
                'end' => $period ? substr($period->ends_at, 0, 5) : null,
                'attendanceStartsOn' => $assignment['attendance_starts_on'] ?? null,
                'classLessons' => $classLessons->filter(fn (Schedule $lesson) =>
                    $lesson->schoolClass?->program === $program && $lesson->schoolClass?->session === $session
                    && (! $evening || ($period && substr($lesson->starts_at, 0, 5) >= substr($period->starts_at, 0, 5)
                        && substr($lesson->ends_at, 0, 5) <= substr($period->ends_at, 0, 5)))),
                'status' => match (true) {
                    $scheduled->has($program) => __('No lessons scheduled for this session on this date.'),
                    $assigned->has($program) => __('Class assigned. No teaching lessons assigned to you yet.'),
                    default => __('No class assigned yet.'),
                },
            ];
        })->values()->all();
    }

    public function classroomReferenceLessons(User $teacher, ?string $academicYear = null): \Illuminate\Support\Collection
    {
        return collect($this->assignedSessionPrograms($teacher, academicYear: $academicYear))->pluck('classLessons')->flatten(1)->unique('id');
    }

    public function englishClassroomOptions(User $teacher, ?\Illuminate\Support\Collection $referenceLessons = null): \Illuminate\Database\Eloquent\Builder
    {
        $referenceClassIds = ($referenceLessons ?? $this->classroomReferenceLessons($teacher))->pluck('school_class_id')->unique();

        return SchoolClass::where('school_classes.program', 'English')->where(function ($classes) use ($teacher, $referenceClassIds) {
            $classes->scheduledForTeacher($teacher)
                ->orWhere(fn ($assigned) => $assigned
                    ->where(fn ($owners) => $owners->where('teacher_id', $teacher->id)
                        ->orWhereHas('classGroup', fn ($groups) => $groups->where('teacher_id', $teacher->id)))
                    ->where(fn ($timetables) => $timetables->whereIn('school_classes.id', $referenceClassIds)
                        ->orWhereIn('shared_timetable_class_id', $referenceClassIds)));
        });
    }

    public function matchesClassDays(Schedule $period, Carbon $date): bool
    {
        $class = $period->schoolClass ?? $period->subject?->schoolClass;

        return $class !== null && ($class->classGroup?->class_days === 'weekend') === $date->isWeekend();
    }

    public function additionalWeekdayTimetableMinutes(User $teacher, string $academicYear): int
    {
        $referenceLessons = collect($this->assignedSessionPrograms($teacher, academicYear: $academicYear))
            ->pluck('classLessons')->flatten(1)->whereIn('day', TeacherManagementService::DAYS);
        if ($referenceLessons->isEmpty()) return 0;

        $assigned = Schedule::where('teacher_id', $teacher->id)->whereIn('day', TeacherManagementService::DAYS)
            ->whereNotNull('subject_id')->forAcademicYear($academicYear)->get()->groupBy('day');
        $visible = $referenceLessons->reject(fn (Schedule $lesson) => $assigned->get($lesson->day, collect())
            ->contains(fn (Schedule $own) => TeacherManagementService::overlaps($own->starts_at, $own->ends_at, $lesson->starts_at, $lesson->ends_at)));

        return TeacherManagementService::workingMinutes($visible->map(fn (Schedule $lesson) => [
            'weekday' => $lesson->day, 'start_time' => $lesson->starts_at, 'end_time' => $lesson->ends_at, 'unavailable' => false,
        ]));
    }

    public function roster(Schedule $period)
    {
        $class = $period->schoolClass ?? $period->subject?->schoolClass;

        return Student::where('status', 'active')->enrolledIn([$class?->id]);
    }

    public function records(Schedule $period, Collection $students, string $date)
    {
        $class = $period->schoolClass ?? $period->subject?->schoolClass;

        return app(ClassAttendanceReportService::class)
            ->forDates(new Collection([$class]), $students->load('studyClasses'), $date, $date)
            ->keyBy('student_id');
    }

    public function excuses(Schedule $period, string $date)
    {
        $class = $period->schoolClass ?? $period->subject?->schoolClass;

        return StudentExcuse::where('session', $class?->session)->overlapping($date, $date);
    }

    public function save(User $teacher, Schedule $period, Student $student, string $date, string $status): void
    {
        $class = $period->schoolClass ?? $period->subject?->schoolClass;
        abort_unless($class && $this->roster($period)->whereKey($student)->exists(), 403);

        DB::transaction(function () use ($teacher, $class, $period, $student, $date, $status) {
            Student::whereKey($student)->lockForUpdate()->firstOrFail(['id']);
            if (! Carbon::parse($date)->isWeekend() && $this->excuses($period, $date)->where('student_id', $student->id)->exists()) {
                throw ValidationException::withMessages(['status' => __('This student has an approved excuse for this session.')]);
            }

            $key = ['school_class_id' => $class->id, 'student_id' => $student->id, 'date' => $date];
            ClassAttendance::updateOrCreate($key, ['status' => $status, 'recorded_by' => $teacher->id]);
        });
    }
}
