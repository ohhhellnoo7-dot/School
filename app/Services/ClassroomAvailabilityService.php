<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\ClassroomBooking;
use App\Models\Schedule;
use App\Support\AcademicYear;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ClassroomAvailabilityService
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_BUSY = 'busy';

    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_OUT_OF_SERVICE = 'out_of_service';

    /**
     * The second argument may be a filter array, or a separate HH:MM value
     * when the first argument contains only a date.
     *
     * @param  array<string, mixed>|string|null  $timeOrFilters
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array{classroom: Classroom, status: string, current: ?ClassroomBooking, next: ?ClassroomBooking}>
     */
    public function forMoment(
        CarbonInterface|string $moment,
        array|string|null $timeOrFilters = [],
        array $filters = []
    ): Collection {
        $timezone = config('classrooms.timezone', 'Asia/Bangkok');
        if (is_array($timeOrFilters)) {
            $filters = $timeOrFilters;
        } elseif (filled($timeOrFilters)) {
            $date = $moment instanceof CarbonInterface
                ? $moment->setTimezone($timezone)->format('Y-m-d')
                : substr(trim($moment), 0, 10);
            $moment = $date.' '.$timeOrFilters;
        }

        $selected = $moment instanceof CarbonInterface
            ? CarbonImmutable::instance($moment)->setTimezone($timezone)
            : CarbonImmutable::parse($moment, $timezone);
        $holiday = app(SchoolHolidayClosure::class)->holiday($selected);
        $activeStudies = \App\Models\TemporaryClassStudy::whereDate('date', $selected->toDateString())
            ->where('starts_at', '<=', $selected->format('H:i:s'))->where('ends_at', '>', $selected->format('H:i:s'))->get();
        $minute = ($selected->hour * 60) + $selected->minute;
        $day = $selected->englishDayOfWeek;
        $academicYear = $filters['academic_year'] ?? AcademicYear::forDate($selected);
        $weeklyLessons = Schedule::with(['subject.teacher', 'teacher', 'schoolClass.classGroup'])->where(fn ($q)=>$q->where('academic_year',$academicYear)->orWhereNull('academic_year'))->get();
        $scheduledSubjects = $weeklyLessons->filter(fn ($lesson) => $lesson->teacher_id && $lesson->subject && $lesson->schoolClass?->class_group_id)
            ->groupBy(['schoolClass.class_group_id', 'teacher_id']);
        $scheduleDays = match ($filters['detail_days'] ?? $filters['class_days'] ?? null) {
            'weekday' => TeacherManagementService::DAYS,
            'weekend' => TeacherManagementService::WEEKEND_DAYS,
            default => null,
        };
        $scheduledOwnerIds = $weeklyLessons->pluck('school_class_id')->filter()->flip();
        $scheduledSubjectIds = $weeklyLessons->pluck('subject_id')->filter()->flip();
        // Detail selectors scope the contents, while ordinary availability filters only find rooms.
        $scopeProgram = $filters['detail_program'] ?? null;
        $scopeSession = $filters['detail_session'] ?? null;
        $period = \App\Models\EveningStudyPeriod::options($scopeProgram)[$filters['detail_evening_period'] ?? 0] ?? null;
        $period = is_array($period) && isset($period['starts_at']) ? $period : null;
        $weeklyLessons = $weeklyLessons->filter(fn ($lesson) =>
            ($scheduleDays === null || in_array($lesson->day, $scheduleDays, true)) &&
            (! $scopeProgram || $lesson->schoolClass?->program === $scopeProgram) &&
            (! $scopeSession || $lesson->schoolClass?->session === $scopeSession) && ChineseEveningPeriod::matches($lesson, $period));
        $lessons = $holiday ? collect() : $weeklyLessons->where('day', $day);
        $dailyLessonsByRoom = $lessons->groupBy('classroom_id');
        if (($filters['refresh_teacher_attendance'] ?? true) && $selected->isWeekend() && $selected->isToday()
            && in_array(auth()->user()?->role, ['administrator', 'teacher'], true)) {
            app(TeacherScanAttendance::class)->refreshDate($selected->toDateString(), $lessons
                ->reject(fn (Schedule $lesson) => $lesson->isRelaxation())
                ->pluck('teacher_id')->filter()->unique()->values()->all());
        }
        $dailyTeacherStatuses = $holiday ? collect() : \App\Models\TeacherAttendance::whereDate('date', $selected->toDateString())->pluck('status', 'teacher_id');
        $teacherAttendance = $dailyTeacherStatuses->filter(fn ($status) => in_array($status, ['absent', 'excused'], true));
        $weeklyBookings = ClassroomBooking::with('classGroup', 'classSession', 'teacher')
            ->when($scheduleDays !== null, fn ($query) => $query->whereIn('day_of_week', $scheduleDays))
            ->get()->filter(fn ($booking) => (! $scopeProgram || $booking->classGroup?->program === $scopeProgram) && (! $scopeSession || $booking->classSession?->session === $scopeSession) && ChineseEveningPeriod::matches($booking, $period))->groupBy('classroom_id');
        $programsByRoom = $weeklyLessons->groupBy('classroom_id')->map(fn ($entries) => $entries->pluck('schoolClass.program')->filter());
        $cohorts = \App\Models\SchoolClass::with(['classGroup.homeroomTeacher', 'classGroup.secondHomeroomTeacher', 'subjects.teacher'])->withCount(['students as enrolled_count' => fn ($query) => $query->where('status', 'active')])->get();
        $subjectsByClassGroup = $cohorts->whereNotNull('class_group_id')->groupBy('class_group_id')->map(fn ($classes) => $classes->flatMap->subjects
            ->filter(fn ($subject) => $subject->teacher_id && !$scheduledSubjectIds->has($subject->id)
                && ($subject->required_weekly_minutes === null || $subject->required_weekly_minutes > 0))
            ->groupBy('teacher_id'));
        $lessonsByRoom = $weeklyLessons->groupBy('classroom_id');
        $visibleStudyClasses = auth()->check() && in_array(auth()->user()->role, ['student', 'parent'], true)
            ? \App\Models\SchoolClass::enrolledFor(auth()->user())->get() : null;
        $cohortsByProgram = ($visibleStudyClasses === null ? $cohorts : $cohorts->whereIn('id', $visibleStudyClasses->modelKeys()))
            ->groupBy('program');

        $programSessionMap = \App\Models\Program::sessionMap();
        $rooms = Classroom::query()
            ->with(['buildingRecord', 'bookings' => fn ($query) => $query
                ->where('day_of_week', $holiday || ($scheduleDays !== null && ! in_array($day, $scheduleDays, true)) ? null : $day)
                ->with(['classGroup', 'classSession', 'teacher'])
                ->orderBy('starts_minute')])
            ->orderBy('room_number')
            ->get();

        return $rooms
            ->map(function (Classroom $classroom) use ($minute, $day, $dailyLessonsByRoom, $weeklyBookings, $programsByRoom, $cohortsByProgram, $lessonsByRoom, $visibleStudyClasses, $scopeProgram, $scopeSession, $filters, $teacherAttendance, $activeStudies, $dailyTeacherStatuses, $period, $scheduledOwnerIds, $scheduledSubjectIds, $programSessionMap, $holiday, $scheduledSubjects, $subjectsByClassGroup) {
                $programs = ($programsByRoom->get($classroom->id) ?? collect())
                    ->merge(($weeklyBookings->get($classroom->id) ?? collect())->pluck('classGroup.program'))
                    ->filter()->unique()->sort()->values();
                $buildProgramDetails = function ($program, $detailSession = null) use ($classroom, $weeklyBookings, $lessonsByRoom, $cohortsByProgram, $visibleStudyClasses, $day, $minute, $teacherAttendance, $period, $scheduledOwnerIds, $scheduledSubjectIds, $holiday, $filters, $scheduledSubjects, $subjectsByClassGroup) {
                    $programLessons = ($lessonsByRoom->get($classroom->id) ?? collect())->filter(fn ($lesson) => $lesson->schoolClass?->program === $program && (! $detailSession || $lesson->schoolClass?->session === $detailSession));
                    $programBookings = ($weeklyBookings->get($classroom->id) ?? collect())->filter(fn ($booking) => $booking->classGroup?->program === $program && (! $detailSession || $booking->classSession?->session === $detailSession));
                    if ($visibleStudyClasses !== null) {
                        $programLessons = $programLessons->filter(fn ($lesson) => $visibleStudyClasses->contains(fn ($class) => $class->timetableOwnerId() === (int) $lesson->school_class_id));
                        $programBookings = $programBookings->filter(fn ($booking) => $visibleStudyClasses->contains(fn ($class) => $class->class_group_id === $booking->class_group_id && $class->session === $booking->classSession?->session));
                    }
                    $ownerIds = $programLessons->pluck('school_class_id')->filter()->flip();
                    $classes = $cohortsByProgram->get($program, collect())->filter(fn ($class) => (! $detailSession || $class->session === $detailSession) && ($ownerIds->has($class->timetableOwnerId()) ||
                        ((! $period || ! $scheduledOwnerIds->has($class->timetableOwnerId())) && $programBookings->contains(fn ($booking) => $booking->class_group_id === $class->class_group_id && $booking->classSession?->session === $class->session))));
                    $todayLessons = $holiday ? collect() : $programLessons->where('day', $day)->sortBy('starts_at');
                    $displayLesson = $todayLessons->first(fn ($lesson) => TeacherManagementService::minute($lesson->starts_at) <= $minute && TeacherManagementService::minute($lesson->ends_at) > $minute)
                        ?? $todayLessons->first(fn ($lesson) => TeacherManagementService::minute($lesson->starts_at) > $minute);
                    $teacherLessons = $programLessons;
                    $teacherBookings = $programBookings;
                    // Keep scheduled subjects with their lesson rooms and show unscheduled assignments with their cohort.
                    $assignedSubjects = $program === 'Khmer' ? $classes->flatMap->subjects
                        ->filter(fn ($subject) => $subject->teacher
                            && ($subject->required_weekly_minutes === null || $subject->required_weekly_minutes > 0)
                            && !$scheduledSubjectIds->has($subject->id)) : collect();
                    $classGroups = $classes->pluck('classGroup')->filter()->unique('id');
                    $homerooms = $classGroups->groupBy(fn ($group) => array_keys($group->homeroomAssignments()));
                    $lessonsByTeacher = $teacherLessons->groupBy('teacher_id');
                    $subjectsByTeacher = $assignedSubjects->groupBy('teacher_id');
                    $teacherAssignments = $teacherLessons->pluck('teacher')
                        ->merge($teacherBookings->pluck('teacher'))->merge($assignedSubjects->pluck('teacher'))
                        ->merge($classGroups->flatMap(fn ($group) => $group->homeroomTeachers()))->filter()->unique('id')
                        ->map(fn ($teacher) => [
                            'id' => $teacher->id,
                            'name' => $teacher->name,
                            'photo_url' => $teacher->profile_photo_url,
                            'homerooms' => $homerooms->get($teacher->id, collect())->pluck('display_name')->values(),
                            'homeroom_sessions' => $homerooms->get($teacher->id, collect())->sum(fn ($group) => $group->homeroomAssignments()[$teacher->id]),
                            'attendance_status' => $teacherAttendance->get($teacher->id),
                            'subjects' => $lessonsByTeacher->get($teacher->id, collect())->pluck('subject.name')
                                ->merge($subjectsByTeacher->get($teacher->id, collect())->pluck('name'))->filter()->unique()->values(),
                            'homeroom_teacher_subjects' => $homerooms->get($teacher->id, collect())->flatMap(fn ($group) =>
                                ($scheduledSubjects->get($group->id)?->get($teacher->id) ?? collect())->pluck('subject.name')
                                    ->merge(($subjectsByClassGroup->get($group->id)?->get($teacher->id) ?? collect())->pluck('name'))
                            )->filter()->unique()->values(),
                            'supervisor' => $teacherBookings->contains('teacher_id', $teacher->id),
                        ])->sortByDesc(fn ($assignment) => $assignment['homerooms']->count())->values();
                    $enrolledClasses = ($filters['detail_days'] ?? $filters['class_days'] ?? null) === 'weekend'
                        ? $classes->filter(fn ($class) => $class->classGroup?->class_days === 'weekend')
                        : $classes;
                    return [
                        'display_lesson' => $displayLesson,
                        'display_teacher_attendance' => $teacherAttendance->get($displayLesson?->teacher_id),
                        'students' => $enrolledClasses->sum('enrolled_count'),
                        'classes' => $classes->pluck('label')->unique()->values(),
                        'class_ids' => $classes->pluck('id')->values(),
                        'enrolled_class_ids' => $enrolledClasses->pluck('id')->values(),
                        'streams' => $classes->pluck('classGroup.stream')->merge($programBookings->pluck('classGroup.stream'))->filter()->unique()->mapWithKeys(fn ($stream) => isset(\App\Models\ClassGroup::STREAMS[$stream]) ? [$stream => \App\Models\ClassGroup::STREAMS[$stream]] : [])->all(),
                        'teachers' => $teacherAssignments->pluck('name')->unique()->values(),
                        'teacher_assignments' => $teacherAssignments,
                        'subjects' => $programLessons->pluck('subject.name')
                            ->merge($assignedSubjects->pluck('name'))
                            ->merge($classes->flatMap(fn ($class) => $class->subjects->filter(fn ($subject) => $subject->curriculum_requirement_id && $subject->required_weekly_minutes > 0)->pluck('name')))
                            ->filter()->unique()->values(),
                        'sessions' => $classes->pluck('session')->merge($programBookings->pluck('classSession.session'))->filter()->unique()->values(),
                        'session_times' => $programBookings->map(fn ($booking) => $booking->classSession?->session.' · '.substr($booking->starts_at, 0, 5).'–'.substr($booking->ends_at, 0, 5))->unique()->values(),
                    ];
                };
                $programDetails = $programs->mapWithKeys(fn ($program) => [$program => $buildProgramDetails($program)]);
                $cardProgramDetails = $programs->mapWithKeys(function ($program) use ($programDetails, $buildProgramDetails, $classroom, $lessonsByRoom, $day, $minute, $filters, $programSessionMap) {
                    $sessions = collect(['Morning', 'Afternoon', 'Evening'])->intersect($programSessionMap[$program] ?? $programDetails[$program]['sessions'])->values();
                    if (filled($filters['class_days'] ?? null) && $programDetails[$program]['sessions']->isNotEmpty()) {
                        $sessions = $sessions->intersect($programDetails[$program]['sessions'])->values();
                    }
                    $activeLesson = ($lessonsByRoom->get($classroom->id) ?? collect())->first(fn ($lesson) => $lesson->schoolClass?->program === $program && $lesson->day === $day && TeacherManagementService::minute($lesson->starts_at) <= $minute && TeacherManagementService::minute($lesson->ends_at) > $minute);
                    $booking = $classroom->bookings->first(fn ($booking) => $booking->classGroup?->program === $program && $booking->starts_minute <= $minute && $booking->ends_minute > $minute);
                    $requestedSession = $filters['room_sessions'][$classroom->id][$program] ?? $filters['session'] ?? null;
                    $session = $sessions->contains($requestedSession) ? $requestedSession : ($activeLesson?->schoolClass?->session ?? $booking?->classSession?->session);
                    if (! $sessions->contains($session)) {
                        $session = $sessions->filter(function ($value) use ($program, $minute) {
                            $start = config('classrooms.program_session_hours.'.$program.'.'.$value.'.starts_at', config('classrooms.sessions.'.$value.'.starts_at'));
                            return $start && TeacherManagementService::minute($start) <= $minute;
                        })->last() ?? $sessions->first();
                    }
                    $details = $buildProgramDetails($program, $session);
                    $details['available_sessions'] = $sessions;
                    $details['sessions'] = collect($session ? [$session] : []);
                    return [$program => $details];
                });
                $bookings = $classroom->bookings->filter(fn ($booking) => (! $scopeProgram || $booking->classGroup?->program === $scopeProgram) && (! $scopeSession || $booking->classSession?->session === $scopeSession) && ChineseEveningPeriod::matches($booking, $period));
                $current = $bookings->first(fn (ClassroomBooking $booking) => $booking->starts_minute <= $minute && $booking->ends_minute > $minute
                );
                $next = $bookings->first(fn (ClassroomBooking $booking) => $booking->starts_minute > $minute);

                $status = match (true) {
                    $classroom->status === Classroom::STATUS_OUT_OF_SERVICE => self::STATUS_OUT_OF_SERVICE,
                    $current !== null => self::STATUS_BUSY,
                    $next !== null => self::STATUS_UPCOMING,
                    default => self::STATUS_AVAILABLE,
                };

                $roomLessonService = app(RoomLessonService::class);
                $dailyLessons = $dailyLessonsByRoom->get($classroom->id, collect());
                $activity = $roomLessonService->activity($classroom, $dailyLessons, $minute, $current);
                if ($holiday) $activity['activity'] = __('School holiday. No class');
                if ($activity['currentLesson'] && $status !== self::STATUS_OUT_OF_SERVICE) $status = self::STATUS_BUSY;
                if ($activity['nextLesson'] && $status === self::STATUS_AVAILABLE) $status = self::STATUS_UPCOMING;
                $roomLessons = $roomLessonService->lessons($classroom, $dailyLessons);
                if ($visibleStudyClasses !== null) {
                    $visibleBooking = fn ($b) => ! $b || $visibleStudyClasses->contains(fn ($c) => $c->class_group_id === $b->class_group_id && $c->session === $b->classSession?->session);
                    $visibleLesson = fn ($lesson) => $visibleStudyClasses->contains(fn ($class) => $class->timetableOwnerId() === (int) $lesson->school_class_id);
                    if ($activity['currentLesson'] && ! $visibleLesson($activity['currentLesson'])) { $activity['currentLesson'] = null; $activity['activity'] = 'Reserved for another cohort'; }
                    if ($activity['nextLesson'] && ! $visibleLesson($activity['nextLesson'])) $activity['nextLesson'] = null;
                    if (! $visibleBooking($current)) { $current = null; $activity['activity'] = 'Reserved for another cohort'; }
                    if (! $visibleBooking($next)) $next = null;
                }
                $activity['currentTeacherStatus'] = $dailyTeacherStatuses->get($activity['currentLesson']?->teacher_id);
                $activity['currentTeacherAttendance'] = $teacherAttendance->get($activity['currentLesson']?->teacher_id);
                $activity['nextTeacherAttendance'] = $teacherAttendance->get($activity['nextLesson']?->teacher_id);
                if ($activity['currentLesson'] && ! $activity['currentLesson']->isRelaxation()
                    && $activity['currentTeacherAttendance'] && ! $activity['lessonConflict']) {
                    $activity['activity'] = 'Free Period';
                }
                $activity['studyWith'] = $activeStudies->first(fn ($study) => $study->source_classroom_id === $classroom->id
                    && $study->source_schedule_id === $activity['currentLesson']?->id);
                $activity['combinedStudies'] = $activeStudies->filter(fn ($study) => $study->target_classroom_id === $classroom->id
                    && $study->target_schedule_id === $activity['currentLesson']?->id)->values();
                if ($activity['studyWith']) $activity['activity'] = 'Studying with another class';
                // Room membership comes from the full weekly timetable, even on non-teaching days.
                $assignedLessons = $lessonsByRoom->get($classroom->id) ?? collect();
                $assignedBookings = $weeklyBookings->get($classroom->id) ?? collect();
                $weekendTeacherStatuses = $dailyTeacherStatuses->only($assignedLessons->where('day', $day)->pluck('teacher_id')->filter()->all());
                return compact('classroom', 'status', 'current', 'next', 'roomLessons', 'programs', 'programDetails', 'cardProgramDetails', 'assignedLessons', 'assignedBookings', 'holiday', 'weekendTeacherStatuses') + $activity;
            })
            ->filter(fn (array $entry) => $this->matchesFilters($entry, $filters))
            ->values();
    }

    /**
     * Convenience wrapper for forms that collect date and time separately.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array{classroom: Classroom, status: string, current: ?ClassroomBooking, next: ?ClassroomBooking}>
     */
    public function forDateAndTime(string $date, string $time, array $filters = []): Collection
    {
        return $this->forMoment("{$date} {$time}", $filters);
    }

    /**
     * @param  Collection<int, array{classroom: Classroom, status: string, current: ?ClassroomBooking, next: ?ClassroomBooking}>  $rooms
     * @return array{total: int, busy: int, available: int, upcoming: int, out_of_service: int}
     */
    public function summary(Collection $rooms): array
    {
        return [
            'total' => $rooms->count(),
            'busy' => $rooms->where('status', self::STATUS_BUSY)->count(),
            'available' => $rooms->where('status', self::STATUS_AVAILABLE)->count(),
            'upcoming' => $rooms->where('status', self::STATUS_UPCOMING)->count(),
            'out_of_service' => $rooms->where('status', self::STATUS_OUT_OF_SERVICE)->count(),
        ];
    }

    /** @param array{classroom: Classroom, status: string, current: ?ClassroomBooking, next: ?ClassroomBooking} $entry */
    private function matchesFilters(array $entry, array $filters): bool
    {
        /** @var Classroom $classroom */
        $classroom = $entry['classroom'];

        if (filled($filters['class_days'] ?? null) && $entry['assignedLessons']->isEmpty() && $entry['assignedBookings']->isEmpty()) {
            return false;
        }

        if (filled($filters['building'] ?? null) && $classroom->building !== $filters['building']) {
            return false;
        }

        if (filled($filters['status'] ?? null) && $entry['status'] !== $filters['status']) {
            return false;
        }

        $roomSearch = $filters['room'] ?? $filters['room_name'] ?? $filters['search'] ?? null;
        if (filled($roomSearch)) {
            $needle = mb_strtolower(trim((string) $roomSearch));
            if (! str_contains(mb_strtolower($classroom->room_number.' '.$classroom->name), $needle)) {
                return false;
            }
        }

        if (filled($filters['minimum_capacity'] ?? null) && $classroom->capacity < (int) $filters['minimum_capacity']) {
            return false;
        }

        $bookingFilters = array_filter([
            'program' => $filters['program'] ?? null,
            'grade' => $filters['grade'] ?? null,
            'session' => $filters['session'] ?? null,
        ], fn ($value) => filled($value));

        if ($bookingFilters === []) {
            return true;
        }

        $matchesLesson = $entry['assignedLessons']->contains(function (Schedule $lesson) use ($bookingFilters) {
            $class = $lesson->schoolClass;
            if (! $class) return false;
            if (isset($bookingFilters['program']) && $class->program !== $bookingFilters['program']) return false;
            if (isset($bookingFilters['grade']) && (int) $class->classGroup?->grade !== (int) $bookingFilters['grade']) return false;
            if (isset($bookingFilters['session']) && $class->session !== $bookingFilters['session']) return false;
            return true;
        });

        return $matchesLesson || $entry['assignedBookings']->contains(function (ClassroomBooking $booking) use ($bookingFilters) {
            if (isset($bookingFilters['program']) && $booking->classGroup?->program !== $bookingFilters['program']) {
                return false;
            }
            if (isset($bookingFilters['grade']) && (int) $booking->classGroup?->grade !== (int) $bookingFilters['grade']) {
                return false;
            }
            if (isset($bookingFilters['session']) && $booking->classSession?->session !== $bookingFilters['session']) {
                return false;
            }

            return true;
        });
    }
}
