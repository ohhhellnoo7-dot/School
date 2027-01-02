<?php

namespace App\Http\Controllers;

use App\Services\SchoolHolidayClosure;
use App\Models\ClassGroup;
use App\Models\ClassSession;
use App\Models\Classroom;
use App\Models\ClassroomBooking;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\AcademicYear;
use App\Services\AutomaticClassroomAssignmentService;
use App\Services\ClassroomAvailabilityService;
use App\Services\ClassroomBookingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ClassroomController extends Controller
{
    private const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    private const SESSIONS = ['Morning', 'Afternoon', 'Evening'];

    public function index(Request $request, ClassroomAvailabilityService $availabilityService): View
    {
        if ($this->isFamilyClassroomView($request)) {
            return view('school.classrooms.parent', $this->familyRooms($request->user(), $availabilityService));
        }
        $payload = $this->availabilityPayload($request, $availabilityService);
        $roomCountsByBuilding = $this->visibleClassrooms($request->user())
            ->selectRaw('building, COUNT(*) AS room_count')
            ->groupBy('building')
            ->pluck('room_count', 'building');

        return view('school.classrooms.index', $payload + [
            'roomNames' => $this->visibleClassrooms($request->user())
                ->orderBy('room_number')
                ->pluck('name', 'room_number'),
            'buildings' => \App\Models\Building::orderBy('name')->get(),
            'roomCountsByBuilding' => $roomCountsByBuilding,
            'programs' => \App\Models\Program::names(),
            'academicYears' => \App\Models\Schedule::whereIn('classroom_id', $this->visibleClassrooms($request->user())->select('classrooms.id'))
                ->whereNotNull('academic_year')->distinct()->orderByDesc('academic_year')->pluck('academic_year'),
        ]);
    }

    public function homeroom(Request $request, \App\Services\TeachingAttendance $teachingAttendance): View|\Illuminate\Http\Response
    {
        $filters = $request->validate([
            'session' => ['nullable', 'integer', 'min:1', 'prohibits:teaching_class'],
            'teaching_class' => ['nullable', 'integer', 'min:1'],
        ]);
        $homerooms = ClassGroup::currentHomeroomsFor($request->user())
            ->with('sessions')->orderBy('grade')->orderBy('section')->orderBy('name')->get();
        $referenceLessons = $teachingAttendance->classroomReferenceLessons($request->user());
        $englishClasses = $teachingAttendance->englishClassroomOptions($request->user(), $referenceLessons)
            ->orderBy('session')->orderBy('name')->orderBy('section')->get();

        $selectedSession = null;
        $selectedTeachingClass = null;
        $sessionClasses = null;
        $students = collect();
        $viewableProfiles = collect();
        $roomNumbers = collect();
        if (isset($filters['session'])) {
            $selectedSession = $homerooms->flatMap->sessions->firstWhere('id', (int) $filters['session']);
            abort_unless($selectedSession, 404);
            $roomNumbers = Classroom::whereIn('id', $selectedSession->bookings()->select('classroom_id'))
                ->orderBy('room_number')->pluck('room_number');

            $sessionClasses = SchoolClass::where('class_group_id', $selectedSession->class_group_id)
                ->where('session', $selectedSession->session)->select('school_classes.id');
        } elseif (isset($filters['teaching_class'])) {
            $selectedTeachingClass = $englishClasses->find($filters['teaching_class']);
            abort_unless($selectedTeachingClass, 404);
            $sessionClasses = [$selectedTeachingClass->id];
            $timetableIds = [$selectedTeachingClass->id, $selectedTeachingClass->timetableOwnerId()];
            $roomNumbers = \App\Models\Schedule::forTeachingTimetable($request->user())
                ->forAcademicYear(\App\Support\AcademicYear::current())
                ->whereIn('school_class_id', $timetableIds)
                ->whereNotNull('subject_id')->with('classroom:id,room_number')->get()
                ->concat($referenceLessons->whereIn('school_class_id', $timetableIds))
                ->map(fn ($lesson) => $lesson->classroom?->room_number ?: $lesson->room)
                ->filter()->unique()->sort()->values();
        }
        if ($sessionClasses !== null) {
            $students = Student::enrolledIn($sessionClasses)->where('status', 'active')
                ->with('user:id,role,gender,profile_photo_path')->orderBy('name')->orderBy('id')
                ->get(['id', 'name', 'gender', 'student_number', 'photo', 'user_id', 'parent_id']);
            $teacher = $request->user();
            $viewableProfiles = Student::whereKey($students->modelKeys())
                ->where(fn ($query) => $query->visibleTo($teacher)->orWhere('parent_id', $teacher->id))
                ->pluck('id')->flip();
        }

        $view = view('school.classrooms.homeroom', compact('homerooms', 'englishClasses', 'selectedSession', 'selectedTeachingClass', 'students', 'viewableProfiles', 'roomNumbers'));

        if ($request->ajax()) {
            return response($view->fragment('homeroom-content'))->header('Cache-Control', 'private, no-store');
        }

        return $view;
    }

    public function updateHolidayClosure(Request $request, SchoolHolidayClosure $closure): RedirectResponse
    {
        $request->validate(['enabled' => 'required|boolean']);
        $enabled = $request->boolean('enabled');
        $closure->setEnabled($enabled);

        return back()->with('success', $enabled ? __('Khmer holiday closures enabled.') : __('Khmer holiday closures disabled.'));
    }

    public function data(Request $request, ClassroomAvailabilityService $availabilityService): JsonResponse
    {
        if ($this->isFamilyClassroomView($request)) {
            $payload = $this->familyRooms($request->user(), $availabilityService);

            return response()->json(['html' => view('school.classrooms._parent-rooms', $payload)->render()])
                ->header('Cache-Control', 'private, no-store');
        }
        $payload = $this->availabilityPayload($request, $availabilityService);

        return response()->json([
            'html' => view('school.classrooms._availability-results', $payload)->render(),
            'refreshed_at' => now()->timezone(config('app.timezone'))->toIso8601String(),
            'label' => $payload['moment']->format('D, M j, Y · H:i'),
        ]);
    }

    private function isFamilyClassroomView(Request $request): bool
    {
        return $request->user()->role === 'parent'
            || ($request->user()->role === 'teacher' && $request->boolean('my_children'));
    }

    private function familyRooms(User $guardian, ClassroomAvailabilityService $availabilityService): array
    {
        $children = $guardian->children()->with(['studyClasses' => fn ($classes) => $classes
            ->withCount(['students as enrolled_count' => fn ($students) => $students->where('students.status', 'active')])])
            ->orderBy('name')->get();
        if ($children->isEmpty()) {
            return ['cards' => collect()];
        }

        $moment = CarbonImmutable::now(config('classrooms.timezone'));
        $availability = $availabilityService->forMoment($moment);
        $cards = $children->flatMap(fn ($child) => $child->studyClasses->flatMap(function ($class) use ($child, $availability) {
            return $availability->filter(fn ($room) => collect(data_get($room, "programDetails.{$class->program}.class_ids", []))
                ->contains($class->id))->map(fn ($room) => ['child' => $child, 'class' => $class, 'room' => $room]);
        }));

        return compact('cards');
    }

    public function show(Request $request, Classroom $classroom, ClassroomAvailabilityService $availabilityService): View
    {
        abort_unless($this->visibleClassrooms($request->user())->whereKey($classroom)->exists(), 403);

        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'time' => ['nullable', 'date_format:H:i'],
            'academic_year'=>['nullable','regex:/^\d{4}-\d{4}$/'],
            'program' => ['nullable', Rule::in(\App\Models\Program::names())],
            'session' => ['nullable', Rule::in(self::SESSIONS)],
            'evening_period' => ['nullable', 'integer', 'exists:evening_study_periods,id'],
            'attendance_month' => ['nullable', 'date_format:Y-m'],
            'attendance_date' => ['nullable', 'date_format:Y-m-d'],
            'class_days' => ['nullable', Rule::in(['weekday', 'weekend'])],
        ]);
        $moment = $this->moment($filters);
        if ($request->boolean('live')) $moment = CarbonImmutable::now(config('app.timezone'));
        $academicYear = $filters['academic_year'] ?? AcademicYear::forDate($moment);
        $classDays = $filters['class_days'] ?? null;
        $detailDays = $classDays === 'weekend' ? \App\Services\TeacherManagementService::WEEKEND_DAYS : self::DAYS;
        $snapshot = collect($availabilityService->forMoment($moment, ['search' => $classroom->room_number, 'academic_year' => $academicYear, 'detail_days' => $classDays]))
            ->first(fn ($entry) => (int) data_get($entry, 'classroom.id') === (int) $classroom->id);

        $programOptions = collect(data_get($snapshot, 'programDetails', []))->keys();
        $selectedProgram = $programOptions->contains($filters['program'] ?? null)
            ? $filters['program'] : $programOptions->first();
        $sessionOptions = match ($selectedProgram) {
            'Chinese' => ['Evening'],
            'Khmer' => ['Morning', 'Afternoon'],
            default => self::SESSIONS,
        };
        $selectedSession = in_array($filters['session'] ?? null, $sessionOptions, true)
            ? $filters['session'] : $sessionOptions[0];
        $eveningPeriods = $selectedSession === 'Evening' ? \App\Models\EveningStudyPeriod::options($selectedProgram) : [];
        if (isset($filters['evening_period']) && ! isset($eveningPeriods[$filters['evening_period']])) throw ValidationException::withMessages(['evening_period' => 'Choose an evening period for this program.']);
        $defaultEveningPeriod = $classDays === 'weekend' || ($classDays === null && $moment->isWeekend()) ? null : array_key_first($eveningPeriods);
        $selectedEveningPeriod = isset($filters['evening_period']) ? (int) $filters['evening_period'] : $defaultEveningPeriod;
        $eveningPeriod = $eveningPeriods[$selectedEveningPeriod] ?? null;
        $snapshot = $availabilityService->forMoment($moment, [
            'search' => $classroom->room_number, 'academic_year' => $academicYear,
            'detail_program' => $selectedProgram, 'detail_session' => $selectedSession,
            'detail_evening_period' => $selectedEveningPeriod,
            'detail_days' => $classDays,
        ])->first(fn ($entry) => (int) $entry['classroom']->id === (int) $classroom->id);

        $classroom->load(['bookings' => fn ($query) => $query
            ->with(['classGroup.teacher:id,name', 'classSession', 'teacher:id,name'])
            ->orderByRaw("CASE day_of_week WHEN 'Monday' THEN 1 WHEN 'Tuesday' THEN 2 WHEN 'Wednesday' THEN 3 WHEN 'Thursday' THEN 4 WHEN 'Friday' THEN 5 ELSE 6 END")
            ->orderBy('starts_at')]);

        $visibleCohorts = in_array($request->user()->role, ['student', 'parent'], true)
            ? \App\Models\SchoolClass::whereIn('id', \App\Models\SchoolClass::enrolledFor($request->user())->select('school_classes.id'))->get() : null;
        if ($visibleCohorts !== null) $classroom->setRelation('bookings', $classroom->bookings->filter(fn ($b) => $visibleCohorts->contains(fn ($c) => $c->class_group_id === $b->class_group_id && $c->session === $b->classSession?->session)));

        $classroom->setRelation('bookings', $classroom->bookings->filter(fn ($booking) =>
            $booking->classGroup?->program === $selectedProgram && $booking->classSession?->session === $selectedSession
            && ($classDays === null || in_array($booking->day_of_week, $detailDays, true))
            && \App\Services\ChineseEveningPeriod::matches($booking, $eveningPeriod)));

        $weekly = collect(self::SESSIONS)->mapWithKeys(function (string $session) use ($classroom, $detailDays) {
            return [$session => collect($detailDays)->mapWithKeys(fn (string $day) => [
                $day => $classroom->bookings->filter(fn (ClassroomBooking $booking) => $booking->day_of_week === $day && $booking->classSession?->session === $session),
            ])];
        });

        $lessons = app(\App\Services\RoomLessonService::class)->lessons($classroom, \App\Models\Schedule::with(['schoolClass', 'subject', 'teacher'])->where(fn ($q)=>$q->where('academic_year',$academicYear)->orWhereNull('academic_year'))->when($visibleCohorts !== null, fn ($q) => $q->whereIn('school_class_id', $visibleCohorts->map->timetableOwnerId()->unique()->all()))->get());
        $lessons = $lessons->filter(fn ($lesson) => $lesson->schoolClass?->program === $selectedProgram && $lesson->schoolClass?->session === $selectedSession
            && ($classDays === null || in_array($lesson->day, $detailDays, true))
            && \App\Services\ChineseEveningPeriod::matches($lesson, $eveningPeriod));
        $roomClassIds = collect(data_get($snapshot, 'programDetails', []))->flatMap(fn ($details) => $details['enrolled_class_ids'] ?? [])->unique()->values();
        $roomStudents = \App\Models\Student::visibleTo($request->user())->where('status', 'active')
            ->enrolledIn($roomClassIds)->with(['user', 'parent',
                'studyClasses' => fn ($q) => $q->whereIn('school_classes.id', $roomClassIds),
            ])->orderBy('name')->orderBy('id')->get();
        $attendanceMonth = CarbonImmutable::createFromFormat('!Y-m', $filters['attendance_month'] ?? substr($filters['attendance_date'] ?? $moment->toDateString(), 0, 7));
        $attendanceDate = $filters['attendance_date'] ?? $attendanceMonth->setDay(min($moment->day, $attendanceMonth->daysInMonth))->toDateString();
        $attendanceClasses = \App\Models\SchoolClass::whereIn('id', $roomClassIds)->with('teacher')->get();
        $classAttendance = app(\App\Services\ClassAttendanceReportService::class)
            ->forMonth($attendanceClasses, $roomStudents, $attendanceMonth);

        return view('school.classrooms.show', [
            'attendanceMonth' => $attendanceMonth,
            'attendanceDate' => $attendanceDate,
            'attendanceHoliday' => app(SchoolHolidayClosure::class)->holiday($attendanceDate),
            'attendanceClasses' => $attendanceClasses,
            'curriculumProfiles' => $attendanceClasses->where('program','Khmer')->map(fn ($class) => app(\App\Services\KhmerCurriculumService::class)->profileFor($class))->filter()->unique('id')->values(),
            'classAttendance' => $classAttendance,
            'classroom' => $classroom,
            'snapshot' => $snapshot,
            'roomStudents' => $roomStudents,
            'moment' => $moment,
            'academicYear' => $academicYear,
            'weekly' => $weekly,
            'days' => $detailDays,
            'classDays' => $classDays,
            'sessions' => [$selectedSession],
            'programOptions' => $programOptions,
            'sessionOptions' => $sessionOptions,
            'selectedProgram' => $selectedProgram,
            'selectedSession' => $selectedSession,
            'eveningPeriods' => $eveningPeriods,
            'selectedEveningPeriod' => $selectedEveningPeriod,
            'lessons' => $lessons,
            'assignedClassGroups' => $this->assignedClassGroups($classroom)->where('program', $selectedProgram)->when($eveningPeriod, fn ($groups) => $groups->whereIn('id', $attendanceClasses->pluck('class_group_id'))),
        ]);
    }

    public function saveAttendance(Request $request, Classroom $classroom, ClassroomAvailabilityService $availabilityService): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'teacher'], true), 403);
        abort_unless($this->visibleClassrooms($request->user())->whereKey($classroom)->exists(), 403);
        $data = $request->validate([
            'school_class_id' => ['required', 'integer', 'exists:school_classes,id'],
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
            'evening_period' => ['nullable', 'integer', 'exists:evening_study_periods,id'],
            'statuses' => ['required', 'array', 'max:500'],
            'statuses.*' => ['nullable', Rule::in(['present', 'absent', 'late', 'excused'])],
        ]);
        app(SchoolHolidayClosure::class)->ensureOpen($data['attendance_date']);
        $class = \App\Models\SchoolClass::findOrFail($data['school_class_id']);
        $teacherId = $request->user()->id;
        abort_unless($request->user()->role === 'administrator' || $class->teacher_id === $teacherId
            || \App\Models\Subject::where('school_class_id', $class->timetableOwnerId())->where('teacher_id', $teacherId)->exists()
            || \App\Models\Schedule::where('school_class_id', $class->timetableOwnerId())->where('teacher_id', $teacherId)->exists(), 403);
        $snapshot = $availabilityService->forMoment($data['attendance_date'], [
            'academic_year' => $data['academic_year'] ?? substr($data['attendance_date'], 0, 4).'-'.((int) substr($data['attendance_date'], 0, 4) + 1),
            'detail_program' => $class->program, 'detail_session' => $class->session,
        ])->first(fn ($entry) => $entry['classroom']->id === $classroom->id);
        abort_unless(collect(data_get($snapshot, 'programDetails.'.$class->program.'.class_ids', []))->contains($class->id), 403);
        $studentIds = \App\Models\Student::visibleTo($request->user())->where('status', 'active')->enrolledIn([$class->id])->pluck('id');
        foreach (array_keys($data['statuses']) as $id) {
            if (! ctype_digit((string) $id) || ! $studentIds->contains((int) $id)) {
                throw ValidationException::withMessages(['statuses' => 'Only enrolled students visible to your account can be marked.']);
            }
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($data, $class, $teacherId) {
            $studentIds = array_keys($data['statuses']);
            \App\Models\Student::whereKey($studentIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $excused = CarbonImmutable::parse($data['attendance_date'])->isWeekend() ? collect()
                : \App\Models\StudentExcuse::whereIn('student_id', $studentIds)->where('session', $class->session)
                    ->overlapping($data['attendance_date'], $data['attendance_date'])->pluck('student_id')->flip();
            foreach ($data['statuses'] as $studentId => $status) {
                if ($excused->has($studentId)) {
                    continue;
                }
                $key = ['school_class_id' => $class->id, 'student_id' => $studentId, 'date' => $data['attendance_date']];
                if ($status === null || $status === '') {
                    \App\Models\ClassAttendance::where($key)->delete();
                } else {
                    \App\Models\ClassAttendance::updateOrCreate($key, ['status' => $status, 'recorded_by' => $teacherId]);
                }
            }
        });

        return redirect()->route('classrooms.show', [
            'classroom' => $classroom, 'program' => $class->program, 'session' => $class->session,
            'academic_year' => $data['academic_year'] ?? null,
            'evening_period' => $data['evening_period'] ?? null,
            'attendance_month' => substr($data['attendance_date'], 0, 7), 'attendance_date' => $data['attendance_date'],
        ])->with('success', 'Class attendance saved.');
    }

    public function matchingClass(Request $request, Classroom $classroom, ClassroomAvailabilityService $availabilityService): View
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'teacher'], true), 403);
        abort_unless($this->visibleClassrooms($request->user())->whereKey($classroom)->exists(), 403);
        $filters = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
            'match_mode' => ['nullable', 'in:standard,any-level'],
        ]);
        $moment = $request->boolean('live') ? CarbonImmutable::now(config('app.timezone')) : $this->moment($filters);
        $entries = $availabilityService->forMoment($moment, array_filter(['academic_year' => $filters['academic_year'] ?? null]));
        $source = $entries->first(fn ($entry) => $entry['classroom']->id === $classroom->id);
        abort_unless($source, 404);
        $anyLevel = ($filters['match_mode'] ?? 'standard') === 'any-level';
        $matches = app(\App\Services\MatchingClassService::class)->find($source, $entries, $anyLevel);
        return view('school.classrooms.matching-class', compact('classroom', 'moment', 'source', 'matches', 'anyLevel'));
    }

    public function studyWith(Request $request, Classroom $classroom, ClassroomAvailabilityService $availabilityService): RedirectResponse
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'teacher'], true), 403);
        abort_unless($this->visibleClassrooms($request->user())->whereKey($classroom)->exists(), 403);
        $filters = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'time' => ['required', 'date_format:H:i'],
            'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
            'match_mode' => ['nullable', 'in:standard,any-level'],
            'source_schedule_id' => ['required', 'integer'],
            'target_classroom_id' => ['required', 'integer', 'different:classroom'],
            'target_schedule_id' => ['required', 'integer'],
        ]);
        $moment = $request->boolean('live') ? CarbonImmutable::now(config('app.timezone')) : $this->moment($filters);
        app(SchoolHolidayClosure::class)->ensureOpen($moment);
        $filters['date'] = $moment->toDateString();
        $filters['time'] = $moment->format('H:i');
        $study = \Illuminate\Support\Facades\DB::transaction(function () use ($classroom, $filters, $moment, $request, $availabilityService) {
            // Serialize choices involving either room, including simultaneous reciprocal requests.
            Classroom::whereIn('id', [$classroom->id, $filters['target_classroom_id']])->orderBy('id')->lockForUpdate()->get();
            \App\Models\Schedule::whereIn('id', [$filters['source_schedule_id'], $filters['target_schedule_id']])->orderBy('id')->lockForUpdate()->get();
            $entries = $availabilityService->forMoment($moment, array_filter(['academic_year' => $filters['academic_year'] ?? null]));
            $source = $entries->first(fn ($entry) => $entry['classroom']->id === $classroom->id);
            $lesson = $source['currentLesson'] ?? null;
            if (! $lesson || $lesson->id !== (int) $filters['source_schedule_id']) {
                throw ValidationException::withMessages(['match' => 'The source lesson has changed. Find matching classes again.']);
            }
            $existing = \App\Models\TemporaryClassStudy::where('source_schedule_id', $lesson->id)->whereDate('date', $filters['date'])->first();
            if ($existing) {
                if ($existing->target_schedule_id === (int) $filters['target_schedule_id']) return $existing;
                throw ValidationException::withMessages(['match' => 'This class already has a study arrangement for this lesson.']);
            }
            $match = app(\App\Services\MatchingClassService::class)->find($source, $entries, ($filters['match_mode'] ?? 'standard') === 'any-level')
                ->first(fn ($entry) => $entry['classroom']->id === (int) $filters['target_classroom_id']
                    && $entry['currentLesson']->id === (int) $filters['target_schedule_id']);
            if (! $match) {
                throw ValidationException::withMessages(['match' => 'This class is no longer a matching option. Find matching classes again.']);
            }
            $receiving = $match['currentLesson'];
            $overlap = \App\Models\TemporaryClassStudy::whereDate('date', $filters['date'])
                ->where('starts_at', '<', substr($lesson->ends_at, 0, 8))
                ->where('ends_at', '>', $moment->format('H:i:s'))
                ->where(fn ($q) => $q->whereIn('source_classroom_id', [$classroom->id, $match['classroom']->id])
                    ->orWhere('target_classroom_id', $classroom->id))->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['match' => 'A class already has an overlapping study arrangement. Refresh the matching list.']);
            }
            $label = fn ($class) => trim(preg_replace('/^Grade\s*/i', '', $class->name).' '.$class->section);
            return \App\Models\TemporaryClassStudy::create([
                'source_schedule_id' => $lesson->id, 'target_schedule_id' => $receiving->id,
                'source_classroom_id' => $classroom->id, 'target_classroom_id' => $match['classroom']->id,
                'created_by' => $request->user()->id, 'date' => $filters['date'],
                'starts_at' => $moment->format('H:i:s'), 'ends_at' => $lesson->ends_at,
                'source_class' => $label($lesson->schoolClass), 'target_class' => $label($receiving->schoolClass),
                'subject' => $lesson->subject->name, 'teacher_name' => $receiving->teacher->name,
                'covering_teacher_id' => $receiving->teacher->id,
                'coverage_cents' => \App\Services\CombinedClassPay::PER_LESSON_CENTS,
                'source_room' => $classroom->room_number, 'target_room' => $match['classroom']->room_number,
            ]);
        });
        return redirect()->route('classrooms.index', array_filter([
            'date' => $request->boolean('live') ? null : $filters['date'],
            'time' => $request->boolean('live') ? null : $filters['time'],
            'live' => $request->boolean('live') ? 1 : null, 'academic_year' => $filters['academic_year'] ?? null,
        ]))->with('success', $study->source_class.' is studying with '.$study->target_class.' for '.$study->subject.'. Return to Room '.$study->source_room.' at '.substr($study->ends_at, 0, 5).'.');
    }

    public function lessonStatus(Request $request, Classroom $classroom, ClassroomAvailabilityService $availabilityService): JsonResponse
    {
        abort_unless($this->visibleClassrooms($request->user())->whereKey($classroom)->exists(), 403);
        $classDays = $request->validate(['class_days' => ['nullable', Rule::in(['weekday', 'weekend'])]])['class_days'] ?? null;
        $filters = $request->validate(['date' => 'nullable|date_format:Y-m-d', 'time' => 'nullable|date_format:H:i', 'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'], 'program' => ['nullable', Rule::in(\App\Models\Program::names())], 'session' => ['nullable', Rule::in(self::SESSIONS)], 'evening_period' => ['nullable', 'integer', 'exists:evening_study_periods,id']]);
        $moment = $request->boolean('live') ? CarbonImmutable::now(config('app.timezone')) : $this->moment($filters);
        $snapshot = $availabilityService->forMoment($moment, ['academic_year' => $filters['academic_year'] ?? AcademicYear::forDate($moment), 'detail_evening_period' => $filters['evening_period'] ?? null, 'detail_program' => $filters['program'] ?? null, 'detail_session' => ($filters['program'] ?? null) === 'Chinese' ? 'Evening' : ($filters['session'] ?? null), 'detail_days' => $classDays])->first(fn ($row) => $row['classroom']->id === $classroom->id);
        return response()->json(['html' => view('school.classrooms._lesson-status', compact('snapshot'))->render(), 'label' => $moment->format('D, M j, Y H:i')])->header('Cache-Control', 'no-store');
    }

    public function create(): View
    {
        return view('school.classrooms.form', [
            'classroom' => new Classroom(['capacity' => 30, 'status' => 'active']),
            ...app(\App\Services\ClassroomSetupService::class)->formData(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->filled('existing_classroom_id')) {
            $request->validate(['existing_classroom_id' => 'required|integer|exists:classrooms,id']);
            $classroom = Classroom::findOrFail($request->integer('existing_classroom_id'));
            app(\App\Services\ClassroomSetupService::class)->save([], $request, $classroom);
            return $this->savedClassroom($request, $classroom)->with('success', 'Lessons saved to room '.$classroom->room_number.'.');
        }
        $attributes = $this->validatedClassroom($request);
        $classroom = app(\App\Services\ClassroomSetupService::class)->save($attributes, $request);

        return $this->savedClassroom($request, $classroom)
            ->with('success', "Room {$classroom->room_number} was created.");
    }

    private function savedClassroom(Request $request, Classroom $classroom): RedirectResponse
    {
        if ($request->boolean('plan_enabled') && $request->input('class_days') === 'weekend') {
            return redirect()->to(route('classrooms.index', [
                'class_days' => 'weekend',
                'academic_year' => $request->input('academic_year'),
            ]).'#classroom-view');
        }

        return redirect()->route('classrooms.show', $classroom);
    }

    public function edit(Classroom $classroom): View
    {
        return view('school.classrooms.form', [
            'classroom' => $classroom,
            'assignedClassGroups' => $this->assignedClassGroups($classroom),
        ] + app(\App\Services\ClassroomSetupService::class)->formData());
    }

    private function assignedClassGroups(Classroom $classroom): \Illuminate\Database\Eloquent\Collection
    {
        return ClassGroup::query()
            ->where(fn ($query) => $query
                ->whereHas('bookings', fn ($bookings) => $bookings->where('classroom_id', $classroom->id))
                ->orWhereHas('schoolClasses.schedules', fn ($lessons) => $lessons->where('classroom_id', $classroom->id)))
            ->orderBy('program')->orderBy('grade')->get();
    }

    public function update(Request $request, Classroom $classroom): RedirectResponse
    {
        if ($request->filled('existing_classroom_id')) {
            return $this->store($request);
        }
        $attributes = $this->validatedClassroom($request, $classroom);
        app(\App\Services\ClassroomSetupService::class)->save($attributes, $request, $classroom);

        return $this->savedClassroom($request, $classroom)
            ->with('success', "Room {$classroom->room_number} was updated.");
    }

    public function destroy(Classroom $classroom): RedirectResponse
    {
        if ($classroom->bookings()->exists() || $classroom->lessons()->withoutGlobalScope('active')->exists()) {
            throw ValidationException::withMessages([
                'classroom' => 'This classroom has timetable bookings. Reassign or remove them before deleting the room.',
            ]);
        }

        $number = $classroom->room_number;
        $classroom->delete();

        return redirect()->route('classrooms.index')->with('success', "Room {$number} was deleted.");
    }

    public function destroyPendingSession(ClassSession $classSession): RedirectResponse
    {
        $label = app(\App\Services\TeacherManagementService::class)->locked(function () use ($classSession) {
            $session = ClassSession::lockForUpdate()->findOrFail($classSession->id);
            $group = $session->classGroup;
            $cohorts = \App\Models\SchoolClass::withoutGlobalScope('unmerged')
                ->where('class_group_id', $group->id)->where('session', $session->session);
            if ($group->status !== 'active' || $group->teacher_id || $session->bookings()->exists()
                || $cohorts->where(fn ($classes) => $classes->whereNotNull('teacher_id')->orWhereHas('students')
                    ->orWhereHas('schedules', fn ($lessons) => $lessons->withoutGlobalScope('active')))->exists()) {
                throw ValidationException::withMessages([
                    'class_session' => __('This session has linked students, teachers, lessons, or bookings and cannot be deleted here.'),
                ]);
            }

            $session->delete();

            return $group->display_name.' · '.$session->session;
        });

        return back()->with('success', __(':session was deleted.', ['session' => $label]))->with('showAwaitingSetup', true);
    }

    public function bookingCreate(Request $request): View
    {
        $booking = new ClassroomBooking([
            'class_group_id' => $request->integer('class_group_id') ?: null,
            'classroom_id' => $request->integer('classroom_id') ?: null,
            'day_of_week' => 'Monday',
        ]);

        return view('school.classrooms.booking-form', $this->bookingFormData($booking));
    }

    public function bookingStore(Request $request, ClassroomBookingService $bookingService): RedirectResponse
    {
        $booking = $bookingService->create($this->validatedBooking($request));

        return redirect()->route('classrooms.show', $booking->classroom_id)
            ->with('success', 'The classroom booking was created without scheduling conflicts.');
    }

    public function bookingEdit(ClassroomBooking $classroomBooking): View
    {
        $classroomBooking->load(['classGroup', 'classSession', 'classroom', 'teacher']);

        return view('school.classrooms.booking-form', $this->bookingFormData($classroomBooking));
    }

    public function bookingUpdate(Request $request, ClassroomBooking $classroomBooking, ClassroomBookingService $bookingService): RedirectResponse
    {
        $booking = $bookingService->update($classroomBooking, $this->validatedBooking($request));

        return redirect()->route('classrooms.show', $booking->classroom_id)
            ->with('success', 'The classroom booking was updated without scheduling conflicts.');
    }

    public function bookingDestroy(ClassroomBooking $classroomBooking, ClassroomBookingService $bookingService): RedirectResponse
    {
        $classroomId = $classroomBooking->classroom_id;
        $bookingService->cancel($classroomBooking);

        return redirect()->route('classrooms.show', $classroomId)
            ->with('success', 'The classroom booking was removed.');
    }

    public function autoAssign(AutomaticClassroomAssignmentService $assignmentService): RedirectResponse
    {
        $result = $assignmentService->assignAll();
        $assigned = data_get($result, 'assigned', is_countable($result) ? count($result) : 0);
        $unassigned = data_get($result, 'unassigned', 0);
        $message = "Automatic assignment created {$assigned} classroom ".str('booking')->plural($assigned).'.';

        if ($unassigned) {
            $message .= " {$unassigned} session(s) could not be assigned because no conflict-free room had enough capacity.";
        }

        return redirect()->route('classrooms.index')->with('success', $message);
    }

    /** @return array<string, mixed> */
    private function availabilityPayload(Request $request, ClassroomAvailabilityService $availabilityService): array
    {
        $filters = $request->validate([
            'program' => ['nullable', Rule::in(\App\Models\Program::names())],
            'grade' => ['nullable', 'integer', 'between:1,12'],
            'session' => ['nullable', Rule::in(self::SESSIONS)],
            'room_sessions' => ['sometimes', 'array', 'max:500'],
            'room_sessions.*' => ['array', 'max:20'],
            'room_sessions.*.*' => ['string', Rule::in(self::SESSIONS)],
            'status' => ['nullable', Rule::in(['available', 'busy', 'upcoming', 'out_of_service'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'time' => ['nullable', 'date_format:H:i'],
            'room' => ['nullable', 'string', 'max:100'],
            'class_days' => ['nullable', Rule::in(['weekday', 'weekend'])],
            'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
            'building' => ['nullable', Rule::exists('buildings', 'code')],
        ]);
        if (($filters['class_days'] ?? null) === 'weekend') {
            unset($filters['room']);
        }
        $moment = $this->moment($filters);
        $allowedRoomIds = $this->visibleClassrooms($request->user())->pluck('id')->map(fn ($id) => (int) $id);
        if ($request->boolean('live')) $moment = CarbonImmutable::now(config('app.timezone'));
        $serviceFilters = $filters;
        $academicYear = $filters['academic_year'] ?? AcademicYear::forDate($moment);
        if (($filters['class_days'] ?? null) === 'weekend' && empty($filters['academic_year'])) {
            $weekendLessons = \App\Models\Schedule::whereIn('classroom_id', $allowedRoomIds)
                ->whereIn('day', \App\Services\TeacherManagementService::WEEKEND_DAYS);
            if (!(clone $weekendLessons)->forAcademicYear($academicYear)->exists()) {
                $academicYear = $weekendLessons->max('academic_year') ?? $academicYear;
            }
        }
        $serviceFilters['academic_year'] = $academicYear;
        $serviceFilters['search'] = $filters['room'] ?? null;
        $serviceFilters['refresh_teacher_attendance'] = false;
        $availability = collect($availabilityService->forMoment($moment, $serviceFilters))
            ->filter(fn ($entry) => $allowedRoomIds->contains((int) data_get($entry, 'classroom.id')))
            ->values();
        $stats = $availabilityService->summary($availability);

        $awaitingSetup = collect();
        if ($request->user()->role === 'administrator') {
            $year = $academicYear;
            $selectedDays = match ($filters['class_days'] ?? null) {
                'weekday' => \App\Services\TeacherManagementService::DAYS,
                'weekend' => \App\Services\TeacherManagementService::WEEKEND_DAYS,
                default => null,
            };
            $awaitingSetup = ClassSession::with([
                'bookings' => fn ($q) => $q->when($selectedDays !== null, fn ($bookings) => $bookings->whereIn('day_of_week', $selectedDays))->with('classroom'),
                'classGroup.teacher',
                'classGroup.schoolClasses.schedules' => fn ($q) => $q->forAcademicYear($year)
                    ->when($selectedDays !== null, fn ($lessons) => $lessons->whereIn('day', $selectedDays)),
                'classGroup.schoolClasses.schedules.classroom',
            ])->whereHas('classGroup', function ($q) use ($filters, $year, $selectedDays) {
                $q->where('status', 'active')
                    ->when($filters['class_days'] ?? null, fn ($groups, $days) => $groups->where(fn ($schedule) =>
                        $schedule->where('class_days', $days)->when($days === 'weekday',
                            fn ($legacy) => $legacy->orWhereNull('class_days'),
                            fn ($legacy) => $legacy->orWhereHas('schoolClasses.schedules', fn ($lessons) =>
                                $lessons->forAcademicYear($year)->whereIn('day', $selectedDays)->whereNull('classroom_id')))))
                    ->when($filters['program'] ?? null, fn ($q, $program) => $q->where('program', $program))
                    ->when($filters['grade'] ?? null, fn ($q, $grade) => $q->where('grade', $grade));
            })->when($filters['session'] ?? null, fn ($q, $session) => $q->where('session', $session))
                ->orderBy('class_group_id')->orderBy('starts_at')->get()
                ->filter(function ($session) use ($filters) {
                    $lessons = $session->classGroup->schoolClasses->where('session', $session->session)->flatMap->schedules;
                    if (($filters['class_days'] ?? null) === 'weekend' && $session->classGroup->class_days !== 'weekend') {
                        return $lessons->contains(fn ($lesson) => ! $lesson->classroom);
                    }
                    return $lessons->isEmpty() || ($session->bookings->isEmpty() && $lessons->contains(fn ($lesson) => ! $lesson->classroom));
                })
                ->values();
        }

        $closure = app(SchoolHolidayClosure::class);
        $holiday = $closure->holiday($moment);
        $holidayClosuresEnabled = $request->user()->role === 'administrator' && $closure->enabled();

        return compact('availability', 'stats', 'filters', 'moment', 'academicYear', 'awaitingSetup', 'holiday', 'holidayClosuresEnabled');
    }

    /** @param array<string, mixed> $filters */
    private function moment(array $filters): CarbonImmutable
    {
        $now = CarbonImmutable::now(config('app.timezone'));
        $date = $filters['date'] ?? $now->format('Y-m-d');
        $time = $filters['time'] ?? $now->format('H:i');

        return CarbonImmutable::createFromFormat('!Y-m-d H:i', "{$date} {$time}", config('app.timezone'));
    }

    /** @return array<string, mixed> */
    private function validatedClassroom(Request $request, ?Classroom $classroom = null): array
    {
        $attributes = $request->validate([
            'room_number' => [
                'required', 'string', 'max:30',
                Rule::unique('classrooms', 'room_number')->ignore($classroom),
            ],
            'name' => ['required', 'string', 'max:100'],
            'building' => ['required', 'string', Rule::in(\App\Models\Building::pluck('code')->push('__new')->all())],
            'new_building_name' => ['exclude_unless:building,__new', 'required', 'string', 'max:100', Rule::unique('buildings', 'name')],
            'capacity' => ['required', 'integer', 'between:1,500'],
            'status' => ['required', Rule::in(['active', 'out_of_service'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $attributes['room_number'] = strtoupper(trim($attributes['room_number']));
        $attributes['name'] = trim($attributes['name']);

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function validatedBooking(Request $request): array
    {
        $attributes = $request->validate([
            'class_group_id' => ['required', 'integer', Rule::exists('class_groups', 'id')],
            'class_session_id' => ['required', 'integer', Rule::exists('class_sessions', 'id')],
            'classroom_id' => ['required', 'integer', Rule::exists('classrooms', 'id')],
            'teacher_id' => [
                'nullable', 'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('role', 'teacher')),
            ],
            'day_of_week' => ['required', Rule::in(self::DAYS)],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i', 'after:starts_at'],
        ]);

        $session = ClassSession::query()
            ->whereKey($attributes['class_session_id'])
            ->where('class_group_id', $attributes['class_group_id'])
            ->first();
        if (! $session) {
            throw ValidationException::withMessages([
                'class_session_id' => 'The selected session does not belong to that class group.',
            ]);
        }

        $attributes['teacher_id'] ??= null;

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function bookingFormData(ClassroomBooking $booking): array
    {
        return [
            'booking' => $booking,
            'classGroups' => ClassGroup::query()
                ->with(['sessions' => fn ($query) => $query->orderBy('starts_at'), 'teacher:id,name', 'schoolClasses'])
                ->where('status', 'active')
                ->orderBy('program')
                ->orderBy('grade')
                ->orderBy('section')
                ->get(),
            'classrooms' => Classroom::query()->orderBy('room_number')->get(),
            'teachers' => User::query()->where('role', 'teacher')->orderBy('name')->get(['id', 'name', 'program']),
            'days' => self::DAYS,
        ];
    }

    private function visibleClassrooms(User $user): Builder
    {
        $query = Classroom::query();

        return match ($user->role) {
            'administrator' => $query,
            'teacher' => $query->where(function ($rooms) use ($user) {
                $rooms->whereHas('lessons', fn ($q) => $q->where('teacher_id', $user->id))
                    ->orWhereHas('lessons.subject', fn ($q) => $q->where('teacher_id', $user->id))
                    ->orWhereHas('bookings', function ($bookings) use ($user) {
                        $bookings->where('teacher_id', $user->id)
                            ->orWhere(function ($fallback) use ($user) {
                                $fallback->whereHas('classSession', fn ($session) => $session->whereNotExists(
                                    \App\Models\TeacherSessionStop::where('teacher_id', $user->id)->whereNotNull('applied_at')
                                        ->whereColumn('teacher_session_stops.session', 'class_sessions.session')->selectRaw('1')->toBase()
                                ))->where(function ($group) use ($user) {
                                    $group->whereHas('classGroup', fn ($class) => $class->where('teacher_id', $user->id))
                                        ->orWhereHas('classGroup.schoolClasses.subjects', fn ($q) => $q->where('teacher_id', $user->id)->whereHas('schedules'));
                                });
                            });
                    });
            }),
            'student' => $query->whereHas('bookings.classGroup.students', fn ($students) => $students->where('students.user_id', $user->id)),
            'parent' => $query->whereHas('bookings.classGroup.students', fn ($students) => $students->where('students.parent_id', $user->id)),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
