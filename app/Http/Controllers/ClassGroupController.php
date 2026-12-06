<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\Schedule;
use App\Models\User;
use App\Services\TeacherManagementService;
use App\Support\AcademicYear;
use App\Support\SchoolModules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ClassGroupController extends Controller
{
    /** @var array<string, array<string, array{0: string, 1: string}>> */
    private const PROGRAM_SESSIONS = [
        'Khmer' => [
            'Morning' => ['07:00', '11:00'],
            'Afternoon' => ['13:00', '17:00'],
        ],
        'English' => [
            'Morning' => ['07:00', '11:00'],
            'Afternoon' => ['13:00', '17:00'],
            'Evening' => ['17:30', '18:30'],
        ],
        'Chinese' => [
            'Evening' => ['17:30', '18:30'],
        ],
    ];

    public function index(Request $request): View
    {
        abort_unless(SchoolModules::canView($request->user(), 'classes'), 403);

        // Preserve the legacy class directory until normalized class groups
        // have actually been seeded. Existing installations and tests may
        // still rely on SchoolClass rows during the additive migration.
        if (! ClassGroup::query()->exists()) {
            return app(SchoolModuleController::class)->index($request, 'classes');
        }

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'program' => ['nullable', Rule::in(array_keys($this->programSessions()))],
            'grade' => ['nullable', 'integer', 'between:1,12'],
            'session' => ['nullable', Rule::in(['Morning', 'Afternoon', 'Evening'])],
            'class_days' => ['nullable', Rule::in(['weekday', 'weekend'])],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $classGroups = $this->visibleClassGroups($request->user())
            ->with([
                'teacher:id,name',
                'sessions' => fn ($query) => $query->orderBy('starts_at'),
                'bookings.classroom:id,room_number,name',
            ])
            ->withCount($this->studentCountRelations(($filters['class_days'] ?? null) === 'weekend'))
            ->when($filters['search'] ?? null, function ($query, string $search) {
                $needle = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $query->where(function ($nested) use ($needle) {
                    $nested->where('name', 'like', $needle)
                        ->orWhere('section', 'like', $needle)
                        ->orWhereHas('teacher', fn ($teacher) => $teacher->where('name', 'like', $needle));
                });
            })
            ->when($filters['program'] ?? null, fn ($query, string $program) => $query->where('program', $program))
            ->when($filters['grade'] ?? null, fn ($query, int|string $grade) => $query->where('grade', (int) $grade))
            ->when(($filters['class_days'] ?? null) === 'weekday', fn ($query) => $query
                ->where(fn ($groups) => $groups->where('class_days', 'weekday')->orWhereNull('class_days')))
            ->when(($filters['class_days'] ?? null) === 'weekend', function ($query) {
                $query->where(function ($groups) {
                    $groups->where('class_days', 'weekend')
                        ->orWhere(function ($legacy) {
                            $legacy->whereNull('class_days')
                                ->whereHas('schoolClasses.schedules', fn ($lessons) => $lessons
                                    ->forAcademicYear(AcademicYear::current())
                                    ->whereIn('day', TeacherManagementService::WEEKEND_DAYS)
                                    ->where(fn ($entries) => $entries->whereNull('entry_type')
                                        ->orWhere('entry_type', Schedule::TYPE_ACADEMIC)));
                        });
                });
            })
            ->when($filters['session'] ?? null, fn ($query, string $session) => $query->whereHas('sessions', fn ($sessions) => $sessions->where('session', $session)))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->orderByRaw("CASE program WHEN 'Khmer' THEN 1 WHEN 'English' THEN 2 WHEN 'Chinese' THEN 3 ELSE 4 END")
            ->orderBy('grade')
            ->orderBy('section')
            ->paginate(25)
            ->withQueryString();

        $programCounts = $this->visibleClassGroups($request->user())
            ->selectRaw('program, count(*) as aggregate')
            ->groupBy('program')
            ->pluck('aggregate', 'program');

        return view('school.class-groups.index', [
            'classGroups' => $classGroups,
            'programCounts' => $programCounts,
            'totalClassGroups' => $programCounts->sum(),
            'physicalClassrooms' => Classroom::count(),
        ]);
    }

    public function show(Request $request, ClassGroup $classGroup): View
    {
        abort_unless($this->visibleClassGroups($request->user())->whereKey($classGroup)->exists(), 403);

        $classDays = $classGroup->class_days ?? $request->validate([
            'class_days' => ['nullable', Rule::in(['weekday', 'weekend'])],
        ])['class_days'] ?? null;
        $days = match ($classDays) {
            'weekend' => TeacherManagementService::WEEKEND_DAYS,
            'weekday' => TeacherManagementService::DAYS,
            default => [],
        };
        $weekend = $classDays === 'weekend';

        $classGroup->load([
            'teacher:id,name,email',
            'sessions' => fn ($query) => $query->orderBy('starts_at'),
            'bookings' => fn ($query) => $query
                ->with(['classroom:id,room_number,name', 'teacher:id,name', 'classSession'])
                ->when($days, fn ($bookings) => $bookings->whereIn('day_of_week', $days))
                ->orderBy('day_of_week')
                ->orderBy('starts_at'),
            'schoolClasses',
        ])->loadCount($this->studentCountRelations($weekend));

        $weekendLessons = collect();
        if ($weekend) {
            $weekendLessons = Schedule::query()
                ->whereIn('school_class_id', $classGroup->schoolClasses->modelKeys())
                ->forAcademicYear(AcademicYear::current())
                ->whereIn('day', $days)
                ->where(fn ($entries) => $entries->whereNull('entry_type')
                    ->orWhere('entry_type', Schedule::TYPE_ACADEMIC))
                ->with(['schoolClass', 'subject', 'teacher', 'classroom'])
                ->orderBy('day')->orderBy('starts_at')->get();
        }

        return view('school.class-groups.show', compact('classGroup', 'classDays', 'weekend', 'weekendLessons'));
    }

    private function studentCountRelations(bool $weekend): array
    {
        // Unlabeled groups can have weekend lessons, but their enrollments belong to the weekday group.
        return $weekend
            ? ['students' => fn ($students) => $students->where('class_groups.class_days', 'weekend')]
            : ['students'];
    }

    public function create(): View
    {
        return view('school.class-groups.form', [
            'classGroup' => new ClassGroup(['capacity' => 30, 'status' => 'active']),
            'programSubjects' => \App\Models\Subject::with('schoolClass:id,program')->whereHas('schoolClass')->orderBy('id')->get()
                ->groupBy(fn ($subject) => $subject->schoolClass->program)
                ->map(fn ($subjects) => $subjects->pluck('name')->unique()->values()),
            'teachers' => $this->teachers(),
            'programSessions' => $this->programSessions(),
        ]);
    }

    public function store(Request $request): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $attributes = $this->validated($request);
        $attributes['class_days'] ??= 'weekday';
        $curriculum = $request->validate(['curriculum' => 'nullable|string|max:5000']);
        $classGroup = \Illuminate\Support\Facades\DB::transaction(function () use ($attributes, $curriculum) {
            $classGroup = ClassGroup::create($attributes);
            $this->syncSessions($classGroup);
            $names = collect(preg_split('/\r\n|\r|\n/', $curriculum['curriculum'] ?? ''))->map(fn ($name) => trim($name))->filter()->unique();
            foreach ($classGroup->sessions as $session) {
                $class = $classGroup->schoolClasses()->create([
                    'name' => $classGroup->name, 'section' => $classGroup->section ?? '',
                    'program' => $classGroup->program, 'session' => $session->session,
                    'teacher_id' => $classGroup->teacher_id,
                ]);
                foreach ($names as $name) {
                    $class->subjects()->create(['name' => $name, 'code' => (string) \Illuminate\Support\Str::uuid()]);
                }
                if ($class->program === 'Khmer' && app(\App\Services\KhmerCurriculumService::class)->profileFor($class)) app(\App\Services\KhmerCurriculumService::class)->configure($class);
            }
            return $classGroup;
        });

        if ($request->expectsJson()) {
            $planner = app(\App\Services\ClassroomSetupService::class)->formData();
            return response()->json(['classes' => $planner['plannerClasses']->filter(fn ($class) => $class['class_group_id'] === $classGroup->id)->values()], 201);
        }
        return redirect()->route('class-groups.show', $classGroup)
            ->with('success', "{$classGroup->display_name} was created with its study sessions.");
    }

    public function edit(ClassGroup $classGroup): View
    {
        $classGroup->load('sessions');

        return view('school.class-groups.form', [
            'classGroup' => $classGroup,
            'subjectSwaps' => $classGroup->program === 'Khmer' ? app(\App\Services\KhmerSubjectSwapService::class)->formData($classGroup) : [],
            'swapClasses' => ClassGroup::where('program', $classGroup->program)->whereKeyNot($classGroup->id)
                ->whereNotNull('teacher_id')->with(['teacher', 'bookings.classroom', 'schoolClasses.schedules.classroom'])
                ->orderBy('name')->get(),
            'teachers' => $this->teachers(),
            'programSessions' => $this->programSessions(),
        ]);
    }

    public function update(Request $request, ClassGroup $classGroup): RedirectResponse
    {
        $attributes = $this->validated($request, $classGroup);

        if ($attributes['program'] !== $classGroup->program && $classGroup->bookings()->exists()) {
            throw ValidationException::withMessages([
                'program' => 'Remove or reassign this class group\'s classroom bookings before changing its academic program.',
            ]);
        }

        app(\App\Services\TeacherManagementService::class)->locked(function () use ($classGroup, $attributes) {
            if ($classGroup->program === 'Japan' && $attributes['program'] === 'Japan') {
                app(\App\Services\JapanClassTeacherService::class)->assign($classGroup,
                    isset($attributes['teacher_id']) ? (int) $attributes['teacher_id'] : null);
            } elseif ($classGroup->program !== 'Khmer' && $classGroup->program === $attributes['program']
                && ! empty($attributes['teacher_id']) && (int) $attributes['teacher_id'] !== (int) $classGroup->teacher_id) {
                app(\App\Services\ClassTeacherSwapService::class)->replace($classGroup,
                    $classGroup->teacher_id ? (int) $classGroup->teacher_id : null, (int) $attributes['teacher_id']);
            }
            $classGroup->update($attributes);
            $this->syncSessions($classGroup, createMissing: $classGroup->wasChanged('program'));
            if ($classGroup->program === 'Khmer') foreach ($classGroup->schoolClasses()->get() as $cohort) {
                if (app(\App\Services\KhmerCurriculumService::class)->profileFor($cohort)) app(\App\Services\KhmerCurriculumService::class)->configure($cohort);
            }
        });

        return redirect()->route('class-groups.show', $classGroup)
            ->with('success', "{$classGroup->display_name} was updated.");
    }

    public function swapTeacher(Request $request, ClassGroup $classGroup): RedirectResponse
    {
        $data = $request->validate([
            'swap_class_group_id' => ['required', 'integer', 'exists:class_groups,id'],
            'source_teacher_id' => ['required', 'integer'],
            'target_teacher_id' => ['required', 'integer'],
        ]);
        $target = ClassGroup::findOrFail($data['swap_class_group_id']);
        $lessonsMoved = app(\App\Services\ClassTeacherSwapService::class)->swap($classGroup, $target,
            (int) $data['source_teacher_id'], (int) $data['target_teacher_id']);

        return redirect()->route('class-groups.edit', $classGroup)
            ->with('success', "Class teachers were swapped between {$classGroup->display_name} and {$target->display_name}. "
                .trans_choice('{0} There were no scheduled lessons assigned directly to either teacher in these classes.|{1} :count scheduled lesson was transferred.|[2,*] :count scheduled lessons were transferred.', $lessonsMoved));
    }

    public function swapSubjectTeacher(Request $request, ClassGroup $classGroup): RedirectResponse
    {
        $data = $request->validate([
            'source_subject_id' => 'required|integer', 'target_subject_id' => 'required|integer',
            'source_teacher_id' => 'required|integer', 'target_teacher_id' => 'required|integer',
        ]);
        app(\App\Services\KhmerSubjectSwapService::class)->swap($classGroup,
            (int) $data['source_subject_id'], (int) $data['target_subject_id'],
            (int) $data['source_teacher_id'], (int) $data['target_teacher_id']);
        return redirect()->route('class-groups.edit', $classGroup)->with('success', 'Subject teachers were swapped.');
    }

    public function destroy(ClassGroup $classGroup): RedirectResponse
    {
        if ($classGroup->students()->exists() || $classGroup->bookings()->exists() || $classGroup->schoolClasses()->exists()) {
            throw ValidationException::withMessages([
                'class_group' => 'This class group is linked to students, legacy class records, or classroom bookings and cannot be deleted.',
            ]);
        }

        $name = $classGroup->display_name;
        $classGroup->delete();

        return redirect()->route('class-groups.index')->with('success', "{$name} was deleted.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?ClassGroup $classGroup = null): array
    {
        $attributes = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'grade' => ['required', 'integer', 'between:1,12'],
            'stream' => ['nullable', Rule::in(['science', 'social_science'])],
            'section' => ['nullable', 'string', 'max:5'],
            'program' => ['required', Rule::in(array_keys($this->programSessions()))],
            'class_days' => ['sometimes', 'required', Rule::in(['weekday', 'weekend']), Rule::prohibitedIf($classGroup !== null)],
            'teacher_id' => [
                'nullable',
                Rule::exists('users', 'id')->where('role', 'teacher'),
            ],
            'capacity' => ['required', 'integer', 'between:1,500'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ]);
        if (! empty($attributes['teacher_id'])) {
            $teacher = User::find($attributes['teacher_id']);
            if (! $teacher || ! in_array($attributes['program'], $teacher->teachingPrograms(), true)) {
                throw ValidationException::withMessages(['teacher_id' => __('Choose a teacher assigned to this program.')]);
            }
        }

        $attributes['stream'] = $attributes['grade'] >= 11 ? ($attributes['stream'] ?? $classGroup?->stream ?? ClassGroup::assignedStream($attributes['program'], (int) $attributes['grade'], $attributes['section'] ?? null)) : null;
        if ($attributes['grade'] >= 11 && ! $classGroup && ! $attributes['stream']) {
            throw ValidationException::withMessages(['stream' => 'Choose Science Stream or Social Science Stream for Grade 11 or 12.']);
        }
        $attributes['name'] = trim($attributes['name']);
        $attributes['section'] = filled($attributes['section'] ?? null)
            ? strtoupper(trim($attributes['section']))
            : null;

        $classDays = $attributes['class_days'] ?? $classGroup?->class_days ?? 'weekday';
        if ($attributes['program'] === 'Khmer') {
            if ($classDays === 'weekend') {
                throw ValidationException::withMessages(['class_days' => 'Khmer classes run Monday to Friday only.']);
            }
            if ($attributes['grade'] < 7 || ! in_array($attributes['section'], range('A', 'Z'), true)) {
                throw ValidationException::withMessages([
                    'section' => 'Khmer class groups must use Grades 7–12 and a section from A to Z.',
                ]);
            }
        } elseif ($attributes['section'] !== null) {
            throw ValidationException::withMessages([
                'section' => "{$attributes['program']} has one class identity per grade, so the section must be empty.",
            ]);
        }

        $duplicate = ClassGroup::query()
            ->where('program', $attributes['program'])
            ->whereRaw("COALESCE(class_days, 'weekday') = ?", [$classDays])
            ->where('grade', $attributes['grade'])
            ->where(function ($query) use ($attributes) {
                $attributes['section'] === null
                    ? $query->whereNull('section')
                    : $query->where('section', $attributes['section']);
            })
            ->when($classGroup, fn ($query) => $query->whereKeyNot($classGroup->getKey()))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'name' => 'That program, grade, and section already identify an existing class group.',
            ]);
        }

        $existingClass = \App\Models\SchoolClass::where('name', $attributes['name'])
            ->where('section', $attributes['section'] ?? '')
            ->where('program', $attributes['program'])
            ->whereIn('session', array_keys($this->programSessions()[$attributes['program']]))
            ->when($classGroup, fn ($query) => $query->where(fn ($other) => $other->whereNull('class_group_id')->orWhere('class_group_id', '!=', $classGroup->id)))
            ->exists();
        if ($existingClass) {
            throw ValidationException::withMessages([
                'name' => 'A class named '.$attributes['name'].' already exists for this program and study session. Select the existing class or enter a different class name.',
            ]);
        }

        return $attributes;
    }

    private function programSessions(): array
    {
        $sessions = [];
        foreach (\App\Models\Program::sessionMap() as $program => $names) {
            foreach ($names as $name) {
                $hours = config('classrooms.program_session_hours.'.$program.'.'.$name, config('classrooms.sessions.'.$name));
                $sessions[$program][$name] = [$hours['starts_at'], $hours['ends_at']];
            }
        }
        return $sessions;
    }

    private function syncSessions(ClassGroup $classGroup, bool $createMissing = true): void
    {
        $sessions = $this->programSessions()[$classGroup->program];

        foreach ($sessions as $session => [$startsAt, $endsAt]) {
            $existing = $classGroup->sessions()->where('session', $session)->first();
            $hours = ['starts_at' => $startsAt, 'ends_at' => $endsAt];
            if ($existing) {
                $existing->update($hours);
            } elseif ($createMissing) {
                $classGroup->sessions()->create(['session' => $session] + $hours);
            }
        }

        $obsolete = $classGroup->sessions()->whereNotIn('session', array_keys($sessions))->get();
        foreach ($obsolete as $classSession) {
            if (! $classSession->bookings()->exists()) {
                $classSession->delete();
            }
        }
    }

    private function teachers()
    {
        $assignments = collect();
        $groups = ClassGroup::with(['schoolClasses.subjects', 'schoolClasses.schedules', 'bookings'])->get();
        foreach ($groups as $group) {
            $teacherIds = collect([$group->teacher_id])->merge($group->bookings->pluck('teacher_id'));
            foreach ($group->schoolClasses as $class) {
                $teacherIds = $teacherIds->push($class->teacher_id)->merge($class->subjects->pluck('teacher_id'))->merge($class->schedules->pluck('teacher_id'));
            }
            foreach ($teacherIds->filter()->unique() as $teacherId) {
                $assignments->push(['teacher_id' => $teacherId, 'class_group_id' => $group->id, 'name' => $group->name]);
            }
        }
        return User::query()
            ->where('role', 'teacher')
            ->where(function ($query) {
                $query->whereNull('status')->orWhere('status', 'active');
            })
            ->orderBy('name')
            ->get(['id', 'name', 'program', 'teacher_session_programs'])
            ->each(fn ($teacher) => $teacher->setAttribute('class_assignments', $assignments->where('teacher_id', $teacher->id)->values()));
    }

    private function visibleClassGroups(User $user)
    {
        $query = ClassGroup::query();

        return match ($user->role) {
            'administrator' => $query,
            'teacher' => $query->where(function ($assigned) use ($user) {
                $assigned->where('teacher_id', $user->id)
                    ->orWhereHas('bookings', fn ($bookings) => $bookings->where('teacher_id', $user->id));
            }),
            'student' => $query->whereHas('students', fn ($students) => $students->where('students.user_id', $user->id)),
            'parent' => $query->whereHas('students', fn ($students) => $students->where('students.parent_id', $user->id)),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
