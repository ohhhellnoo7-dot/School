<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\CurriculumProfile;
use App\Models\Examination;
use App\Models\Grade;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\KhmerHomerooms;
use App\Services\KhmerScoreScale;
use App\Services\MonthlyAttendanceScores;
use App\Services\MonthlyHomeworkScores;
use App\Services\MonthlyStandings;
use App\Support\AcademicYear;
use App\Support\SchoolModules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TeacherScoresController extends Controller
{
    private const LANGUAGE_ACTIVITIES = [
        'homework' => 'Homework',
        'spelling_class' => 'Spelling Bee (In Class)',
        'spelling_home' => 'Spelling Bee (At Home)',
        'hygiene' => 'Hygiene',
    ];

    private function classes(User $teacher, ?int $classId = null)
    {
        $homes = collect();
        $query = SchoolClass::query()->when($classId !== null, fn ($q) => $q->whereKey($classId));
        if ($teacher->role !== 'administrator') {
            abort_unless($teacher->role === 'teacher', 403);
            $homes = ClassGroup::currentHomeroomsFor($teacher)->pluck('id');
            $taught = app(KhmerHomerooms::class)->taughtClasses($teacher)->select('school_classes.id');
            $query->where(fn ($q) => $q->whereIn('id', $taught)->orWhereIn('class_group_id', $homes)
                ->orWhere(fn ($rooms) => $rooms->where('program', '!=', 'Khmer')
                    ->where(fn ($assigned) => $assigned->where('teacher_id', $teacher->id)
                        ->orWhereHas('classGroup', fn ($groups) => $groups->active()->where('teacher_id', $teacher->id)))));
        }
        return $query
            ->with(['classGroup.teacher', 'teacher'])->withCount('students')->get()
            ->filter(function ($room) use ($homes, $teacher) {
                $room->isHome = $homes->contains($room->class_group_id);
                $room->singleTeacher = $room->program && $room->program !== 'Khmer';
                if (!$room->singleTeacher) return true;

                $group = $room->classGroup;
                $owner = $room->sessionTeacher();
                if (!$owner && !$room->teacher_id && !$group?->teacher_id) {
                    $ids = $room->timetableOwner()->subjects()->forTeaching()->whereNotNull('teacher_id')
                        ->distinct()->pluck('teacher_id');
                    if ($ids->count() === 1) $owner = User::find($ids->first());
                }
                $room->setRelation('scoreTeacher', $owner);
                return $teacher->role === 'administrator' || $owner?->id === $teacher->id;
            })
            ->sortBy(function (SchoolClass $room) {
                $grade = KhmerScoreScale::grade($room);
                return [$grade ?? PHP_INT_MAX, $room->section, $room->name, $room->session, $room->id];
            })->keyBy('id');
    }

    public function homeroomResults(Request $request)
    {
        $request->validate(['class'=>'sometimes|integer', 'month'=>'sometimes|date_format:Y-m', 'search'=>'nullable|string|max:120']);
        $teacher = $request->user();
        $admin = $teacher->role === 'administrator';
        $classes = $this->classes($teacher);
        if (!$admin) $classes = $classes->where('isHome', true);
        $room = $request->has('class') ? $classes->get($request->integer('class')) : $classes->first();
        abort_if($request->has('class') && !$room, 403);
        $month = $request->input('month', today(config('classrooms.timezone'))->format('Y-m'));
        $search = trim((string) $request->input('search'));
        $students = $results = collect();
        if ($room) {
            $sheet = $this->sheet($room, $teacher, $month, true);
            $results = MonthlyStandings::forSheet($sheet)['results'];
            $students = $sheet['students']->filter(fn ($student) => $search === ''
                || mb_stripos($student->name.' '.$student->student_number, $search) !== false);
        }

        return view('school.homeroom-results', compact('admin', 'classes', 'room', 'month', 'search', 'students', 'results'));
    }

    private function sheet(SchoolClass $room, User $teacher, string $month, bool $readOnly = false)
    {
        $students = $room->students()->orderBy('students.name')->get()->keyBy('id');
        $subjects = $room->subjects()->forTeaching()->orderBy('name')->get();
        if ($subjects->isEmpty() && $room->shared_timetable_class_id) {
            $subjects = $room->timetableOwner()->subjects()->forTeaching()->orderBy('name')->get();
        }
        $subjects->load('teacher:id,name');
        $timetableTeachers = Schedule::forAcademicYear(AcademicYear::current())
            ->where('school_class_id', $room->timetableOwnerId())
            ->whereIn('subject_id', $subjects->whereNull('teacher_id')->modelKeys())
            ->with('teacher:id,name')->get(['subject_id', 'teacher_id'])->groupBy('subject_id');
        $scheduled = Schedule::forTeachingTimetable($teacher)->forAcademicYear(AcademicYear::current())
            ->where('school_class_id', $room->timetableOwnerId())->pluck('subject_id');
        $records = Examination::where(fn ($q) => $q->whereIn('subject_id', $subjects->modelKeys())
                ->orWhere(fn ($saved) => $saved->where('score_class_id', $room->id)->where('name', 'Monthly score')))
            ->where(fn ($q) => $q->whereNull('score_class_id')->orWhere('score_class_id', $room->id))
            ->where('date', '>=', $month.'-01')
            ->where('date', '<', \Carbon\CarbonImmutable::parse($month.'-01')->addMonth()->toDateString())
            ->orderByDesc('date')->orderByDesc('id')->get();
        $grades = Grade::whereIn('examination_id', $records->modelKeys())
            ->whereIn('student_id', $students->keys())->get()->keyBy(fn ($g) => $g->examination_id.'.'.$g->student_id);
        // The same subject ID may have been renamed after marks were saved.
        $savedNames = $grades->filter(fn ($g) => isset($g->academic_context['subject']))
            ->mapWithKeys(fn ($g) => [$g->examination_id => $g->academic_context['subject']]);
        $exams = $records->groupBy('subject_id');
        $frozen = $records->first(fn ($exam) => $exam->score_scheme !== null)?->score_scheme;
        $scale = $frozen === null ? KhmerScoreScale::forRoom($room) : null;
        $limits = $frozen ?? [];
        $languageProgram = in_array($room->program, ['English', 'Chinese', 'Japan'], true);
        $columns = [];
        foreach ($subjects as $subject) {
            $teacherName = $subject->teacher?->name ?? $timetableTeachers->get($subject->id, collect())
                ->pluck('teacher.name')->filter()->unique()->sort()->implode(', ');
            $teachers = $subject->teacher_id ? [$subject->teacher_id] : $timetableTeachers->get($subject->id, collect())
                ->pluck('teacher_id')->filter()->unique()->values()->all();
            $editable = $room->singleTeacher || $teacher->role === 'administrator' || (int) $subject->teacher_id === $teacher->id
                || (!$subject->teacher_id && $scheduled->contains($subject->id));
            if ($room->singleTeacher) {
                $teacherName = $room->scoreTeacher?->name;
                $teachers = $room->scoreTeacher ? [$room->scoreTeacher->id] : [];
            }
            $items = $exams->get($subject->id, collect());
            $monthly = $items->first(fn ($exam) => $exam->name === 'Monthly score'
                && $exam->date->format('Y-m') === $month
                && $savedNames->get($exam->id, $subject->name) === $subject->name);
            $key = 'subject'.$subject->id;
            $name = KhmerScoreScale::subjectName($subject->name);
            $max = (int) ($monthly?->total_marks ?? $frozen[$key] ?? $scale[$name] ?? ($languageProgram ? 10 : 100));
            if ($frozen === null && ($scale === null || isset($scale[$name]))) {
                $limits[$key] = $max;
            }
            $columns[$key] = [
                'teachers' => $teachers,
                'teacher' => $teacherName ?: 'Unassigned',
                'name' => $subject->name, 'label' => 'Monthly score', 'editable' => $editable,
                'subject' => $subject->id, 'exam' => $monthly?->id, 'max' => $max,
            ];
            foreach ($items as $exam) {
                if ($exam->name === 'Monthly score') continue;
                $columns['exam'.$exam->id] = [
                    'teachers' => $teachers, 'date' => $exam->date->toDateString(), 'type' => $exam->name,
                    'teacher' => $columns[$key]['teacher'],
                    'name' => $subject->name, 'label' => $exam->name.' · '.$exam->date->format('M j, Y'),
                    'editable' => $editable, 'exam' => $exam->id, 'max' => $exam->total_marks,
                ];
            }
        }
        $marks = [];
        if ($languageProgram) {
            foreach (self::LANGUAGE_ACTIVITIES as $key => $name) {
                if ($key === 'homework') continue;
                $columns[$key] = [
                    'teacher' => $room->scoreTeacher?->name ?? 'Unassigned', 'name' => $name, 'label' => 'Monthly score',
                    'editable' => true, 'max' => 10, 'exam' => null,
                ];
                $limits[$key] ??= 10;
            }
            $activities = DB::table('english_activity_scores')->where('school_class_id', $room->id)
                ->where('month', $month.'-01')->whereIn('student_id', $students->keys())->get();
            foreach ($activities as $activity) {
                if ($activity->activity === 'homework') continue;
                $marks[$activity->student_id][$activity->activity] = $activity->marks;
            }
        }
        $columns['homework'] = [
            'teacher' => 'Homeroom', 'name' => 'Homework', 'max' => 10, 'exam' => null,
            'editable' => !$readOnly && $teacher->role === 'teacher' && $room->isHome,
            'label' => 'Monthly homework score set by the homeroom teacher. Defaults to the assignment average.',
        ];
        if ($languageProgram) $limits['homework'] = 10;
        // Preserve the stored subject scheme. Apply the automatic components exactly once.
        $scheme = $limits;
        $limits['homework'] = $limits['attendance'] = 10;
        $homeworkReport = app(MonthlyHomeworkScores::class)->report($room, $students->modelKeys(), $month, !$readOnly && $teacher->role === 'administrator');
        foreach ($homeworkReport['marks'] as $id => $mark) {
            $marks[$id]['homework'] = $mark;
        }
        $calculator = app(MonthlyAttendanceScores::class);
        $rules = $calculator->rules($month);
        $attendanceData = $calculator->calculate($room, $students, $month, $rules);
        // Older attendance policies may have a different starting balance.
        $attendanceData['attendance'] = $attendanceData['attendance']->map(
            fn ($score) => round($score * 10 / $rules['start'], 2)
        );
        $columns['attendance'] = [
            'teacher'=>'Automatic', 'name'=>'Attendance', 'label'=>'Automatic attendance score',
            'editable'=>false, 'max'=>10, 'exam'=>null,
        ];

        $layout = collect($columns)->map(fn ($col) => [
            $col['name'], $col['teacher'], $col['teachers'] ?? [], $col['editable'], $col['max'],
        ]);
        ksort($limits);
        $version = hash('sha256', json_encode([$layout, $limits, $students->modelKeys()], JSON_THROW_ON_ERROR));
        foreach ($columns as $key => $column) {
            if (!$column['exam']) continue;
            foreach ($students as $id => $student) {
                $marks[$id][$key] = $grades->get($column['exam'].'.'.$id)?->marks;
            }
        }
        return compact('students', 'columns', 'limits', 'scheme', 'grades', 'marks', 'version', 'homeworkReport') + $attendanceData;
    }

    private function canHold(SchoolClass $room, User $teacher): bool
    {
        return $teacher->role === 'teacher' && $room->classGroup?->status === 'active'
            && $room->classGroup->program === $room->program
            && ($room->singleTeacher
                ? in_array($room->program, ClassGroup::CLASS_TEACHER_PROMOTIONS, true) && $room->teacher_id == $teacher->id
                : $room->isHome);
    }

    public function hold(Request $request, int $class)
    {
        $input = $request->validate(['student' => 'required|integer', 'hold' => 'required|boolean', 'year' => 'required|string']);
        abort_unless($input['year'] === AcademicYear::current(), 409);
        DB::transaction(function () use ($request, $class, $input) {
            $group = SchoolClass::findOrFail($class)->class_group_id;
            ClassGroup::whereKey($group)->lockForUpdate()->firstOrFail();
            $room = $this->classes($request->user(), $class)->get($class);
            abort_unless($room && $this->canHold($room, $request->user()), 403);
            $student = $room->students()->whereKey($input['student'])->where('students.status', 'active')
                ->lockForUpdate()->first();
            abort_unless($student, 403);
            $key = ['student_id' => $student->id, 'academic_year' => $input['year'], 'program' => $room->program];
            $query = DB::table('student_promotions')->where($key);
            $decision = $query->value('decision');
            abort_if($decision && $decision !== 'hold', 409);
            if ($input['hold'] && !$decision) {
                $sources = $student->studyClasses()->where('program', $room->program)->pluck('school_classes.id');
                DB::table('student_promotions')->insert($key + [
                    'decision' => 'hold', 'source_classes' => $sources->toJson(), 'destination_classes' => '[]',
                    'decided_by' => $request->user()->id, 'decided_at' => now(),
                ]);
            } elseif (!$input['hold'] && $decision) {
                $query->where('decision', 'hold')->delete();
            }
        });

        return response()->json(['held' => (bool) $input['hold']]);
    }

    public function index(Request $request)
    {
        $request->validate(['class' => 'sometimes|integer', 'month' => 'sometimes|date_format:Y-m']);
        $currentMonth = today(config('classrooms.timezone'))->format('Y-m');
        $month = $request->input('month', $currentMonth);
        $rollover = $request->expectsJson() && $request->boolean('follow_month') && $month < $currentMonth;
        if ($rollover) $month = $currentMonth;
        $classes = $this->classes($request->user(), $request->has('class') ? $request->integer('class') : null);
        $room = $classes->get($request->integer('class'));
        abort_if($request->has('class') && !$room, 403);
        $data = compact('classes', 'room', 'month', 'currentMonth');
        if ($room) {
            $data += $this->sheet($room, $request->user(), $month);
            $data += MonthlyStandings::forSheet($data);
            $data['promotionYear'] = AcademicYear::current();
            $data['holds'] = null;
            if ($this->canHold($room, $request->user())) {
                $active = $data['students']->where('status', 'active')->modelKeys();
                $decisions = DB::table('student_promotions')->where('program', $room->program)
                    ->where('academic_year', $data['promotionYear'])->whereIn('student_id', $active)
                    ->pluck('decision', 'student_id');
                $data['holds'] = collect($active)->reject(fn ($id) => in_array($decisions->get($id), ['promoted', 'graduated'], true))
                    ->mapWithKeys(fn ($id) => [$id => $decisions->get($id) === 'hold']);
            }
            if (!$rollover && $request->expectsJson() && $request->input('version', $data['version']) === $data['version']) {
                $rows = [];
                foreach ($data['students'] as $id => $student) {
                    $rows[$id] = $data['marks'][$id] ?? [];
                    if (isset($data['columns']['attendance'])) {
                        $rows[$id]['attendance'] = $data['attendance'][$id];
                    }
                }
                $snapshot = ['rows'=>$rows, 'columns'=>array_keys($data['columns']), 'version'=>$data['version'], 'holds'=>$data['holds']];
                $snapshot['homeworkReport'] = $data['homeworkReport'];
                $snapshot['results'] = $data['results'];
                $snapshot['summary'] = $data['summary'];
                if (!$request->boolean('history')) {
                    return response()->json($snapshot)->header('Cache-Control', 'private, no-store');
                }
            }
            $data['students']->load('user');
            // Saved marks become history at the school calendar boundary, independent of the viewed month.
            $cutoff = $currentMonth.'-01';
            $months = DB::table('examinations')->where('score_class_id', $room->id)
                ->where('name', 'Monthly score')->where('date', '<', $cutoff)->select('date as month');
            foreach (['english_activity_scores', 'attendance_scores'] as $table) {
                $months->union(DB::table($table)->where('school_class_id', $room->id)
                    ->where('month', '<', $cutoff)->select('month'));
            }
            $homework = app(MonthlyHomeworkScores::class);
            $monthColumn = $room->homework_month_policy === 'created' ? 'created_at' : 'due_date';
            $months->union($homework->assignments($room)->where($monthColumn, '<', $cutoff)->select($monthColumn.' as month'));
            $months->union(DB::table('homework_finalizations')->where('school_class_id', $room->id)
                ->where('month', '<', $cutoff)->select('month'));
            $data['historyMonths'] = $months->pluck('month')->map(fn ($date) => substr($date, 0, 7))
                ->unique()->sortDesc()->values();
            $historyMonth = $data['historyMonths']->containsStrict($month) ? $month : $data['historyMonths']->first();
            $data['historyMonth'] = $historyMonth;
            $data['historyExtras'] = collect();
            if ($historyMonth) {
                $historicalHomework = $historyMonth === $month
                    ? collect($data['marks'])->map(fn ($row) => $row['homework'] ?? null)->filter(fn ($mark) => $mark !== null)
                    : $homework->calculate($room, $data['students']->modelKeys(), $historyMonth);
                foreach ($historicalHomework as $id => $mark) {
                    $data['historyExtras']->push((object) ['student_id'=>$id, 'label'=>'Homework', 'marks'=>$mark]);
                }
                foreach (['english_activity_scores', 'attendance_scores'] as $table) {
                    $saved = DB::table($table)->where('school_class_id', $room->id)
                        ->whereIn('student_id', $data['students']->keys())->where('month', $historyMonth.'-01')->get();
                    if ($table === 'attendance_scores' && $saved->isNotEmpty()) {
                        $calculator = app(MonthlyAttendanceScores::class);
                        $historical = $historyMonth === $month ? $data['attendance']
                            : $calculator->calculate($room, $data['students'], $historyMonth, $calculator->rules($historyMonth))['attendance'];
                    }
                    foreach ($saved as $row) {
                        if (($row->activity ?? null) === 'homework') continue;
                        if ($table === 'attendance_scores') {
                            $row->marks = $historical[$row->student_id];
                        }
                        $row->label = isset($row->activity) ? self::LANGUAGE_ACTIVITIES[$row->activity] : 'Attendance';
                        $data['historyExtras']->push($row);
                    }
                }
            }
            $data['history'] = !$historyMonth ? collect() : Grade::whereIn('student_id', $data['students']->keys())
                ->whereHas('examination', fn ($q) => $q->where('score_class_id', $room->id)
                    ->where('name', 'Monthly score')->whereDate('date', $historyMonth.'-01'))
                ->latest('updated_at')->orderByDesc('id')->get();
            $data['historyTeachers'] = User::whereIn('id', $data['history']
                ->flatMap(fn ($grade) => $grade->academic_context['assigned_teacher_ids'] ?? [])->unique())
                ->pluck('name', 'id');
            if (isset($snapshot)) {
                $snapshot['history'] = view('school.score-history', $data)->render();
                return response()->json($snapshot)->header('Cache-Control', 'private, no-store');
            }
            if ($request->expectsJson()) {
                return response()->json(['sheet'=>view('school.score-sheet', $data)->render(), 'rollover'=>$rollover])
                    ->header('Cache-Control', 'private, no-store');
            }
        } elseif ($request->user()->role === 'administrator') {
            $data['attendanceRules'] = app(MonthlyAttendanceScores::class)->rules($month);
            $data['profiles'] = KhmerScoreScale::profiles();
            $data['profile'] = $request->validate(['profile' => ['sometimes', Rule::in(array_keys($data['profiles']))]])['profile'] ?? 7;
            $data['maxima'] = KhmerScoreScale::maxima($data['profiles'][$data['profile']]);
        }
        if (!$room) {
            $data['recentNotices'] = SchoolModules::query('announcements', $request->user())
                ->whereBetween('published_at', [today()->startOfWeek(), today()->endOfDay()])->count();
            $current = (int) substr(AcademicYear::current(), 0, 4);
            $years = [$current => []];
            $dates = Examination::whereIn('score_class_id', $classes->keys())
                ->where('name', 'Monthly score')->orderBy('date')->get(['score_class_id', 'date']);
            foreach ($dates as $exam) {
                $years[$exam->date->year][$exam->score_class_id] = $exam->date->format('Y-m');
            }
            krsort($years);
            $year = $request->integer('year', $current);
            abort_unless(isset($years[$year]), 404);
            if ($year !== $current) {
                $data['classes'] = $classes->only(array_keys($years[$year]));
            }
            $data += compact('years', 'year', 'current');
        }
        return view('school.teacher-scores', $data);
    }

    public function homework(Request $request, int $class, MonthlyHomeworkScores $scores)
    {
        $input = $request->validate([
            'action'=>'required|in:policy,finalize,correct',
            'month'=>'required|date_format:Y-m',
            'policy'=>'required_if:action,policy|in:deadline,created',
            'revision'=>'required_unless:action,policy|integer|min:0',
            'reason'=>'required_if:action,correct|nullable|string|max:500',
        ]);
        DB::transaction(function () use ($class, $scores, $input, $request) {
            $room = SchoolClass::lockForUpdate()->findOrFail($class);
            if ($input['action'] === 'policy') {
                $room->update(['homework_month_policy'=>$input['policy']]);
                return;
            }
            $month = $input['month'];
            $latest = DB::table('homework_finalizations')->where('school_class_id', $class)
                ->where('month', $month.'-01')->max('id');
            abort_if((int) $latest !== (int) $input['revision'] || (bool) $latest !== ($input['action'] === 'correct'),
                409, 'The homework result changed. Review it again.');
            $report = $scores->live($room, $room->students()->pluck('students.id')->all(), $month);
            DB::table('homework_finalizations')->insert([
                'school_class_id'=>$class, 'month'=>$month.'-01', 'created_at'=>now(),
                'administrator_id'=>$request->user()->id, 'reason'=>$input['reason'] ?? 'Finalized',
                'report'=>json_encode($report, JSON_THROW_ON_ERROR),
            ]);
        });
        return back()->with('success', 'Homework settings and results updated.');
    }

    public function attendanceRules(Request $request)
    {
        $rules = $request->validate([
            'month'=>'required|date_format:Y-m',
            'start'=>'required|numeric|decimal:0,2|between:0.01,100',
            'absent'=>'required|numeric|decimal:0,2|between:0,100',
            'excused'=>'required|numeric|decimal:0,2|between:0,100',
            'late'=>'required|numeric|decimal:0,2|between:0,100',
        ]);
        $month = $rules['month'];
        unset($rules['month']);
        DB::table('attendance_score_rules')->upsert([['effective_month'=>$month.'-01'] + $rules], ['effective_month']);
        return to_route('modules.index', ['examinations', 'month'=>$month, 'setup'=>1])
            ->with('success', 'Attendance rules saved from '.$month.'.');
    }

    public function settings(Request $request)
    {
        $profiles = KhmerScoreScale::profiles();
        $key = $request->validate(['profile' => ['required', Rule::in(array_keys($profiles))]])['profile'];
        $names = array_keys(KhmerScoreScale::maxima($profiles[$key]));
        $maxima = $request->validate([
            'maximums' => ['required', 'array:'.implode(',', $names), 'size:'.count($names)],
            'maximums.*' => 'required|integer|min:1|max:10000',
        ])['maximums'];
        CurriculumProfile::updateOrCreate($profiles[$key], ['score_maxima' => array_map('intval', $maxima)]);
        return to_route('modules.index', ['examinations', 'scores' => 1, 'profile' => $key])
            ->with('success', 'Maximums saved for new scoring months.');
    }

    public function fillSamples(Request $request, int $class)
    {
        abort_unless($request->user()->role === 'administrator', 403);
        $input = $request->validate([
            'month' => 'required|date_format:Y-m',
            'program' => 'required|string',
            'sample' => 'accepted',
        ]);
        $results = $this->saveScores($request, $class, $input, true);
        return response()->json(['filled' => $results['filled']]);
    }

    private function sampleScores(array $sheet): array
    {
        $scores = [];
        foreach ($sheet['columns'] as $key => $column) {
            if (!$column['editable'] || isset($column['type']) || $key === 'attendance') continue;
            $max = (int) $column['max'];
            if ($max < 1) continue;
            $missing = [];
            $used = [];
            foreach ($sheet['students'] as $id => $student) {
                $mark = $sheet['marks'][$id][$key] ?? null;
                if ($mark === null) $missing[] = $id;
                else $used[(int) round($mark * 100)] = true;
            }
            if (!$missing) continue;
            if ($key === 'homework') {
                foreach ($missing as $id) {
                    $scores[$key][$id] = random_int(1, $max);
                }
                continue;
            }
            // Prefer whole marks, then tenths or hundredths for larger classes.
            foreach ([100, 10, 1] as $step) {
                $pool = [];
                for ($n = $max * 100; $n >= $max * 50; $n -= $step) {
                    if (!isset($used[$n])) $pool[] = $n;
                }
                if (count($pool) >= count($missing)) break;
            }
            if (!$pool) $pool = range($max * 50, $max * 100);
            shuffle($pool);
            foreach ($missing as $index => $id) {
                $scores[$key][$id] = $pool[$index % count($pool)] / 100;
            }
        }
        return $scores;
    }

    public function store(Request $request, int $class)
    {
        $input = $request->validate([
            'month' => 'required|date_format:Y-m', 'scores' => 'required|array', 'scores.*' => 'array',
        ]);
        $results = $this->saveScores($request, $class, $input);
        if ($results === null) {
            return back()->withErrors(['scores'=>'The class assignments changed. Nothing was saved. Review the updated subjects before entering marks.']);
        }
        $pending = collect($results)->whereNull('average')->count();
        $currentMonth = today(config('classrooms.timezone'))->format('Y-m');
        $destination = $request->boolean('follow_month') && $input['month'] < $currentMonth ? $currentMonth : $input['month'];
        return to_route('modules.index', ['examinations', 'class' => $class, 'month' => $destination])
            ->with('success', $pending ? "Scores saved. Pending monthly results among updated students: $pending." : 'Scores saved.');
    }

    public function canRestoreScores(User $actor, array $context): bool
    {
        $room = $this->classes($actor, $context['class'])->get($context['class']);
        if (!$room) return false;
        $sheet = $this->sheet($room, $actor, $context['month']);
        foreach ($context['cells'] as $key => $ids) {
            if (empty($sheet['columns'][$key]['editable']) || array_diff($ids, $sheet['students']->modelKeys())) {
                return false;
            }
        }
        return true;
    }

    public function preview(Request $request, int $class)
    {
        $data = $request->validate([
            'month'=>'required|date_format:Y-m', 'version'=>'required|string',
            'scores'=>'required|array', 'scores.*'=>'array',
        ]);
        $room = $this->classes($request->user(), $class)->get($class);
        abort_unless($room, 403);
        $sheet = $this->sheet($room, $request->user(), $data['month']);
        abort_unless($sheet['version'] === $data['version'], 409);
        [$sheet['marks']] = $this->validatedMarks($sheet, $data['scores']);
        return response()->json(MonthlyStandings::forSheet($sheet))->header('Cache-Control', 'private, no-store');
    }

    private function validatedMarks(array $sheet, array $scores): array
    {
        $changes = [];
        $marks = $sheet['marks'];
        foreach ($scores as $key => $rows) {
            $column = $sheet['columns'][$key] ?? null;
            abort_unless($column && $column['editable'], 403);
            foreach ($rows as $id => $value) {
                abort_unless($sheet['students']->has($id), 403);
                if ($value === null) continue;
                Validator::make(['score' => $value], [
                    'score' => ['bail', 'numeric', 'decimal:0,2', 'min:0', 'max:'.$column['max']],
                ], [], ['score' => $column['name'].' score for '.$sheet['students'][$id]->name])->validate();
                if (isset($marks[$id][$key]) && (float) $marks[$id][$key] === (float) $value) continue;
                $changes[$key][$id] = $marks[$id][$key] = $value;
            }
        }
        return [$marks, $changes];
    }

    private function saveScores(Request $request, int $class, array $input, bool $sample = false): ?array
    {
        $date = $input['month'].'-01';
        return DB::transaction(function () use ($request, $class, $input, $date, $sample) {
            // Serialize monthly scale selection before reading any scores or assignments.
            $locked = SchoolClass::whereKey($class)->lockForUpdate()->first();
            abort_unless($locked, 403);
            if ($locked->shared_timetable_class_id) {
                SchoolClass::whereKey($locked->timetableOwnerId())->lockForUpdate()->firstOrFail();
            }
            $room = $this->classes($request->user(), $class)->get($class);
            abort_unless($room, 403);
            $sheet = $this->sheet($room, $request->user(), $input['month']);
            if ($sample) {
                abort_unless($input['program'] === '*' || $input['program'] === $room->program, 422);
                // Only the admin-generated batch may fill blank homework on this read-only column.
                $sheet['columns']['homework']['editable'] = !$sheet['homeworkReport']['revision'];
                $input['scores'] = $this->sampleScores($sheet);
            } elseif ($request->has('version') && $request->input('version') !== $sheet['version']) {
                return null;
            }
            [$marks, $changes] = $this->validatedMarks($sheet, $input['scores']);
            $results = [];
            foreach ($changes as $rows) {
                foreach ($rows as $id => $value) {
                    $results[$id] ??= KhmerScoreScale::result($sheet['limits'], $marks[$id] + ['attendance'=>$sheet['attendance'][$id]]);
                }
            }
            foreach ($changes as $key => $rows) {
                $column = $sheet['columns'][$key];
                $exam = $column['exam'];
                foreach ($rows as $id => $value) {
                    if (isset(self::LANGUAGE_ACTIVITIES[$key])) {
                        DB::table('english_activity_scores')->upsert([[
                            'school_class_id' => $class, 'student_id' => $id, 'month' => $date,
                            'activity' => $key, 'marks' => $value, 'created_at' => now(), 'updated_at' => now(),
                        ]], ['school_class_id', 'month', 'student_id', 'activity'], ['marks', 'updated_at']);
                        continue;
                    }
                    $exam ??= Examination::create([
                        'subject_id' => $column['subject'], 'date' => $date,
                        'name' => 'Monthly score', 'total_marks' => $column['max'],
                        'score_class_id' => $room->id, 'score_scheme' => $sheet['scheme'],
                    ])->id;
                    $grade = $sheet['grades']->get($exam.'.'.$id) ?? new Grade([
                        'student_id' => $id, 'examination_id' => $exam,
                    ]);
                    $grade->academic_context ??= KhmerScoreScale::context(
                        $room, $column['date'] ?? $date, $column['type'] ?? 'Monthly score',
                        $column['name'], $column['teachers']
                    );
                    $grade->marks = $value;
                    $grade->save();
                }
            }
            $request->attributes->set('undo_scores', [
                'class' => $class, 'month' => $input['month'], 'cells' => array_map('array_keys', $changes),
            ]);
            return $sample ? ['filled' => array_sum(array_map('count', $changes))] : $results;
        });
    }
}
