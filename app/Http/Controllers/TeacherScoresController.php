<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\Examination;
use App\Models\Grade;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\KhmerHomerooms;
use App\Support\AcademicYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class TeacherScoresController extends Controller
{
    private function classes(User $teacher)
    {
        $homes = ClassGroup::currentHomeroomsFor($teacher)->pluck('id');
        $taught = app(KhmerHomerooms::class)->taughtClasses($teacher)->select('school_classes.id');

        return SchoolClass::where(fn ($q) => $q->whereIn('id', $taught)->orWhereIn('class_group_id', $homes))
            ->with('classGroup')->withCount('students')->get()
            ->each(fn ($room) => $room->isHome = $homes->contains($room->class_group_id))
            ->sortBy(function (SchoolClass $room) {
                $grade = $room->classGroup?->grade;
                if ($grade === null && preg_match('/\d+/', $room->name, $matches)) {
                    $grade = (int) $matches[0];
                }

                return [$grade ?? PHP_INT_MAX, $room->section, $room->name, $room->session, $room->id];
            })->keyBy('id');
    }

    private function sheet(SchoolClass $room, User $teacher, string $month)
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
        $exams = Examination::whereIn('subject_id', $subjects->modelKeys())
            ->orderByDesc('date')->get()->groupBy('subject_id');
        $columns = [];
        foreach ($subjects as $subject) {
            $teacherName = $subject->teacher?->name ?? $timetableTeachers->get($subject->id, collect())
                ->pluck('teacher.name')->filter()->unique()->sort()->implode(', ');
            $editable = (int) $subject->teacher_id === $teacher->id
                || (!$subject->teacher_id && $scheduled->contains($subject->id));
            $items = $exams->get($subject->id, collect());
            $monthly = $items->first(fn ($exam) => $exam->name === 'Monthly score' && $exam->date->format('Y-m') === $month);
            $key = 'subject'.$subject->id;
            $columns[$key] = [
                'teacher' => $teacherName ?: 'Unassigned',
                'name' => $subject->name, 'label' => 'Monthly score', 'editable' => $editable,
                'subject' => $subject->id, 'exam' => $monthly?->id, 'max' => $monthly?->total_marks ?? 100,
            ];
            foreach ($items as $exam) {
                if ($exam->name === 'Monthly score') continue;
                $columns['exam'.$exam->id] = [
                    'teacher' => $columns[$key]['teacher'],
                    'name' => $subject->name, 'label' => $exam->name.' · '.$exam->date->format('M j, Y'),
                    'editable' => $editable, 'exam' => $exam->id, 'max' => $exam->total_marks,
                ];
            }
        }
        if ($room->isHome) {
            $columns['attendance'] = [
                'teacher' => $teacher->name,
                'name' => 'Attendance', 'label' => 'Monthly score', 'editable' => true, 'max' => 100, 'exam' => null,
            ];
        }

        return compact('students', 'columns');
    }

    public function index(Request $request)
    {
        $request->validate(['class' => 'sometimes|integer', 'month' => 'sometimes|date_format:Y-m']);
        $month = $request->input('month', today()->format('Y-m'));
        $classes = $this->classes($request->user());
        $room = $classes->get($request->integer('class'));
        abort_if($request->has('class') && !$room, 403);
        $data = compact('classes', 'room', 'month');
        if ($room) {
            $data += $this->sheet($room, $request->user(), $month);
            $data['students']->load('user');
            $data['grades'] = Grade::whereIn('examination_id', array_filter(array_column($data['columns'], 'exam')))
                ->whereIn('student_id', $data['students']->keys())->get()->keyBy(fn ($g) => $g->examination_id.'.'.$g->student_id);
            $data['attendance'] = $room->isHome ? DB::table('attendance_scores')
                ->where('school_class_id', $room->id)->where('month', $month.'-01')->pluck('marks', 'student_id') : [];
        }

        return view('school.teacher-scores', $data);
    }

    public function store(Request $request, int $class)
    {
        $input = $request->validate([
            'month' => 'required|date_format:Y-m', 'scores' => 'required|array', 'scores.*' => 'array',
        ]);
        $date = $input['month'].'-01';
        DB::transaction(function () use ($request, $class, $input, $date) {
            $room = $this->classes($request->user())->get($class);
            abort_unless($room, 403);
            SchoolClass::whereKey($room->timetableOwnerId())->lockForUpdate()->firstOrFail();
            $sheet = $this->sheet($room, $request->user(), $input['month']);
            foreach ($input['scores'] as $key => $rows) {
                $column = $sheet['columns'][$key] ?? null;
                abort_unless($column && $column['editable'], 403);
                $exam = $column['exam'];
                foreach ($rows as $id => $value) {
                    abort_unless($sheet['students']->has($id), 403);
                    if ($value === null) continue;
                    Validator::make(['score' => $value], [
                        'score' => ['numeric', 'decimal:0,2', 'min:0', 'max:'.$column['max']],
                    ], [], ['score' => $column['name'].' score for '.$sheet['students'][$id]->name])->validate();
                    if ($key === 'attendance') {
                        DB::table('attendance_scores')->upsert([[
                            'school_class_id' => $class, 'student_id' => $id, 'month' => $date,
                            'marks' => $value, 'created_at' => now(), 'updated_at' => now(),
                        ]], ['school_class_id', 'student_id', 'month'], ['marks', 'updated_at']);
                        continue;
                    }
                    $exam ??= Examination::create([
                        'subject_id' => $column['subject'], 'date' => $date,
                        'name' => 'Monthly score', 'total_marks' => 100,
                    ])->id;
                    Grade::updateOrCreate(['student_id' => $id, 'examination_id' => $exam], ['marks' => $value]);
                }
            }
        });

        return to_route('modules.index', ['examinations', 'class' => $class, 'month' => $input['month']])
            ->with('success', 'Scores saved.');
    }
}
