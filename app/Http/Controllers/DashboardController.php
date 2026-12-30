<?php

namespace App\Http\Controllers;

use App\Services\TeacherManagementService;

use App\Services\SchoolHolidayClosure;
use App\Services\TeachingAttendance;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\ClassAttendance;
use App\Models\ClassGroup;
use App\Models\Fee;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Student;
use App\Models\StudentExcuse;
use App\Models\User;
use App\Services\FamilyAnnouncementNotices;
use App\Services\ClassResetDraft;
use App\Services\EmployeeSalaryAdvances;
use App\Services\MonthlyStudentAttendance;
use App\Services\TuitionPaymentCoverage;
use App\Support\SchoolModules;
use App\Support\AttendanceSession;
use App\Support\AcademicYear;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function teachingSchedule(Request $request, TeachingAttendance $attendance, SchoolHolidayClosure $holidays)
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);
        $date = Carbon::parse($data['date']);
        abort_if($holidays->calendarHolidayKey($date), 404);

        return response()->view('school.partials.today-teaching-periods', [
            'teachingScheduleDate' => $date,
            'todayTeachingPeriods' => $attendance->periods($request->user(), $date)->get(),
            'todayTeacherExcuse' => null,
            'assignedSessionPrograms' => $attendance->dashboardAssignments($request->user(), $date),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function saveTeachingAttendance(Request $request, int $schedule, Student $student, TeachingAttendance $attendance)
    {
        $data = $request->validate([
            'attendance_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.today()->toDateString()],
            'status' => ['required', 'in:'.implode(',', TeachingAttendance::STATUSES)],
        ]);
        $date = Carbon::parse($data['attendance_date']);
        app(SchoolHolidayClosure::class)->ensureOpen($date);
        $period = $attendance->periods($request->user(), $date)->findOrFail($schedule);
        abort_unless($attendance->matchesClassDays($period, $date), 404);
        $attendance->save($request->user(), $period, $student, $data['attendance_date'], $data['status']);

        if ($request->expectsJson()) {
            return response()->noContent();
        }

        return redirect()->to(route('dashboard', [
            'class_attendance_date' => $data['attendance_date'],
            'class_attendance_period' => $period->id,
        ]).'#class-attendance-roster')->with('success', __('Class attendance saved.'));
    }

    private function teachingAttendanceData(Request $request, $today, bool $teachingHoliday): array
    {
        if ($request->user()->role !== 'teacher') {
            return ['todayTeachingPeriods' => collect(), 'todayTeacherExcuse' => null];
        }

        $attendance = app(TeachingAttendance::class);
        $filters = $request->validate([
            'class_attendance_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'class_attendance_period' => ['nullable', 'integer'],
        ]);
        $date = isset($filters['class_attendance_date']) ? Carbon::parse($filters['class_attendance_date']) : $today;
        $todayPeriods = $teachingHoliday ? collect() : $attendance->periods($request->user(), $today)->get();
        $todayTeacherExcuse = \App\Models\TeacherAttendance::excusedOn($today->toDateString())
            ->where('teacher_id', $request->user()->id)->first();
        $periods = $date->isSameDay($today) ? $todayPeriods : (
            app(SchoolHolidayClosure::class)->holiday($date) ? collect() : $attendance->periods($request->user(), $date)->get()
        );
        $periods = $periods->filter(fn (Schedule $period) => $attendance->matchesClassDays($period, $date));
        $time = now()->format('H:i:s');
        $current = $date->isSameDay($today) && ! $todayTeacherExcuse ? $periods->first(
            fn (Schedule $period) => str_pad($period->starts_at, 8, ':00') <= $time
                && $time < str_pad($period->ends_at, 8, ':00')
        ) : null;
        $period = $request->filled('class_attendance_period')
            ? $periods->firstWhere('id', $request->integer('class_attendance_period'))
            : ($current ?? ($date->isSameDay($today) ? null : $periods->first()));
        $students = $period ? $attendance->roster($period)->with('user:id,gender,profile_photo_path')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'student_number', 'gender', 'photo', 'user_id']) : collect();
        $profileIds = $students->isEmpty() ? collect() : Student::visibleTo($request->user())
            ->whereKey($students->modelKeys())->pluck('id')->flip();
        $dateString = $date->toDateString();

        return [
            'todayTeachingPeriods' => $todayPeriods,
            'todayTeacherExcuse' => $todayTeacherExcuse,
            'assignedSessionPrograms' => $attendance->dashboardAssignments($request->user(), $today),
            'classAttendanceDate' => $dateString,
            'classAttendanceDayType' => $date->isWeekend() ? 'Weekend' : 'Weekday',
            'classAttendanceDayDates' => $date->isWeekend()
                ? ['Weekday' => $today->isWeekend() ? $today->copy()->previous(Carbon::FRIDAY)->toDateString() : null, 'Weekend' => $filters['class_attendance_date'] ?? null]
                : ['Weekday' => $filters['class_attendance_date'] ?? null, 'Weekend' => $today->isWeekend() ? null : $today->copy()->previous(Carbon::SUNDAY)->toDateString()],
            'classAttendancePeriods' => $periods,
            'classAttendancePeriod' => $period,
            'classAttendanceStudents' => $students,
            'classAttendanceProfileIds' => $profileIds,
            'classAttendanceStatuses' => TeachingAttendance::STATUSES,
            'classAttendanceRecords' => $period ? $attendance->records($period, $students, $dateString) : collect(),
            'classAttendanceExcuses' => $period && ! $date->isWeekend()
                ? $attendance->excuses($period, $dateString)->whereIn('student_id', $students->modelKeys())->pluck('student_id')->flip()
                : collect(),
        ];
    }
    public function randomAttendance(Request $request)
    {
        abort_unless($request->user()->role === 'administrator', 403);
        $session = AttendanceSession::selected($request);
        app(SchoolHolidayClosure::class)->ensureOpen(today());
        $counts = DB::transaction(function () use ($session) {
            $students = AttendanceSession::studentsForDate(Student::query(), today(), $session)->pluck('id')->shuffle()->values();
            $total = $students->count();
            $present = (int) round($total * 0.7);
            $late = min($total - $present, (int) round($total * 0.15));
            $absent = min($total - $present - $late, (int) round($total * 0.1));
            $date = today()->toDateString();
            $timestamp = now();
            $rows = $students->map(fn ($id, $index) => [
                'student_id' => $id, 'date' => $date,
                'status' => $index < $present ? 'present' : ($index < $present + $late ? 'late' : ($index < $present + $late + $absent ? 'absent' : 'excused')),
                'created_at' => $timestamp, 'updated_at' => $timestamp,
            ]);
            $rows->chunk(100)->each(fn ($rows) => Attendance::upsert($rows->all(), ['student_id', 'date'], ['status', 'updated_at']));
            foreach ($rows->groupBy('status') as $status => $marks) {
                $marks->pluck('student_id')->chunk(500)->each(fn ($ids) => $this->classAttendanceForDate(today(), $session)
                    ->whereIn('student_id', $ids)->update(['status' => $status, 'recorded_by' => auth()->id()]));
            }

            $students->chunk(500)->each(fn ($ids) => StudentExcuse::where('session', StudentExcuse::RANDOM_SESSION)
                ->where('starts_on', $date)->whereIn('student_id', $ids->all())->delete());
            $reasons = collect(StudentExcuse::RANDOM_REASONS)->shuffle()->values();
            $students->slice($present + $late + $absent)->values()->map(fn ($id, $index) => [
                'student_id' => $id,
                'session' => StudentExcuse::RANDOM_SESSION,
                'starts_on' => $date,
                'ends_on' => $date,
                'reason' => $reasons[$index % $reasons->count()],
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ])->chunk(100)->each(fn ($rows) => StudentExcuse::insert($rows->all()));

            return ['present' => $present, 'late' => $late, 'absent' => $absent, 'excused' => $total - $present - $late - $absent];
        }, 3);

        return redirect()->route('dashboard', array_filter(['session' => $session]))->with('success', "Random attendance saved for today: {$counts['present']} present, {$counts['late']} late, {$counts['absent']} absent, {$counts['excused']} excused.");
    }

    public function markAllPresent(Request $request)
    {
        abort_unless($request->user()->role === 'administrator', 403);
        $session = AttendanceSession::selected($request);
        app(SchoolHolidayClosure::class)->ensureOpen(today());
        $count = DB::transaction(function () use ($session) {
            $date = today()->toDateString();
            $students = AttendanceSession::studentsForDate(Student::query(), today(), $session);
            $count = (clone $students)->count();
            Attendance::whereIn('student_id', (clone $students)->select('id'))->whereDate('date', $date)
                ->whereNotIn('status', ['present', 'late'])->update(['status' => 'present', 'updated_at' => now()]);
            $this->classAttendanceForDate(today(), $session)->whereIn('student_id', (clone $students)->select('id'))
                ->whereNotIn('status', ['present', 'late'])->update(['status' => 'present', 'recorded_by' => auth()->id()]);
            (clone $students)->whereDoesntHave('attendances', fn ($query) => $query->whereDate('date', $date))
                ->select('id')->chunkById(500, function ($students) use ($date) {
                    $now = now();
                    $rows = $students->map(fn ($student) => [
                        'student_id' => $student->id, 'date' => $date, 'status' => 'present',
                        'created_at' => $now, 'updated_at' => $now,
                    ])->all();
                    Attendance::upsert($rows, ['student_id', 'date'], ['status', 'updated_at']);
                });

            return $count;
        });

        return redirect()->route('dashboard', array_filter(['session' => $session]))->with('success', "Attendance saved for {$count} students today. Existing present and late records preserved.");
    }

    public function __invoke(Request $request)
    {
        if ($request->user()->role === 'student') {
            return app(StudentWorkspaceController::class)->show($request);
        }

        $date = $request->input('date', today()->toDateString());
        $data = $this->dashboardData($request, refreshTeacherAttendance: filled($date) && $date !== today()->toDateString());
        if ($request->user()->role === 'teacher') {
            $data['excuseChildren'] = $request->user()->children()->with(['studyClasses', 'user'])->orderBy('students.name')->get();
            $data['earlySalaryMonth'] = today()->startOfMonth()->addMonth();
            $data['earlySalaryCents'] = app(EmployeeSalaryAdvances::class)->availableEarlySalary($request->user()->id, $data['earlySalaryMonth']);
        }

        return view('school.dashboard', $data);
    }

    public function data(Request $request)
    {
        if ($request->user()->role === 'student') {
            return app(StudentWorkspaceController::class)->show($request, fragment: true);
        }

        $data = $this->dashboardData($request, refreshTeacherAttendance: ! $request->boolean('automatic'));

        return response()->json([
            'html' => view('school.partials.dashboard-content', $data)->render(),
            'charts' => $data['charts'],
            'showRevenue' => $request->user()->role === 'administrator',
            'summary' => collect($data)->only(['studentCount', 'teacherCount', 'classCount', 'subjectCount', 'presentCount', 'absentCount', 'lateCount', 'attendanceCount', 'collected', 'pending']),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function attendanceHistory(Request $request)
    {
        $validated = $request->validate([
            'week' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'attendance_scope' => 'nullable|in:students,children',
        ]);
        $weekStart = Carbon::parse($validated['week'] ?? today()->toDateString())->startOfWeek(Carbon::MONDAY);
        $teacher = $request->user();
        $hasLinkedChildren = $teacher->children()->exists();
        $attendanceScope = $hasLinkedChildren ? ($validated['attendance_scope'] ?? 'students') : 'students';
        $records = $this->attendanceMessages($teacher, $weekStart, $attendanceScope);

        return response()->view('school.attendance.weekly-history', compact('weekStart', 'records', 'attendanceScope', 'hasLinkedChildren'))
            ->header('Cache-Control', 'no-store, private');
    }

    private function attendanceMessages(User $teacher, Carbon $weekStart, string $scope): \Illuminate\Support\Collection
    {
        $weekEnd = $weekStart->copy()->addDays(4)->min(today());
        $from = $weekStart->toDateString();
        $until = $weekEnd->copy()->addDay()->toDateString();
        $students = $scope === 'children'
            ? $teacher->children()->select('students.id')
            : Student::visibleForAttendance($teacher)->select('students.id');
        $daily = Attendance::with('student:id,name')->whereIn('student_id', clone $students)
            ->where('date', '>=', $from)->where('date', '<', $until)->whereIn('status', MonthlyStudentAttendance::STATUSES)->get();
        $classRecords = ClassAttendance::with(['student:id,name', 'schoolClass.classGroup'])
            ->whereIn('student_id', $students)
            ->when($scope === 'students', fn ($records) => $records->whereIn('school_class_id', SchoolClass::scheduledForTeacher($teacher)->select('school_classes.id')))
            ->where('date', '>=', $from)->where('date', '<', $until)->whereIn('status', MonthlyStudentAttendance::STATUSES)->get();

        return $daily->toBase()->concat($classRecords)
            ->sortBy([['date', 'desc'], ['updated_at', 'desc'], ['id', 'desc']])->values();
    }

    private function dashboardData(Request $request, bool $refreshTeacherAttendance = true): array
    {
        $user = $request->user();
        $isParent = $user->role === 'parent';
        $validated = $request->validate(['date' => 'nullable|date_format:Y-m-d', 'attendance_scope' => 'nullable|in:students,children']);
        $staffChildCount = in_array($user->role, User::STAFF_ROLES, true) ? $user->children()->count() : 0;
        $paymentChildren = $user->role === 'teacher' && $staffChildCount > 0
            ? $user->children()->with('user')->where('status', 'active')->orderBy('name')->orderBy('students.id')->get()
            : collect();
        $hasLinkedChildren = $staffChildCount > 0;
        $attendanceScope = $hasLinkedChildren ? ($validated['attendance_scope'] ?? 'students') : 'students';
        $today = today();
        $teachingHoliday = $user->role === 'teacher' ? app(SchoolHolidayClosure::class)->calendarHolidayKey($today) : null;
        $teachingDayOff = $user->role === 'teacher' ? app(SchoolHolidayClosure::class)->dayOff($today) : null;
        $attendanceWeekStart = $today->copy()->startOfWeek(Carbon::MONDAY);
        $reportDate = Carbon::parse($validated['date'] ?? today()->toDateString())->startOfDay();
        $students = Student::visibleForAttendance($user);
        $dashboardChildren = $isParent ? (clone $students)->with(['schoolClass.classGroup', 'studyClasses', 'user', 'fees.adjustments'])->orderBy('name')->orderBy('id')->get() : collect();
        $familyFeeTotals = app(TuitionPaymentCoverage::class)->feeTotals($dashboardChildren);
        $familyNotices = $isParent ? app(FamilyAnnouncementNotices::class) : null;
        $noticeDate = \Carbon\CarbonImmutable::today('Asia/Phnom_Penh');
        $attendanceSession = AttendanceSession::selected($request);
        $monthlyAttendance = app(MonthlyStudentAttendance::class)->dashboard($request);
        $attendanceStudents = AttendanceSession::studentsForDate(Student::visibleForAttendance($user), $reportDate, $attendanceSession);
        $attendanceClasses = $user->role === 'teacher'
            ? SchoolClass::scheduledForTeacher($user)->with('classGroup')->orderBy('name')->orderBy('section')->orderBy('session')->get()
            : collect();
        $teacherSessions = [];
        $subjectsByProgram = [];
        $teacherPrograms = [];
        $weekendLessons = [];
        if ($user->role === 'teacher') {
            $academicYear = AcademicYear::current();
            $timetable = Schedule::forTeachingTimetable($user)->forAcademicYear($academicYear)->whereNotNull('subject_id');
            $weekend = $user->weekend_teaching ?? [];
            $teacherPrograms = collect($user->allTeachingPrograms())
                ->concat($attendanceClasses->pluck('program'))->filter()->unique()->values()->all();
            $lessons = $timetable->with(['schoolClass:id,name,section,program,session,class_group_id', 'schoolClass.classGroup:id,class_days', 'subject:id,name'])
                ->get(['day', 'starts_at', 'ends_at', 'entry_type', 'teacher_attendance_starts_on', 'school_class_id', 'subject_id']);
            $weekendLessons = $lessons->whereIn('day', TeacherManagementService::WEEKEND_DAYS)
                ->groupBy('day')->map(fn ($rows) => $rows->min(fn ($row) => $row->teacher_attendance_starts_on ?? '1900-01-01'))->all();
            foreach ([
                'Weekday' => [TeacherManagementService::DAYS, $user->teacher_session_programs ?? []],
                'Weekend' => [TeacherManagementService::WEEKEND_DAYS, $weekend['sessions'] ?? []],
            ] as $week => [$days, $assignments]) {
                $slots = $lessons->whereIn('day', $days)->map->dashboardSession()
                    ->concat(array_keys($assignments))
                    ->map(fn ($slot) => str_starts_with($slot, 'evening_') ? 'Evening' : $slot);
                if ($slots->isNotEmpty() || ($week === 'Weekend' && !empty($weekend['program']))) {
                    $teacherSessions[$week] = array_values(array_intersect(['Morning', 'Afternoon', 'Evening'], $slots->all()));
                }
            }
            $normalizeSubjectName = function ($name, $program = null) {
                $normalized = trim(preg_replace('/[\p{Z}\s]+/u', ' ',
                    preg_replace('/\s*[,\/]\s*/u', '/', preg_replace('/[\x{200B}\x{FEFF}]/u', '', trim($name)))));
                if ($program === 'English') $normalized = trim(preg_replace('/^English\s+/i', '', $normalized));
                return $program === 'English' && in_array(mb_strtolower($normalized), ['listening', 'reading'], true)
                    ? 'Listening/Reading'
                    : $normalized;
            };
            $uniqueSubjectNames = fn ($names, $program = null) => $names
                ->map(fn ($name) => $normalizeSubjectName($name, $program))->filter()
                ->unique(fn ($name) => mb_strtolower($name))->sort()->values();
            $subjectHours = [];
            $classResetDraft = app(ClassResetDraft::class);
            $ownerIds = $lessons->pluck('school_class_id')->filter()->unique();
            $allClassLessons = Schedule::forAcademicYear($academicYear)->whereIn('school_class_id', $ownerIds)->whereNotNull('subject_id')
                ->get(['day', 'starts_at', 'ends_at', 'entry_type', 'school_class_id', 'subject_id', 'teacher_id'])->groupBy('school_class_id');
            $subjectsByOwner = Subject::whereIn('school_class_id', $ownerIds)
                ->get(['id', 'school_class_id', 'name', 'teacher_id', 'required_weekly_minutes', 'schedule_targets'])->groupBy('school_class_id');
            foreach ($lessons->groupBy('school_class_id') as $ownerId => $teacherClassLessons) {
                $class = $teacherClassLessons->first()->schoolClass;
                if (!$class) continue;
                $classLessons = $allClassLessons->get((int) $ownerId, collect());
                $classSubjects = $subjectsByOwner->get((int) $ownerId, collect());
                $weekdayLessons = $classLessons->whereIn('day', TeacherManagementService::DAYS);
                $weekendLessons = $classLessons->whereIn('day', TeacherManagementService::WEEKEND_DAYS);
                $classWeek = $class->classGroup?->class_days;
                $weeks = $classWeek ? [$classWeek] : array_values(array_filter([
                    $weekdayLessons->isNotEmpty() ? 'weekday' : null,
                    $weekendLessons->isNotEmpty() ? 'weekend' : null,
                ]));
                foreach ($weeks as $week) {
                    $matchingLessons = $week === 'weekend' ? $weekendLessons : $weekdayLessons;
                    $minutes = $classResetDraft->minutesBySubject($matchingLessons);
                    $weekendTargets = $classResetDraft->usesWeekendTargets($class, $matchingLessons->pluck('day'), $week);
                    $weeklyNames = $classSubjects->filter(function ($subject) use ($matchingLessons, $user) {
                            $subjectLessons = $matchingLessons->where('subject_id', $subject->id);
                            return $subjectLessons->isNotEmpty()
                                ? $subjectLessons->contains(fn ($lesson) => (int) $lesson->teacher_id === (int) $user->id)
                                : (int) $subject->teacher_id === (int) $user->id;
                        })
                        ->mapWithKeys(function ($subject) use ($classResetDraft, $minutes, $weekendTargets, $academicYear, $week) {
                            $scheduled = (int) $minutes->get($subject->id, 0);
                            $target = $subject->scheduleTarget($academicYear, $week)
                                ?? $classResetDraft->target($subject, $minutes, [], $scheduled, $weekendTargets);
                            return $target > 0 || $scheduled > 0 ? [$subject->id => $subject->name] : [];
                        })->values();
                    $names = $uniqueSubjectNames($weeklyNames, $class->program)->all();
                    if (!$names) continue;
                    $subjectHours[] = [
                        'program' => $class->program,
                        'week' => $week,
                        'subjects' => $names,
                    ];
                }
            }
            $subjectsByProgram = collect($subjectHours)->groupBy(fn ($class) => $class['program'].'|'.$class['week'])->sortKeys()
                ->map(function ($classes) use ($uniqueSubjectNames) {
                    $program = $classes->first()['program'];
                    $week = $classes->first()['week'];
                    return [
                        'program' => $program,
                        'label' => $program.' · '.($week === 'weekend' ? 'Weekend' : 'Weekday'),
                        'subjects' => $uniqueSubjectNames($classes->flatMap(fn ($class) => $class['subjects']), $program)->all(),
                    ];
                })->values()->all();
            $subjectCount = collect($subjectsByProgram)->flatMap(fn ($program) => $program['subjects'])->count();
        } else {
            $subjectCount = SchoolModules::subjects($user)->distinct()->count('name');
        }
        $attendanceClassId = $this->attendanceClassId($request);
        $attendanceClass = $attendanceClassId === null ? null : $attendanceClasses->firstWhere('id', $attendanceClassId);
        abort_if($attendanceClassId !== null && $attendanceClass === null, 404);
        $attendanceStudents->when($attendanceClassId, fn ($students, $id) => $students
            ->whereHas('studyClasses', fn ($classes) => AttendanceSession::classesForDate($classes, $reportDate, $attendanceSession)->whereKey($id)));
        $attendance = $this->studentAttendanceRecords($attendanceStudents, $reportDate, $attendanceSession, viewer: $user, classId: $attendanceClassId);
        $attendanceCounts = $attendance->countBy('status');
        $fees = Fee::whereIn('student_id', (clone $students)->select('id'))->where('currency', 'USD');
        $canViewFees = in_array($user->role, ['administrator', 'parent'], true);
        $finance = $canViewFees ? (app(\App\Services\SchoolFinanceService::class)->summary((clone $fees)->with(['adjustments', 'payments'])->get())['USD'] ?? []) : [];
        $months = collect(range(5, 0))->map(fn ($i) => now()->startOfMonth()->subMonths($i));
        $dashboardAttendance = $user->role === 'administrator'
            ? app(TeacherAttendanceController::class)->data(
                $request->duplicate(['attendance_date' => $reportDate->toDateString(), 'attendance_session' => $attendanceSession]),
                embedded: true,
                scheduledByDate: true,
                refreshScanAttendance: $refreshTeacherAttendance,
            )
            : null;
        $teacherAttendanceCounts = $dashboardAttendance['counts'] ?? collect();
        $teacherAttendanceTotal = $dashboardAttendance['total'] ?? 0;
        $charts = [
            'labels' => $months->map(fn ($date) => $date->format('M'))->values(),
            'enrollment' => $isParent ? [] : $months->map(fn ($date) => (clone $students)->whereBetween('enrollment_date', [$date->toDateString(), $date->copy()->endOfMonth()->toDateString()])->count())->values(),
            // Chart conversion only; ledger arithmetic uses integer minor units.
            'revenue' => $user->role === 'administrator' ? $months->map(fn ($date) => ($finance['trend'][$date->format('Y-m')] ?? 0) / 100)->values() : [],
            'gender' => $isParent ? [] : collect(['female', 'male', 'other'])->map(fn ($gender) => (clone $students)->where('gender', $gender)->count()),
            'teacherAttendance' => collect(['present', 'absent', 'late', 'excused'])->map(fn ($status) => (int) ($teacherAttendanceCounts[$status] ?? 0))->values(),
            'attendance' => collect(['present', 'absent', 'late', 'excused'])->map(fn ($status) => $attendanceCounts->get($status, 0)),
            'monthlyAttendance' => $monthlyAttendance['days'],
        ];

        $programBreakdowns = [];
        $normalizedClassCount = ClassGroup::query()->count();
        if ($user->role === 'administrator') {
            foreach (\App\Models\Program::names() as $program) {
                $programBreakdowns['people'][$program] = (clone $students)
                    ->whereHas('studyClasses', fn ($q) => $q->where('program', $program))->count();
                $programBreakdowns['building'][$program] = $normalizedClassCount > 0
                    ? ClassGroup::where('program', $program)->count()
                    : SchoolClass::where('program', $program)
                        ->select('name', 'section')->distinct()->get()->count();
                $programBreakdowns['book'][$program] = SchoolModules::subjects($user)
                    ->whereHas('schoolClass', fn ($q) => $q->where('program', $program))->distinct()->count('name');
            }
            $teacherCounts = User::where('role', 'teacher')->selectRaw('program, COUNT(*) as total')
                ->groupBy('program')->pluck('total', 'program');
            $programBreakdowns['person-workspace'] = array_fill_keys(\App\Models\Program::names(), 0);
            foreach ($teacherCounts as $program => $count) {
                $label = trim((string) $program) !== '' ? $program : 'Unassigned';
                $programBreakdowns['person-workspace'][$label] = (int) $count;
            }
        }

        return [
            'attendanceSession' => $attendanceSession,
            'attendanceClasses' => $attendanceClasses,
            'teacherSessions' => $teacherSessions,
            'teacherWeek' => array_keys($teacherSessions),
            'teacherPrograms' => $teacherPrograms,
            'weekendLessons' => $weekendLessons,
            'attendanceClass' => $attendanceClass,
            'attendanceWeekStart' => $attendanceWeekStart,
            'attendanceScope' => $attendanceScope,
            'hasLinkedChildren' => $hasLinkedChildren,
            'attendanceMessages' => $user->role === 'teacher' ? $this->attendanceMessages($user, $attendanceWeekStart, $attendanceScope) : collect(),
            'monthlyAttendance' => $monthlyAttendance,
            'attendanceStudentCount' => (clone $attendanceStudents)->count(),
            'teacherRecordedCount' => $teacherAttendanceCounts->sum(),
            'parentChildNames' => $user->role === 'parent' ? (clone $students)->limit(2)->pluck('name') : collect(),
            'staffChildCount' => $staffChildCount,
            'teacherPendingCount' => $user->role === 'teacher'
                ? \App\Models\TeacherExcuse::pending()->where('teacher_id', $user->id)->count()
                    + \App\Models\TeacherAdvanceRequest::pending()->where('teacher_id', $user->id)->count()
                : 0,
            'subjectsByProgram' => $subjectsByProgram,
            'paymentChildren' => $paymentChildren,
            'reportDate' => $reportDate,
            'programBreakdowns' => $programBreakdowns,
            'todayClasses' => $user->role === 'student' && ! app(SchoolHolidayClosure::class)->holiday(today()) ? SchoolModules::query('schedules', $user)->with('subject')->where('day', today()->format('l'))->orderBy('starts_at')->get() : collect(),
            'teachingHoliday' => $teachingHoliday,
            'teachingDayOff' => $teachingDayOff,
            'teachingHolidayArtwork' => match ($teachingHoliday) {
                null => [],
                'labour_and_visak' => ['labour', 'visak'],
                default => [$teachingHoliday],
            },
            ...$this->teachingAttendanceData($request, $today, (bool) ($teachingDayOff ?? $teachingHoliday)),
            'upcomingAssignments' => $user->role === 'student' ? SchoolModules::query('assignments', $user)->with('subject')->whereDate('due_date', '>=', today())->orderBy('due_date')->orderBy('id')->limit(5)->get() : collect(),
            'upcomingExams' => $user->role === 'student' ? SchoolModules::query('examinations', $user)->onePerOnlineGroup()->with('subject')->whereDate('date', '>=', today())->orderBy('date')->orderBy('id')->limit(3)->get() : collect(),
            'studentCount' => (clone $students)->count(),
            'teacherCount' => $user->role === 'administrator' ? User::where('role', 'teacher')->count() : SchoolModules::subjects($user)->whereNotNull('teacher_id')->distinct()->count('teacher_id'),
            // Normalized class groups count each academic identity once even
            // when the legacy cohort records span several study sessions.
            'classCount' => match ($user->role) {
                'administrator' => $normalizedClassCount ?: SchoolClass::select('name', 'section')->distinct()->get()->count(),
                'teacher' => $attendanceClasses->count(),
                default => SchoolClass::enrolledFor($user)->select('name', 'section')->distinct()->get()->count(),
            },
            'subjectCount' => $subjectCount,
            'presentCount' => $attendanceCounts->get('present', 0),
            'absentCount' => $attendanceCounts->get('absent', 0),
            'lateCount' => $attendanceCounts->get('late', 0),
            'attendanceCount' => $attendance->count(), 'collected' => $canViewFees ? \App\Support\Money::decimal($finance['paid'] ?? 0) : null,
            'pending' => $canViewFees ? \App\Support\Money::decimal($finance['balance'] ?? 0) : null,
            'recent' => $isParent ? collect() : (clone $students)->with(['schoolClass', 'user', 'parent'])->latest()->latest('id')->limit(5)->get(),
            'dashboardChildren' => $dashboardChildren,
            'childAttendanceToday' => $dashboardChildren->isEmpty() ? collect()
                : $this->studentAttendanceRecords($students, Carbon::today('Asia/Phnom_Penh'), null, viewer: $user),
            'familyFeeTotals' => $familyFeeTotals,
            'paymentToday' => $today,
            'familyHolidayNotices' => $familyNotices?->holidays($noticeDate) ?? [],
            'familyAttendanceNotices' => $familyNotices?->attendance($dashboardChildren, $noticeDate) ?? collect(),
            'paymentCoverage' => $dashboardChildren->isNotEmpty()
                ? app(TuitionPaymentCoverage::class)->forChildren($dashboardChildren, $today->toImmutable())
                : collect(),
            'announcements' => Announcement::whereNull('school_class_id')->whereIn('audience', ['all', $user->role])->whereDate('published_at', '<=', today())->latest('published_at')->limit(4)->get(),
            'teacherAttendanceCounts' => $teacherAttendanceCounts,
            'teacherAttendanceTotal' => $teacherAttendanceTotal,
            'dashboardAttendance' => $dashboardAttendance,
            'charts' => $charts,
        ];
    }

    private function classAttendanceForDate(Carbon $date, ?string $session, ?string $program = null, ?User $viewer = null): Builder
    {
        return ClassAttendance::whereDate('date', $date)
            ->whereHas('schoolClass', fn ($classes) => AttendanceSession::classesForDate($classes, $date, $session)
                ->when($program, fn ($query) => $query->where('program', $program))
                ->when($viewer?->role === 'teacher', fn ($query) => $query->scheduledForTeacher($viewer)))
            ->whereExists(fn ($enrollments) => $enrollments->selectRaw('1')->from('student_class_enrollments')
                ->whereColumn('student_class_enrollments.student_id', 'class_attendances.student_id')
                ->whereColumn('student_class_enrollments.school_class_id', 'class_attendances.school_class_id'));
    }

    private function attendanceClassId(Request $request): ?int
    {
        if ($request->user()->role !== 'teacher') {
            return null;
        }

        $request->validate(['attendance_class' => 'nullable|integer|min:1']);

        return $request->filled('attendance_class') ? $request->integer('attendance_class') : null;
    }

    private function studentAttendanceRecords(Builder $students, Carbon $date, ?string $session, ?string $program = null, ?User $viewer = null, ?int $classId = null): \Illuminate\Support\Collection
    {
        $ids = (clone $students)->select('students.id');
        $daily = Attendance::whereIn('student_id', clone $ids)->whereDate('date', $date)->orderBy('id')->get()->toBase()->keyBy('student_id');
        $classMarks = $this->classAttendanceForDate($date, $session, $program, $viewer)->whereIn('student_id', $ids)
            ->when($classId, fn ($marks, $id) => $marks->where('school_class_id', $id))
            ->orderBy('updated_at')->orderBy('id')->get()->keyBy('student_id');

        return $daily->replace($classMarks);
    }

    public function attendancePeople(Request $request, string $kind, string $status)
    {
        $date = $request->validate(['date' => 'nullable|date_format:Y-m-d'])['date'] ?? today()->toDateString();
        $reportDay = Carbon::parse($date);
        $session = AttendanceSession::selected($request);
        $user = $request->user();
        $filters = $request->validate([
            'program' => ['nullable', \Illuminate\Validation\Rule::in(\App\Models\Program::names())],
            'search' => 'nullable|string|max:100',
            'name_part' => ['nullable', \Illuminate\Validation\Rule::in(['first', 'last'])],
            'letter' => ['nullable', 'regex:/^[A-Z]$/'],
        ]);
        // Names are stored as one field; last-name search uses its final word.
        $nameExpression = ($filters['name_part'] ?? 'first') === 'last'
            ? match (\Illuminate\Support\Facades\DB::connection()->getDriverName()) {
                'sqlite' => "SUBSTR(TRIM(name), LENGTH(RTRIM(TRIM(name), REPLACE(TRIM(name), ' ', ''))) + 1)",
                'pgsql' => "REVERSE(SPLIT_PART(REVERSE(TRIM(name)), ' ', 1))",
                default => "SUBSTRING_INDEX(TRIM(name), ' ', -1)",
            }
            : 'LTRIM(name)';
        $nameMatch = fn ($query, $search) => $query->whereRaw('LOWER('.$nameExpression.') LIKE ?', [mb_strtolower(trim($search)).'%']);
        $attendanceClass = null;
        if ($kind === 'teachers') {
            abort_unless(in_array($user->role, ['administrator', 'teacher'], true), 403);
            $teachers = AttendanceSession::teachersForDate(User::where('role', 'teacher'), $reportDay, $session)
                ->when($user->role === 'teacher', fn ($q) => $q->whereKey($user->id));
            $records = \App\Models\TeacherAttendance::with('teacher')->whereIn('teacher_id', $teachers->select('users.id'))
                ->when($filters['program'] ?? null, fn ($q, $program) => $q->where('program', $program))
                ->when($filters['search'] ?? null, fn ($q, $search) => $q->whereHas('teacher', fn ($teacher) => $nameMatch($teacher, $search)));
            $records = $records->whereDate('date', $date)->where('status', $status)->orderBy('id')->paginate(50)->withQueryString();
        } else {
            $classId = $this->attendanceClassId($request);
            if ($classId !== null) {
                $attendanceClass = SchoolClass::scheduledForTeacher($user)->with('classGroup')->findOrFail($classId);
            }
            $students = AttendanceSession::studentsForDate(Student::visibleForAttendance($user), $reportDay, $session)
                ->when($classId, fn ($q, $id) => $q->whereHas('studyClasses',
                    fn ($classes) => AttendanceSession::classesForDate($classes, $reportDay, $session)->whereKey($id)))
                ->when($filters['program'] ?? null, fn ($q, $program) => $q->whereHas('studyClasses',
                    fn ($classes) => AttendanceSession::classesForDate($classes, $reportDay, $session)->where('program', $program)))
                ->when($filters['search'] ?? null, $nameMatch)
                ->when($filters['letter'] ?? null, fn ($q, $letter) => $q->whereRaw('UPPER(LTRIM(name)) LIKE ?', [$letter.'%']));
            $marks = $this->studentAttendanceRecords($students, $reportDay, $session, $filters['program'] ?? null, $user, $classId)->where('status', $status);
            $page = \Illuminate\Pagination\Paginator::resolveCurrentPage();
            $items = new \Illuminate\Database\Eloquent\Collection($marks->forPage($page, 50)->values()->all());
            $items->load('student.schoolClass.classGroup');
            $items->filter(fn ($mark) => $mark instanceof ClassAttendance)->load('schoolClass.classGroup');
            $records = (new \Illuminate\Pagination\LengthAwarePaginator($items, $marks->count(), 50, $page, ['path' => $request->url()]))->withQueryString();
        }
        return view('school.attendance.people', compact('records', 'kind', 'status', 'date', 'session', 'attendanceClass'));
    }

    public function reports(Request $request)
    {
        if ($request->user()->role === 'teacher') {
            return redirect()->route('teacher-attendance.monthly', $request->only(['date', 'month', 'session']));
        }

        abort_unless($request->user()->role === 'administrator', 403);
        $date = $request->validate(['date' => 'nullable|date'])['date'] ?? today()->toDateString();
        $reportFilters = $request->validate([
            'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $cashService = app(\App\Services\SchoolCashReport::class);
        $cashMonth = Carbon::parse(isset($reportFilters['month']) ? $reportFilters['month'].'-01' : $date)->startOfMonth();
        $salaryPaid = $cashService->salaryPaidForMonth($cashMonth);
        $paydaySalaryTotals = $request->boolean('withdrawal') ? app(EmployeeSalaryController::class)->paydaySalaryTotals() : null;
        $pendingAdvanceCount = \App\Models\TeacherAdvanceRequest::pending()->count();

        if ($request->header('X-Expense-Live') === '1') {
            $html = collect(['USD', 'KHR'])->map(fn ($currency) => view('school.partials.reports-cash', [
                'currency' => $currency,
                'cashReport' => ['month' => $cashMonth, 'totals' => [$currency => $cashService->currencyTotals($cashMonth, $currency)]],
                'pendingAdvanceCount' => $pendingAdvanceCount,
                'salaryPaid' => $salaryPaid,
                'paydaySalaryTotals' => $paydaySalaryTotals,
            ])->render().view('school.partials.reports-available-balance', [
                'currency' => $currency,
                'availableBalance' => $cashService->availableBalance($currency),
            ])->render())->implode('');

            return response()->json([
                'html' => $html,
                'pendingCount' => $pendingAdvanceCount,
                'pendingLabel' => trans_choice(':count pending request|:count pending requests', $pendingAdvanceCount),
            ])->header('Cache-Control', 'private, no-store');
        }

        $classes = SchoolClass::withCount('students')->with('teacher')->get();
        $attendance = Attendance::whereDate('date', $date)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $reportYears = Fee::whereNotNull('academic_year')->distinct()->orderByDesc('academic_year')->pluck('academic_year');
        $reportFees = Fee::with(['adjustments', 'payments', 'items'])->when($reportFilters['academic_year'] ?? null, fn ($q, $year) => $q->where('academic_year', $year))->get();
        $summary = app(\App\Services\SchoolFinanceService::class)->summary($reportFees);
        if (empty($reportFilters['academic_year'])) {
            foreach ($summary as $currency => &$totals) {
                $totals['month'] = $cashService->netInvoiceReceiptsForMonth(today(), $currency);
            }
            unset($totals);
        }
        $reportDetails = $reportFees->groupBy('currency')->map(function ($fees) {
            return [
                'statuses' => ['paid' => $fees->filter(fn ($fee) => in_array($fee->payment_status, ['paid', 'waived']))->count(), 'partial' => $fees->filter(fn ($fee) => $fee->balanceCents() > 0 && \App\Support\Money::cents($fee->paid) > 0)->count(), 'unpaid' => $fees->filter(fn ($fee) => $fee->balanceCents() > 0 && \App\Support\Money::cents($fee->paid) === 0)->count()],
                'outstanding' => $fees->groupBy(fn ($fee) => $fee->program ?: 'Legacy / unclassified')->map(fn ($group) => $group->sum(fn ($fee) => max(0, $fee->balanceCents()))),
            ];
        });

        $studentsByProgram = collect(['Khmer', 'Chinese', 'English', 'Japan'])->merge(\App\Models\Program::names())->unique()->mapWithKeys(fn ($program) => [$program => Student::where('status', 'active')->whereDate('enrollment_date', '<=', today())->whereHas('studyClasses', fn ($q) => $q->where('program', $program))->count()]);

        $availableBalances = collect(['USD', 'KHR'])->mapWithKeys(fn ($currency) => [$currency => $cashService->availableBalance($currency)]);
        $cashReport = $cashService->month($cashMonth->toDateString());
        $dailyExpenses = \App\Models\SchoolExpense::with('recorder')->whereDate('spent_on', $date)->latest('id')->get();
        return view('school.reports', compact('classes', 'date', 'attendance', 'summary', 'studentsByProgram', 'reportDetails', 'reportYears', 'cashReport', 'dailyExpenses', 'pendingAdvanceCount', 'availableBalances', 'salaryPaid', 'paydaySalaryTotals'));
    }
}
