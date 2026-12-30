<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\ClassGroup;
use App\Models\Examination;
use App\Models\Grade;
use App\Models\Program;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Support\SchoolDependencies;
use App\Support\SchoolModules;
use App\Support\TeacherTimetable;
use App\Support\TimetableConflicts;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class SchoolModuleController extends Controller
{
    private function filterGradeResults(Request $request, \Illuminate\Database\Eloquent\Builder $query): array
    {
        if ($request->input('program') === 'Khmer' && $request->input('session') === 'Evening') {
            $request->merge(['session' => null]);
        }
        // Keep previously bookmarked combined grade and section filters working.
        if (is_string($request->input('grade')) && str_contains($request->input('grade'), ':')) {
            [$grade, $section] = explode(':', $request->input('grade'), 2);
            $request->merge(['grade'=>$grade, 'section'=>$request->input('section', $section)]);
        }
        $request->validate([
            'program' => 'nullable|string|max:100',
            'grade' => 'nullable|integer|min:0',
            'section' => 'nullable|string|max:120',
            'session' => 'nullable|string|max:100',
            'rank' => ['nullable', 'string', 'max:120', 'regex:/^[1-9]\d{0,7}(?:\s*,\s*[1-9]\d{0,7})*$/'],
        ]);
        $studentCount = (clone $query)->distinct()->count('grades.student_id');
        $examClasses = DB::table('examinations as e')
            ->leftJoin('subjects as s', 's.id', '=', 'e.subject_id')
            ->whereIn('e.id', (clone $query)->select('examination_id'))
            ->selectRaw('COALESCE(e.score_class_id, s.school_class_id)');
        $rooms = SchoolClass::with('classGroup')->whereIn('id', $examClasses)->get();
        $levels = $rooms->mapWithKeys(fn ($room) => [$room->id => \App\Services\KhmerScoreScale::grade($room)]);
        $gradeOptions = [];
        $sectionOptions = [];
        foreach ($rooms as $room) {
            $level = $levels[$room->id];
            $section = trim((string) $room->section);
            if ($level !== null) $gradeOptions[$level][] = [$room->program, $room->session];
            if ($section !== '') $sectionOptions[$section][] = [$room->program, $room->session, (string) $level];
        }
        ksort($gradeOptions, SORT_NUMERIC);
        ksort($sectionOptions, SORT_NATURAL | SORT_FLAG_CASE);

        // Rank the whole exam before filtering students or paginating the visible records.
        $ranked = DB::table('grades as g')
            ->join('examinations as e', 'e.id', '=', 'g.examination_id')
            ->leftJoin('subjects as s', 's.id', '=', 'e.subject_id')
            ->selectRaw('g.id as result_id, COALESCE(e.score_class_id, s.school_class_id) as result_room,
                RANK() OVER (PARTITION BY g.examination_id ORDER BY g.marks DESC) as exam_rank,
                100.0 * g.marks / CASE WHEN e.total_marks > 0 THEN e.total_marks ELSE 1 END as score_percent');
        $query->joinSub($ranked, 'standings', 'standings.result_id', '=', 'grades.id')
            ->select('grades.*', 'standings.exam_rank', 'standings.score_percent', 'standings.result_room');
        if ($request->anyFilled(['program', 'grade', 'section', 'session'])) {
            $matching = $rooms->filter(fn ($room) =>
                (!$request->filled('program') || $room->program === $request->input('program')) &&
                (!$request->filled('session') || $room->session === $request->input('session')) &&
                (!$request->filled('grade') || $levels[$room->id] === $request->integer('grade')) &&
                (!$request->filled('section') || trim((string) $room->section) === $request->input('section')));
            $query->whereIn('standings.result_room', $matching->modelKeys());
        }
        if ($request->filled('rank')) {
            $query->whereIn('standings.exam_rank', array_map('intval', explode(',', $request->input('rank'))));
        }
        if ($request->filled('search')) {
            $term = '%'.trim($request->input('search')).'%';
            $query->whereHas('student', fn ($student) => $student->where('name', 'like', $term)
                ->orWhere('student_number', 'like', $term));
        }
        return [
            'students' => $studentCount,
            'program' => $rooms->pluck('program')->filter()->unique()->sort(),
            'grade' => $gradeOptions,
            'section' => $sectionOptions,
            'session' => $rooms->pluck('session')->filter()->unique()->sort(),
            'rooms' => $rooms->keyBy('id'),
        ];
    }

    public function index(Request $request, string $module)
    {
        if ($module === 'grades' && ($request->user()->role === 'teacher'
            || ($request->user()->role === 'administrator' && !$request->boolean('records')
                && $request->hasAny(['month', 'class'])))) {
            return app(TeacherScoresController::class)->homeroomResults($request);
        }
        if ($module === 'assignments' && in_array($request->user()->role, ['teacher', 'administrator'], true)) {
            return app(OnlineExaminationController::class)->index($request);
        }
        if ($module === 'examinations' && ($request->user()->role === 'teacher'
            || ($request->user()->role === 'administrator' && !$request->boolean('records')))) {
            return app(TeacherScoresController::class)->index($request);
        }
        if ($module === 'announcements' && $request->user()->role === 'parent') {
            return app(ParentAnnouncementController::class)->index($request);
        }
        if ($module === 'fees') return app(SchoolFinanceController::class)->index($request, app(\App\Services\SchoolFinanceService::class));
        if ($module === 'attendance' && $request->user()->role === 'parent') return app(FamilyDashboardController::class)->parentAttendance($request);
        if ($module === 'teachers' && $request->user()->role === 'administrator') return app(TeacherManagementController::class)->index($request, app(\App\Services\TeacherManagementService::class));
        $meta = SchoolModules::get($module);
        $query = SchoolModules::query($module, $request->user());
        if ($module === 'subjects') {
            $query->whereHas('schedules', fn ($schedules) => $schedules->forAcademicYear(\App\Support\AcademicYear::current()));
        }
        $accountSummary = null;
        $perPage = 15;
        if ($module === 'users') {
            $accountFilters = $request->validate([
                'status' => 'nullable|in:active,inactive',
                'per_page' => 'nullable|in:5,10,15,25,50,100',
            ]);
            $perPage = max(50, (int) ($accountFilters['per_page'] ?? 50));
            $query->when($accountFilters['status'] ?? null, fn ($accounts, $status) => $accounts->where(
                fn ($matching) => $matching->where('status', $status)
                    ->when($status === 'active', fn ($active) => $active->orWhereNull('status')),
            ));
        }
        $subjectSummary = null;
        if ($module === 'subjects') {
            $subjectSummary = [
                'total' => (clone $query)->count(),
                'assigned' => (clone $query)->where(fn ($subjects) => $subjects->whereNotNull('teacher_id')
                    ->orWhereHas('schedules', fn ($schedules) => $schedules->forAcademicYear(\App\Support\AcademicYear::current())->whereNotNull('teacher_id')))->count(),
                'unassigned' => (clone $query)->whereNull('teacher_id')
                    ->whereDoesntHave('schedules', fn ($schedules) => $schedules->forAcademicYear(\App\Support\AcademicYear::current())->whereNotNull('teacher_id'))->count(),
                'classes' => (clone $query)->whereNotNull('school_class_id')->distinct()->count('school_class_id'),
            ];
            $request->validate([
                'program' => ['nullable', \Illuminate\Validation\Rule::in(Program::names())],
                'class' => 'nullable|integer|exists:school_classes,id',
                'subject' => 'nullable|integer|exists:subjects,id',
            ]);
            if ($request->filled('program')) {
                $query->whereHas('schoolClass', fn ($class) => $class->where('program', $request->input('program')));
            }
            if ($request->filled('class')) {
                $query->where('school_class_id', $request->input('class'));
            }
            if ($request->filled('subject')) {
                $query->whereKey($request->input('subject'));
            }
            if ($request->filled('teacher')) {
                $query->where(fn ($subjects) => $subjects->where('teacher_id', $request->input('teacher'))
                    ->orWhereHas('schedules', fn ($schedules) => $schedules->forAcademicYear(\App\Support\AcademicYear::current())
                        ->where('teacher_id', $request->input('teacher'))));
            }
        }
        $classSummary = null;
        if ($module === 'classes') {
            $query->where(fn ($class) => $class->whereNull('program')
                ->orWhere('program', '!=', 'Chinese')
                ->orWhere('session', 'Evening'))
                ->where(fn ($class) => $class->whereNull('program')
                    ->orWhere('program', '!=', 'Khmer')
                    ->orWhereNull('session')
                    ->orWhereIn('session', ['Morning', 'Afternoon']));
            $classSummary = [
                'total' => (clone $query)->select('name', 'section')->distinct()->get()->count(),
                'students' => Student::enrolledIn((clone $query)->select('school_classes.id'))->count(),
                'teachers' => (clone $query)->whereNotNull('teacher_id')->distinct()->count('teacher_id'),
                'occupied' => (clone $query)->whereHas('students')->count(),
            ];
            $request->validate([
                'session' => 'nullable|in:Morning,Afternoon,Evening',
                'filter' => 'nullable|in:Khmer,Chinese,English',
            ]);
            if ($request->input('filter') === 'Chinese') {
                $request->merge(['session' => 'Evening']);
            } elseif ($request->input('filter') === 'Khmer' && $request->input('session') === 'Evening') {
                $request->merge(['session' => null]);
            }
            if ($request->filled('session')) {
                $query->where('session', $request->session);
            }
        }
        $teacherSummary = null;
        if ($module === 'teachers') {
            $teacherSummary = [
                'total' => (clone $query)->count(),
                'male' => (clone $query)->where('gender', 'male')->count(),
                'female' => (clone $query)->where('gender', 'female')->count(),
                'subjects' => Subject::whereHas('teacher', fn ($q) => $q->whereIn('id', (clone $query)->select('users.id')))->distinct()->count('name'),
            ];
        }
        $parentSummary = null;
        $parentAttendanceDate = null;
        if ($module === 'parents') {
            $parentSummary = [
                'total' => (clone $query)->count(),
                'male' => (clone $query)->where('gender', 'male')->count(),
                'female' => (clone $query)->where('gender', 'female')->count(),
                'unspecified' => (clone $query)->where(fn ($q) => $q->whereNull('gender')->orWhere('gender', '')->orWhereNotIn('gender', ['male', 'female']))->count(),
                'programs' => collect(\App\Models\Program::names())->mapWithKeys(fn ($program) => [
                    $program => (clone $query)->whereHas('children.studyClasses', fn ($classes) => $classes->where('program', $program))->count(),
                ]),
            ];
            $parentFilters = $request->validate([
                'gender' => 'nullable|in:male,female,other,unspecified',
                'date' => 'nullable|date_format:Y-m-d',
            ]);
            $parentAttendanceDate = isset($parentFilters['date'])
                ? today()->setDateFrom($parentFilters['date'])
                : today();
            if ($request->gender === 'unspecified') {
                $query->where(fn ($q) => $q->whereNull('gender')->orWhere('gender', '')->orWhereNotIn('gender', ['male', 'female']));
            } elseif ($request->filled('gender')) {
                $query->where('gender', $request->gender);
            }
        }
        $parentGrades = collect();
        $teacherFilterClasses = collect();
        if ($module === 'parents') {
            $request->validate(['program' => ['nullable', \Illuminate\Validation\Rule::in(\App\Models\Program::names())], 'session' => 'nullable|in:Morning,Afternoon,Evening', 'grade' => 'nullable|string|max:255']);
            if ($request->input('program') === 'Chinese') {
                $request->merge(['session' => 'Evening']);
            } elseif ($request->input('program') === 'Khmer' && $request->input('session') === 'Evening') {
                $request->merge(['session' => null]);
            }
            $parentGrades = SchoolClass::whereNotNull('name')->get(['name', 'section', 'program', 'session'])
                ->filter(fn ($class) => $class->program !== 'Khmer' || in_array($class->name, array_map(fn ($grade) => 'Grade '.$grade, range(7, 12)), true))
                ->sort(fn ($a, $b) => strnatcasecmp($a->name.$a->section, $b->name.$b->section))->values();
            [$gradeName, $gradeSection] = array_pad(explode('::', $request->input('grade', '') ?? '', 2), 2, null);
            if ($request->filled('program') || $request->filled('session') || $request->filled('grade')) {
                $query->whereHas('children.studyClasses', fn ($q) => $q
                    ->when($request->program, fn ($q, $program) => $q->where('program', $program))
                    ->when($request->session, fn ($q, $session) => $q->where('session', $session))
                    ->when($gradeName, fn ($q) => $q->where('name', $gradeName))
                    ->when($gradeSection !== null, fn ($q) => $q->where('section', $gradeSection)));
            }
        }
        $request->validate(['search' => 'nullable|string|max:255', 'direction' => 'nullable|in:asc,desc', 'sort' => 'nullable|string', 'filter' => 'nullable|string|max:255', 'date' => 'nullable|date', 'teacher' => 'nullable|integer|exists:users,id']);
        $fields = array_keys(array_filter($meta['fields'], fn ($type) => in_array($type, ['text', 'email', 'textarea'], true)));
        if ($module === 'teachers') {
            $request->validate(['program' => ['nullable', \Illuminate\Validation\Rule::in(\App\Models\Program::names())], 'session' => 'nullable|in:Morning,Afternoon,Evening', 'class' => 'nullable|integer|exists:school_classes,id']);
            if ($request->program === 'Chinese' && $request->filled('session')) {
                $request->merge(['session' => 'Evening']);
            } elseif ($request->program === 'Khmer' && $request->session === 'Evening') {
                $request->merge(['session' => null]);
            }
            $teacherFilterClasses = SchoolClass::orderBy('name')->orderBy('section')->get();
            if ($request->filled('class') && ! SchoolClass::whereKey($request->input('class'))
                ->when($request->program, fn ($q, $program) => $q->where('program', $program))
                ->when($request->session, fn ($q, $session) => $q->where(fn ($q) => $q->where('session', $session)->orWhereNull('session')))->exists()) {
                $request->merge(['class' => null]);
            }
            if ($request->filled('program')) {
                $query->where('program', $request->program);
            }
            if ($request->filled('session') || $request->filled('class')) {
                $matchingClass = fn ($q) => $q
                    ->when($request->program, fn ($q, $program) => $q->where('program', $program))
                    ->when($request->class, fn ($q, $class) => $q->whereKey($class))
                    ->when($request->session, fn ($q, $session) => $q->where('session', $session));
                $query->where(fn ($q) => $q->whereHas('classes', $matchingClass)
                    ->orWhereHas('subjects.schoolClass', $matchingClass));
            }
        }
        $gradeFilters = null;
        if ($module === 'grades') {
            $gradeFilters = $this->filterGradeResults($request, $query);
        }
        if ($module !== 'grades' && $request->filled('search')) {
            $query->where(function ($q) use ($fields, $request, $module) {
                $search = trim($request->search);
                // Names must start with the typed letters, never match email/address contents.
                if (in_array($module, ['teachers', 'parents', 'users']) && preg_match("/^[\\p{L}\\p{M}]+(?:[\\s'\\x{2019}-][\\p{L}\\p{M}]+)*$/u", $search)) {
                    $prefix = mb_strtolower(preg_replace('/\\s+/u', ' ', $search)).'%';
                    $q->whereRaw('LOWER(name) LIKE ?', [$prefix]);
                    return;
                }
                foreach ($fields as $field) {
                    $q->orWhere($field, 'like', '%'.$request->search.'%');
                }
                if ($module === 'users' && preg_match('/^[0-9]{1,18}$/D', $search)) {
                    $q->orWhere('id', (int) $search);
                }
                if ($module === 'subjects') {
                    $q->orWhereHas('teacher', fn ($teacher) => $teacher->where('name', 'like', '%'.$search.'%'));
                }
                if ($module === 'classes') {
                    $q->orWhereRaw('LOWER(program) LIKE ?', ['%'.strtolower($request->search).'%']);
                }
                if (in_array($module, ['fees', 'attendance'])) {
                    $q->orWhereHas('student', fn ($s) => $s->where('name', 'like', '%'.$request->search.'%')->orWhere('student_number', 'like', '%'.$request->search.'%'));
                }
            });
        }
        $filterFields = isset($meta['fields']['status']) ? ['status' => $meta['fields']['status']] : $meta['fields'];
        foreach ($filterFields as $field => $type) {
            if (is_array($type) && $request->filled('filter')) {
                $query->where($field, $request->filter);
                break;
            }
        }
        $showHomerooms = $module === 'users' && $request->input('filter') === 'teacher' && $request->boolean('homeroom');
        if ($showHomerooms) {
            $query->where('users.program', 'Khmer')
                ->where(fn ($teachers) => $teachers
                    ->whereIn('users.id', ClassGroup::forProgram('Khmer')->active()->select('homeroom_teacher_id'))
                    ->orWhereIn('users.id', ClassGroup::forProgram('Khmer')->active()->select('second_homeroom_teacher_id')));
        }
        $accountPrograms = $module === 'users' ? Program::names() : [];
        if ($module === 'users') {
            $accountGrades = SchoolClass::query()->distinct()->get(['name', 'program', 'session'])
                ->groupBy('name')->sortKeys(SORT_NATURAL);
        }
        if ($module === 'users' && in_array($request->input('filter'), ['student', 'teacher'], true)) {
            $filters = $request->validate([
                'program' => ['nullable', Rule::in($accountPrograms)],
                'grade' => ['exclude_unless:filter,student', 'nullable', 'string', Rule::in($accountGrades->keys())],
                'session' => 'nullable|in:Morning,Afternoon,Evening',
            ]);
            $program = $filters['program'] ?? null;
            $session = $filters['session'] ?? null;
            $grade = $filters['grade'] ?? null;
            $matchingClass = fn ($classes) => $classes
                ->when($grade !== null, fn ($q) => $q->where('school_classes.name', $grade))
                ->when($program, fn ($q) => $q->where('school_classes.program', $program))
                ->when($session, fn ($q) => $q->where('school_classes.session', $session));
            if ($request->input('filter') === 'student') {
                $query->with(['student.studyClasses' => $matchingClass]);
                if ($program || $session || $grade !== null) {
                    $query->whereHas('student.studyClasses', $matchingClass);
                }
            } elseif ($program || $session) {
                $slots = match ($session) {
                    'Morning', 'Afternoon' => [$session],
                    'Evening' => ['evening_1', 'evening_2'],
                    default => ['Morning', 'Afternoon', 'evening_1', 'evening_2'],
                };
                $query->where(function ($teachers) use ($program, $session, $slots, $matchingClass) {
                    $teachers->whereIn('users.id', Schedule::whereNotNull('subject_id')
                        ->whereHas('schoolClass', $matchingClass)->select('teacher_id'));
                    foreach ($slots as $slot) {
                        $field = "teacher_session_programs->{$slot}->program";
                        if ($program) {
                            $teachers->orWhere($field, $program);
                        } else {
                            $teachers->orWhereNotNull($field);
                        }
                    }
                    if (! $session) {
                        $teachers->orWhere('users.program', $program);
                        if ($program === 'Khmer') {
                            $teachers->orWhereNull('users.program')->orWhere('users.program', '');
                        }
                    }
                });
            }
        }
        if ($module === 'attendance' && $request->filled('date')) {
            $query->whereDate('date', $request->date);
        }
        $attendanceClasses = null;
        $attendanceSummary = null;
        if ($module === 'attendance') {
            $filters = $request->validate(['class' => 'nullable|integer', 'session' => 'nullable|in:Morning,Afternoon,Evening', 'date' => 'nullable|date_format:Y-m-d']);
            $user = $request->user();
            $eligibleClasses = match ($user->role) {
                'teacher' => SchoolClass::scheduledForTeacher($user),
                'administrator' => SchoolClass::query(),
                default => SchoolClass::enrolledFor($user),
            };
            $attendanceClasses = (clone $eligibleClasses)->with('classGroup')->orderBy('name')->orderBy('section')->orderBy('session')->get();
            $matchingClasses = fn ($classes) => $classes->whereIn('school_classes.id', (clone $eligibleClasses)->select('school_classes.id'))
                ->when($filters['class'] ?? null, fn ($classes, $id) => $classes->where('school_classes.id', $id))
                ->when($filters['session'] ?? null, fn ($classes, $session) => $classes->where('school_classes.session', $session));
            $filterByClass = ! empty($filters['class']) || ! empty($filters['session']);
            $query->with(['student.studyClasses' => $matchingClasses])
                ->when($filterByClass, fn ($records) => $records->whereHas('student.studyClasses', $matchingClasses));
            $students = Student::visibleForAttendance($user)
                ->when($filterByClass, fn ($students) => $students->whereHas('studyClasses', $matchingClasses));
            $summaryDate = isset($filters['date']) ? Carbon::parse($filters['date']) : today();
            $attendanceSummary = [
                'date' => $summaryDate,
                'total' => (clone $students)->count(),
                'statuses' => Attendance::whereIn('student_id', $students->select('id'))
                    ->whereDate('date', $summaryDate)
                    ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
            ];
        }
        if ($module === 'classes' && $request->filled('teacher')) {
            $query->where('teacher_id', $request->teacher);
        }
        if ($module === 'fees' && $request->filled('filter')) {
            match ($request->filter) {
                'paid' => $query->whereColumn('paid', '>=', 'amount'),
                'overdue' => $query->whereColumn('paid', '<', 'amount')->whereDate('due_date', '<', today()),
                'partially_paid' => $query->where('paid', '>', 0)->whereColumn('paid', '<', 'amount')->whereDate('due_date', '>=', today()),
                'pending' => $query->where('paid', 0)->whereColumn('paid', '<', 'amount')->whereDate('due_date', '>=', today()),
                default => null,
            };
        }
        if (in_array($module, ['teachers', 'parents'])) {
            $query->with(['subjects', 'children.user']);
        }
        if ($module === 'parents') {
            $query->with(['children.attendances' => fn ($q) => $q->whereDate('date', $parentAttendanceDate)]);
        }
        if ($module === 'users') {
            $query->with('student');
        }
        if (in_array($module, ['attendance', 'grades', 'fees'])) {
            $query->with('student.user');
        }
        if ($module === 'subjects') {
            $query->with(['teacher', 'schoolClass', 'schedules' => fn ($schedules) => $schedules
                ->forAcademicYear(\App\Support\AcademicYear::current())->with('teacher')]);
        }
        if ($module === 'classes') {
            $query->with('teacher')->withCount('students');
        }
        if ($module === 'grades') {
            $query->with('examination');
        }
        $sortable = array_merge(['id'], array_keys(array_filter($meta['fields'], fn ($type) => $type !== 'password')));
        if ($module === 'grades') $sortable[] = 'score_percent';
        $sort = in_array($request->input('sort'), $sortable, true) ? $request->input('sort') : ($module === 'grades' ? 'score_percent' : 'id');
        $direction = $request->input('direction', 'desc') ?: 'desc';

        $uniqueClassCount = $module === 'classes' ? (clone $query)->select('name', 'section')->distinct()->get()->count() : null;

        if ($module === 'users') {
            $orders = collect($sortable)->flatMap(fn ($field) => [$field.':desc', $field.':asc'])->all();
            $choice = $request->validate(['order' => ['nullable', Rule::in($orders)]])['order'] ?? null;
            if ($choice !== null) {
                [$sort, $direction] = explode(':', $choice);
            }
            $roles = (clone $query)->selectRaw('role, count(*) as total')->groupBy('role')->pluck('total', 'role');
            $total = $roles->sum();
            $recent = (clone $query)->where('created_at', '>=', today()->subDays(30))->count();
            $accountSummary = [
                'total' => $total, 'student' => $roles->get('student', 0), 'teacher' => $roles->get('teacher', 0),
                'parent' => $roles->get('parent', 0), 'staff' => $roles->get('administrator', 0),
                'growth' => $recent > 0 && $total > $recent ? round(100 * $recent / ($total - $recent), 1) : null,
            ];
            $records = $query->orderBy($sort, $direction)->orderBy('id')->paginate($perPage)
                ->appends(array_replace($request->query(), ['per_page' => $perPage]));
            $homerooms = collect();
            if ($showHomerooms) {
                $ids = $records->getCollection()->modelKeys();
                $homerooms = ClassGroup::forProgram('Khmer')->active()
                    ->where(fn ($classes) => $classes->whereIn('homeroom_teacher_id', $ids)
                        ->orWhereIn('second_homeroom_teacher_id', $ids))
                    ->orderBy('name')->orderBy('section')->get()
                    ->groupBy(fn (ClassGroup $group) => array_keys($group->homeroomAssignments()));
            }

            return view('school.modules.user-accounts', [
                'module' => $module, 'meta' => $meta, 'accountPrograms' => $accountPrograms,
                'accountGrades' => $accountGrades,
                'accountSummary' => $accountSummary, 'sortable' => $sortable, 'sortChoice' => $sort.':'.$direction,
                'records' => $records, 'homerooms' => $homerooms,
            ]);
        }

        $records = $query->orderBy($sort, $request->input('direction', 'desc'))->orderBy('id')->paginate(15)->withQueryString();
        $subjectFilterOptions = $module === 'subjects'
            ? SchoolModules::subjects($request->user())->with('schoolClass')
                ->whereHas('schedules', fn ($schedules) => $schedules->forAcademicYear(\App\Support\AcademicYear::current()))
                ->whereHas('schoolClass')->orderBy('name')->get()
                ->filter(fn ($subject) => !$request->filled('program') || $subject->schoolClass?->program === $request->input('program'))
                ->mapWithKeys(fn ($subject) => [$subject->id => $subject->name.' · '.$subject->schoolClass->label])
            : collect();
        $subjectFilterPrograms = $module === 'subjects'
            ? SchoolClass::query()->whereHas('subjects.schedules', fn ($schedules) => $schedules->forAcademicYear(\App\Support\AcademicYear::current()))
                ->whereNotNull('program')->distinct()->orderBy('program')->pluck('program')
            : collect();
        $subjectClassOptions = $module === 'subjects'
            ? SchoolClass::query()->whereHas('subjects', fn ($subjects) => $subjects
                ->whereIn('subjects.id', SchoolModules::subjects($request->user())->select('subjects.id'))
                ->whereHas('schedules', fn ($schedules) => $schedules->forAcademicYear(\App\Support\AcademicYear::current())))
                ->when($request->filled('program'), fn ($classes) => $classes->where('program', $request->input('program')))
                ->orderBy('name')->orderBy('section')->get()->mapWithKeys(fn ($class) => [$class->id => $class->label])
            : collect();
        return view('school.modules.index', ['module' => $module, 'meta' => $meta,
            'attendanceClasses' => $attendanceClasses,
            'attendanceSummary' => $attendanceSummary,
            'uniqueClassCount' => $uniqueClassCount,
            'parentGrades' => $parentGrades,
            'parentSummary' => $parentSummary,
            'parentAttendanceDate' => $parentAttendanceDate,
            'subjectSummary' => $subjectSummary,
            'classSummary' => $classSummary,
            'teacherSummary' => $teacherSummary,
            'teacherFilterClasses' => $teacherFilterClasses,
            'subjectFilterOptions' => $subjectFilterOptions,
            'subjectFilterPrograms' => $subjectFilterPrograms,
            'subjectClassOptions' => $subjectClassOptions,
            'gradeFilters' => $gradeFilters,
            'records' => $records,
            'options' => SchoolModules::options($request->user(), $module)]);
    }

    public function show(Request $request, string $module, int $id)
    {
        if ($module === 'fees') return app(SchoolFinanceController::class)->invoice($request, $id);
        $meta = SchoolModules::get($module);
        $record = SchoolModules::query($module, $request->user())->findOrFail($id);
        if ($module === 'announcements' && $request->user()->role === 'parent') {
            app(ParentAnnouncementController::class)->markRead($request, $record);
        }
        if ($module === 'teachers' && $request->user()->role === 'administrator') return app(TeacherManagementController::class)->show($record, app(\App\Services\TeacherManagementService::class));

        if ($module === 'classes') {
            return $this->classTimetable($request, $record);
        }

        return view('school.modules.show', compact('module', 'meta', 'record') + ['options' => SchoolModules::options($request->user(), $module)]);
    }

    public function teacherTimetable(Request $request, User $teacher)
    {
        abort_unless($teacher->role === 'teacher' && ($request->user()->role === 'administrator' || ($request->user()->role === 'teacher' && $request->user()->id === $teacher->id)), 403);
        $slots = Schedule::with('subject.schoolClass')->where('teacher_id', $teacher->id)->orderBy('starts_at')->get()->groupBy('day');

        $service = app(\App\Services\TeacherManagementService::class);
        $teacherBreaks = $service->breaks($teacher);
        $workload = $service->workload($teacher);
        $lessons = $slots->flatten();
        $request->validate(['program' => ['nullable', \Illuminate\Validation\Rule::in(\App\Models\Program::names())], 'grade' => 'nullable|string|max:255', 'class' => 'nullable|integer', 'subject' => 'nullable|integer', 'session' => 'nullable|in:Morning,Afternoon,Evening']);
        $programs = $teacher->teacher_session_programs
            ? $lessons->map(fn ($lesson) => $lesson->subject?->schoolClass?->program)->filter()->unique()->values()->all()
            : \App\Models\Program::names();
        $periods = $service->periods($teacher);
        $allowedSessions = \App\Support\ProgramSessions::for($teacher->program ?: 'Khmer');
        $scheduleSessions = collect(SchoolClass::SESSION_HOURS)->filter(function ($hours, $session) use ($teacher, $periods, $lessons, $allowedSessions) {
            $hasLessons = $lessons->contains(fn ($lesson) => $lesson->subject?->schoolClass?->session === $session);
            if (! in_array($session, $allowedSessions, true)) return $teacher->teacher_session_programs && $hasLessons;
            if ($periods->isEmpty() && ! $lessons->contains(fn ($lesson) => $lesson->subject?->schoolClass?->session)) return true;
            return $hasLessons
                || $periods->contains(function ($period) use ($hours, $session) {
                    if ($period->unavailable) return false;
                    $start = substr($period->start_time, 0, 5);
                    $end = substr($period->end_time, 0, 5);
                    return $session === 'Evening'
                        ? $end > '17:00' && $start < $hours[1]
                        : $start < ($session === 'Afternoon' ? '16:30' : $hours[1]) && $end > $hours[0];
                });
        });
        if ($teacher->teacher_session_programs) {
            $evening = $lessons->filter(fn ($lesson) => $lesson->subject?->schoolClass?->session === 'Evening');
            if ($evening->isNotEmpty()) {
                $scheduleSessions['Evening'] = [substr($evening->min('starts_at'), 0, 5), substr($evening->max('ends_at'), 0, 5)];
            }
        }
        $workingSessions = $scheduleSessions->filter(fn ($hours) =>
            $lessons->contains(fn ($lesson) => $service::overlaps($hours[0], $hours[1], $lesson->starts_at, $lesson->ends_at))
            || $periods->contains(fn ($period) => ! $period->unavailable && $service::overlaps($hours[0], $hours[1], $period->start_time, $period->end_time))
        );
        $programLessons = $lessons->filter(fn ($s) => ! $request->filled('program') || $s->subject?->schoolClass?->program === $request->input('program'));
        $filterSubjects = $programLessons->pluck('subject')->filter()->unique('id');
        $filterClasses = $filterSubjects->pluck('schoolClass')->filter()->unique('id');
        $lessons = $programLessons->filter(fn ($s) => (! $request->filled('grade') || $s->subject?->schoolClass?->name === $request->input('grade')) && (! $request->filled('class') || $s->subject?->school_class_id === $request->integer('class')) && (! $request->filled('subject') || $s->subject_id === $request->integer('subject')) && (! $request->filled('session') || $s->subject?->schoolClass?->session === $request->input('session')));
        $slots = $lessons->groupBy('day');
        if ($request->filled('program')) {
            $workload['subjects'] = $programLessons->pluck('subject.name')->filter()->unique()->values();
            $workload['classes'] = $filterClasses->values();
        }
        $scheduleTeachers = $request->user()->role === 'administrator' ? User::where('role', 'teacher')->orderBy('name')->get() : collect([$teacher]);
        $periods = $service->periods($teacher);
        $breaks = $teacherBreaks;
        return view('school.teachers.timetable', compact('teacher', 'slots', 'teacherBreaks', 'workload', 'service', 'lessons', 'periods', 'breaks', 'filterSubjects', 'filterClasses', 'scheduleTeachers', 'programs', 'scheduleSessions', 'workingSessions'));
    }

    public function teacherLessonStatus(Request $request, User $teacher)
    {
        abort_unless($teacher->role === 'teacher' && ($request->user()->role === 'administrator' || ($request->user()->role === 'teacher' && $request->user()->id === $teacher->id)), 403);
        return response()->json(app(\App\Services\TeacherManagementService::class)->availability($teacher))->header('Cache-Control', 'no-store');
    }

    public function classTimetable(Request $request, SchoolClass $schoolClass)
    {
        return app(TimetableController::class)->show($request, $schoolClass);
    }

    public function create(Request $request, string $module)
    {
        if ($module === 'assignments' && in_array($request->user()->role, ['teacher', 'administrator'], true)) {
            return app(OnlineExaminationController::class)->create($request);
        }
        $meta = SchoolModules::get($module);
        $record = new $meta['model'];
        Gate::authorize('manage', [$record, $module]);
        if ($module === 'fees') {
            if ($request->isMethod('get')) return $record->exists ? app(SchoolFinanceController::class)->invoice($request, $record->id) : app(SchoolFinanceController::class)->billing($request);
            throw ValidationException::withMessages(['finance' => 'Use invoice payments or audited adjustments. Financial history cannot be overwritten or deleted.']);
        }
        if ($module === 'teachers') return app(TeacherManagementController::class)->form();
        if ($module === 'schedules') return app(UnifiedTimetableController::class)->form($request);

        return view('school.modules.form', compact('module', 'meta', 'record') + ['options' => SchoolModules::options($request->user(), $module)]);
    }

    public function edit(Request $request, string $module, int $id)
    {
        $meta = SchoolModules::get($module);
        $record = SchoolModules::query($module, $request->user())->findOrFail($id);
        Gate::authorize('manage', [$record, $module]);
        if ($module === 'assignments' && $request->user()->role === 'teacher') {
            return app(AssignmentController::class)->index($request, $record);
        }
        if ($module === 'fees') {
            if ($request->isMethod('get')) return $record->exists ? app(SchoolFinanceController::class)->invoice($request, $record->id) : app(SchoolFinanceController::class)->billing($request);
            throw ValidationException::withMessages(['finance' => 'Use invoice payments or audited adjustments. Financial history cannot be overwritten or deleted.']);
        }
        if ($module === 'teachers') return app(TeacherManagementController::class)->form($record);
        if ($record instanceof Schedule && $record->schoolClass?->program === 'Khmer' && $record->schoolClass?->class_group_id) return app(UnifiedTimetableController::class)->form($request, $record);
        $this->authorizeTeacherGrade($request, $record);

        return view('school.modules.form', compact('module', 'meta', 'record') + ['options' => SchoolModules::options($request->user(), $module)]);
    }

    public function store(Request $request, string $module)
    {
        $meta = SchoolModules::get($module);
        $record = new $meta['model'];
        Gate::authorize('manage', [$record, $module]);
        if ($module === 'assignments' && $request->user()->role === 'teacher') {
            return app(AssignmentController::class)->save($request, $record);
        }
        if ($module === 'fees') {
            if ($request->isMethod('get')) return $record->exists ? app(SchoolFinanceController::class)->invoice($request, $record->id) : app(SchoolFinanceController::class)->billing($request);
            throw ValidationException::withMessages(['finance' => 'Use invoice payments or audited adjustments. Financial history cannot be overwritten or deleted.']);
        }
        if ($record instanceof Schedule && ($class = Subject::find($request->input('subject_id'))?->schoolClass) && $class->program === 'Khmer' && $class->class_group_id) return app(UnifiedTimetableController::class)->store($request, app(\App\Services\LessonManagementService::class));
        $data = $this->validated($request, $module, $record);
        if ($module === 'attendance') app(\App\Services\SchoolHolidayClosure::class)->ensureOpen($data['date']);
        DB::transaction(function () use ($record, $data, $module) {
            $record->fill($data);
            if (in_array($module, ['teachers', 'parents'])) {
                $record->role = $module === 'teachers' ? 'teacher' : 'parent';
            }
            if ($module === 'users') {
                $record->role = $data['role'];
            }
            if ($module === 'announcements') {
                $record->created_by = auth()->id();
            }
            if ($record instanceof Subject || $record instanceof Schedule) {
                DB::table('teacher_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
                $service = app(\App\Services\TeacherManagementService::class);
                if ($record instanceof Subject) $service->validateSubject($record);
                else $service->validateLesson(Subject::findOrFail($record->subject_id), $record);
            }
            $record->save();
            if ($record instanceof User) $record->ensureParentProfileNumber();
        });

        return redirect()->route($module === 'assignments' ? 'teacher.assignments' : 'modules.index', $module === 'assignments' ? [] : $module)
            ->with('success', 'Record created successfully.');
    }

    public function update(Request $request, string $module, int $id)
    {
        $record = SchoolModules::query($module, $request->user())->findOrFail($id);
        Gate::authorize('manage', [$record, $module]);
        if ($module === 'assignments') {
            return app(AssignmentController::class)->save($request, $record);
        }
        if ($module === 'fees') {
            if ($request->isMethod('get')) return $record->exists ? app(SchoolFinanceController::class)->invoice($request, $record->id) : app(SchoolFinanceController::class)->billing($request);
            throw ValidationException::withMessages(['finance' => 'Use invoice payments or audited adjustments. Financial history cannot be overwritten or deleted.']);
        }
        $this->authorizeTeacherGrade($request, $record);
        if ($record instanceof Schedule && $record->schoolClass?->program === 'Khmer' && $record->schoolClass?->class_group_id) return app(UnifiedTimetableController::class)->update($request, $record, app(\App\Services\LessonManagementService::class));
        $data = $this->validated($request, $module, $record);
        if ($module === 'attendance') app(\App\Services\SchoolHolidayClosure::class)->ensureOpen($data['date']);
        if ($record instanceof User && isset($data['role']) && $data['role'] !== $record->role) {
            // Linked records must be explicitly unlinked before an account changes purpose.
            if (Student::where('user_id', $record->id)->orWhere('parent_id', $record->id)->exists()
                || Subject::where('teacher_id', $record->id)->exists()
                || SchoolClass::where('teacher_id', $record->id)->exists()) {
                throw ValidationException::withMessages(['role' => 'Unlink this account from students and teaching assignments before changing its role.']);
            }
            if ($record->id === $request->user()->id) {
                throw ValidationException::withMessages(['role' => 'You cannot remove your own administrator access.']);
            }
        }
        if ($module === 'users') {
            $record->role = $data['role'];
        }
        if ($record instanceof Subject || $record instanceof Schedule) {
            app(\App\Services\TeacherManagementService::class)->locked(function () use ($record, $data) {
                $record->fill($data);
                $service = app(\App\Services\TeacherManagementService::class);
                if ($record instanceof Subject && $record->isDirty(['name', 'teacher_id', 'school_class_id'])) $service->validateSubject($record);
                if ($record instanceof Schedule) $service->validateLesson(Subject::findOrFail($record->subject_id), $record);
                $record->save();
            });
        } else $record->fill($data)->save();
        if ($record instanceof User) $record->ensureParentProfileNumber();

        return redirect()->route('modules.index', $module)->with('success', 'Record updated successfully.');
    }

    public function destroy(Request $request, string $module, int $id)
    {
        $record = SchoolModules::query($module, $request->user())->findOrFail($id);
        Gate::authorize('manage', [$record, $module]);
        if ($module === 'fees') {
            if ($request->isMethod('get')) return $record->exists ? app(SchoolFinanceController::class)->invoice($request, $record->id) : app(SchoolFinanceController::class)->billing($request);
            throw ValidationException::withMessages(['finance' => 'Use invoice payments or audited adjustments. Financial history cannot be overwritten or deleted.']);
        }
        if ($record instanceof Schedule && $record->schoolClass?->program === 'Khmer' && $record->schoolClass?->class_group_id) return app(UnifiedTimetableController::class)->cancel($request, $record, app(\App\Services\LessonManagementService::class));
        $this->authorizeTeacherGrade($request, $record);
        if ($record instanceof User && $record->id === $request->user()->id) {
            return back()->withErrors(['record' => 'You cannot delete your own account.']);
        }
        if (!($record instanceof Subject) && SchoolDependencies::hasDependents($record)) {
            return back()->withErrors(['record' => 'This record has linked school records. Reassign or remove those records before deleting it.']);
        }
        try {
            if ($record instanceof Subject) {
                DB::transaction(function () use ($record) {
                    $subjectName = mb_strtolower(trim($record->name));
                    $subjects = Subject::whereRaw('LOWER(TRIM(name)) = ?', [$subjectName])->get();
                    $subjectIds = $subjects->modelKeys();
                    Schedule::withoutGlobalScope('active')->whereIn('subject_id', $subjectIds)
                        ->whereNull('cancelled_at')->update(['cancelled_at' => now()]);
                    $subjects->each->delete();
                });
            } else {
                $record->delete();
            }
        } catch (QueryException $exception) {
            if (in_array($exception->getCode(), ['23000', '23503'], true)) {
                return back()->withErrors(['record' => 'This record is in use. Remove or reassign its dependent records first.']);
            }
            throw $exception;
        }

        return back()->with('success', $record instanceof Subject
            ? 'Subject and its class copies removed from active school pages.'
            : 'Record deleted.');
    }

    private function authorizeTeacherGrade(Request $request, $record): void
    {
        if (($record instanceof Grade && $record->examination->name === 'Monthly score')
            || ($record instanceof Examination && $record->name === 'Monthly score')) {
            throw ValidationException::withMessages(['score' => 'Manage monthly scores through Class Scores.']);
        }
        if ($request->user()->role === 'teacher' && $record instanceof Grade) {
            abort_unless(SchoolModules::subjects($request->user())->whereKey($record->examination->subject_id)->exists(), 403);
        }
    }

    private function validated(Request $request, string $module, $record): array
    {
        $rules = [];
        if ($module === 'users') {
            $rules['teacher_session_programs'] = ['sometimes', 'array'];
            $rules['teacher_session_programs.*'] = ['nullable', 'string'];
        }
        if ($module === 'announcements') {
            $rules['category'] = ['sometimes', 'required', Rule::in(array_keys(\App\Models\Announcement::CATEGORIES))];
            $rules['priority'] = ['sometimes', 'required', Rule::in(['normal', 'important'])];
        }
        $meta = SchoolModules::get($module);
        $optional = ['phone', 'notes', 'remarks', 'paid_at', 'teacher_id', 'profile_number', 'gender', 'address', 'qualification', 'hire_date', 'salary', 'status', 'program', 'session'];
        $options = SchoolModules::options($request->user(), $module);
        $administratorPasswordEdit = $module === 'users' && $record->exists && $request->user()->role === 'administrator';
        foreach ($meta['fields'] as $field => $type) {
            $rules[$field] = [in_array($field, $optional) || ($field === 'password' && $record->exists) ? 'nullable' : 'required'];
            if (is_array($type)) {
                $rules[$field][] = Rule::in($type);
            } elseif (in_array($type, ['teacher', 'class', 'student', 'subject', 'exam'])) {
                $rules[$field][] = Rule::in($options[$type]->keys()->all());
            } else {
                $rules[$field] = array_merge($rules[$field], match ($type) {
                    'number' => ['numeric', 'min:0', 'max:99999999'],
                    'email' => ['email', 'max:255', Rule::unique('users', 'email')->ignore($record->id)],
                    'date' => ['date'], 'time' => ['date_format:H:i'],
                    'password' => $administratorPasswordEdit
                        ? ['string', 'max:255']
                        : ['string', 'max:255', (in_array($module, ['parents', 'users']) && ($module === 'parents' || in_array($request->input('role'), ['student', 'parent'])) ? Password::min(3) : Password::min(10)->mixedCase()->numbers())],
                    'textarea' => ['string', 'max:10000'], default => ['string', 'max:255'],
                });
            }
        }
        if (in_array($module, ['teachers', 'parents', 'users']) && isset($rules['profile_number'])) {
            $rules['profile_number'][] = Rule::unique('users', 'profile_number')->ignore($record->id);
        }
        if (isset($rules['salary'])) {
            $rules['salary'][] = 'decimal:0,2';
        }
        if ($module === 'subjects') {
            $rules['code'][] = Rule::unique('subjects', 'code')->ignore($record->id);
        }
        if ($module === 'classes') {
            $rules['capacity'] = ['required', 'integer', 'min:1', 'max:1000'];
            $rules['section'][] = Rule::unique('school_classes')
                ->where('name', $request->input('name'))
                ->where('program', $request->input('program'))
                ->where('session', $request->input('session'))
                ->ignore($record->id);
        }
        if ($module === 'examinations') {
            $rules['name'][] = 'not_in:Monthly score';
            $rules['total_marks'] = ['required', 'integer', 'min:1', 'max:10000'];
        }
        if ($module === 'attendance') {
            $rules['date'][] = 'before_or_equal:today';
            $rules['date'][] = function ($attribute, $value, $fail) use ($request, $record) {
                if (Attendance::where('student_id', $request->input('student_id'))->whereDate('date', $value)->when($record->exists, fn ($q) => $q->where('id', '!=', $record->id))->exists()) {
                    $fail('Attendance has already been recorded for this student on this date.');
                }
            };
        }
        if ($module === 'grades') {
            $rules['marks'][] = 'decimal:0,2';
            $rules['examination_id'][] = Rule::unique('grades')->where('student_id', $request->input('student_id'))->ignore($record->id);
        }
        if ($module === 'fees') {
            $rules['paid'][] = 'lte:amount';
            $rules['amount'][] = 'decimal:0,2';
            $rules['paid'][] = 'decimal:0,2';
            $rules['paid_at'][] = 'before_or_equal:today';
            $rules['paid_at'][] = Rule::requiredIf(fn () => (float) $request->input('paid', 0) > 0);
        }
        if ($module === 'schedules') {
            $rules['ends_at'][] = 'after:starts_at';
        }
        $data = $request->validate($rules);
        if ($module === 'users') {
            if ($data['role'] !== 'teacher') {
                $data['teacher_session_programs'] = null;
            } elseif (array_key_exists('teacher_session_programs', $data)) {
                $data['teacher_session_programs'] = app(\App\Support\TeacherSessionPrograms::class)
                    ->assignments($data['teacher_session_programs'], $record->teacher_session_programs ?? []);
            }
        }
        if ($module === 'classes' && ($data['program'] ?? null) === 'Khmer' && ($data['session'] ?? null) === 'Evening') {
            throw ValidationException::withMessages(['session' => 'Khmer classes study in Morning or Afternoon only.']);
        }
        if ($module === 'classes' && ($data['program'] ?? null) === 'Chinese' && ($data['session'] ?? null) !== 'Evening') {
            throw ValidationException::withMessages(['session' => 'Chinese classes study in the Evening only.']);
        }
        if ($module === 'classes' && $record->exists && ! empty($data['session'])) {
            [$start, $end] = SchoolClass::SESSION_HOURS[$data['session']];
            $outsideSession = Schedule::where(fn ($q) => $q->where('school_class_id', $record->id)
                ->orWhereHas('subject', fn ($subject) => $subject->where('school_class_id', $record->id)))
                ->where(fn ($q) => $q->where('starts_at', '<', $start)->orWhere('ends_at', '>', $end))->exists();
            if ($outsideSession) {
                throw ValidationException::withMessages(['session' => 'Move existing lessons into the selected session hours before changing the class session.']);
            }
        }
        if ($module === 'schedules') {
            $subject = Subject::findOrFail($data['subject_id']);
            if (! TeacherTimetable::withinHours($subject, $data['starts_at'], $data['ends_at']) || TimetableConflicts::exists($subject, $data['day'], $data['starts_at'], $data['ends_at'], $data['room'], $record->id)) {
                throw ValidationException::withMessages(['starts_at' => 'Use Morning 07:00-11:00, Afternoon 13:00-17:00, or Evening 16:30-18:30 within the class session, without teacher, class or room overlaps. Chinese teachers teach in the evening only.']);
            }
        }
        if ($module === 'attendance') {
            $date = Carbon::parse($data['date']);
            if ($date->isWeekend() || $date->lt(Student::findOrFail($data['student_id'])->enrollment_date)) {
                throw ValidationException::withMessages(['date' => 'Choose a weekday on or after the student enrollment date.']);
            }
        }
        if ($record->exists && $module === 'subjects' && ((int) ($data['teacher_id'] ?? 0) !== (int) $record->teacher_id || (int) $data['school_class_id'] !== $record->school_class_id) && Schedule::where('subject_id', $record->id)->exists()) {
            $candidate = clone $record;
            $candidate->teacher_id = $data['teacher_id'] ?? null;
            $candidate->school_class_id = $data['school_class_id'];
            foreach (Schedule::where('subject_id', $record->id)->get() as $slot) {
                if (! TeacherTimetable::withinHours($candidate, $slot->starts_at, $slot->ends_at) || TimetableConflicts::exists($candidate, $slot->day, $slot->starts_at, $slot->ends_at, $slot->room, $slot->id)) {
                    throw ValidationException::withMessages(['teacher_id' => 'The teacher already has another class during this subject timetable.']);
                }
            }
        }
        if ($record->exists && $module === 'examinations' && Grade::where('examination_id', $record->id)->exists()) {
            if ((int) $data['total_marks'] !== (int) $record->total_marks) {
                throw ValidationException::withMessages(['total_marks' => 'The examination maximum is locked after scores are recorded.']);
            }
            if ((int) $data['subject_id'] !== $record->subject_id) {
                throw ValidationException::withMessages(['subject_id' => 'An examination with published results cannot be moved to another subject.']);
            }
        }
        if ($record->exists && $module === 'subjects' && (int) $data['school_class_id'] !== $record->school_class_id && Examination::where('subject_id', $record->id)->exists()) {
            throw ValidationException::withMessages(['school_class_id' => 'A subject with examinations cannot be moved to another class.']);
        }
        if ($module === 'grades') {
            $exam = Examination::with('subject')->findOrFail($data['examination_id']);
            if ($exam->name === 'Monthly score') {
                throw ValidationException::withMessages(['examination_id' => 'Manage monthly scores through Class Scores.']);
            }
            if ($record->exists && ((int) $data['student_id'] !== (int) $record->student_id || (int) $data['examination_id'] !== (int) $record->examination_id)) {
                throw ValidationException::withMessages(['examination_id' => 'A saved grade cannot be moved to another student or examination.']);
            }
            $data['academic_context'] = $record->academic_context ?? \App\Services\KhmerScoreScale::context(
                $exam->subject->schoolClass, $exam->date->toDateString(), $exam->name,
                $exam->subject->name, array_filter([$exam->subject->teacher_id])
            );
            $student = Student::findOrFail($data['student_id']);
            if (!$student->studyClasses()->where('school_classes.id', $exam->subject->school_class_id)->exists() || $data['marks'] > $exam->total_marks) {
                throw ValidationException::withMessages(['marks' => 'Choose an exam for this student’s class and marks within the examination total.']);
            }
        }
        if ($record instanceof User && ($data['program'] ?? null) === 'Chinese') {
            if (Schedule::whereHas('subject', fn ($q) => $q->where('teacher_id', $record->id))->where(fn ($q) => $q->where('starts_at', '<', '16:30')->orWhere('ends_at', '>', '18:30'))->exists()) {
                throw ValidationException::withMessages(['program' => 'Move this teacher?s lessons into the evening before selecting Chinese.']);
            }
        }
        if (($data['password'] ?? '') === '') {
            unset($data['password']);
        }

        return $data;
    }
}
