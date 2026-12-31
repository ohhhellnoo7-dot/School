<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Examination;
use App\Models\Grade;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\AcademicYear;
use Illuminate\Validation\ValidationException;

class MonthlySubjectScores
{
    public function sheet(SchoolClass $room, User $teacher, string $month, bool $scheduledOnly = false): array
    {
        $students = $room->students()->orderBy('students.name')->get()->keyBy('id');
        if ($scheduledOnly) {
            $scheduledSubjectIds = Schedule::forAcademicYear(AcademicYear::current())
                ->where('school_class_id', $room->timetableOwnerId())
                ->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->whereNotNull('subject_id')->distinct()->pluck('subject_id');
            $subjects = Subject::whereKey($scheduledSubjectIds)->orderBy('name')->get();
        } else {
            $subjects = $room->subjects()->forTeaching()->orderBy('name')->get();
            if ($subjects->isEmpty() && $room->shared_timetable_class_id) {
                $subjects = $room->timetableOwner()->subjects()->forTeaching()->orderBy('name')->get();
            }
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
        // Rebuild the active score limits from current subject columns. A frozen
        // scheme can retain subject IDs that have since been replaced; keeping
        // those stale keys makes visible marks disappear from totals and leaves
        // students pending for marks that are no longer shown.
        $limits = [];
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
            if ($scale === null || isset($scale[$name])) {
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
        return compact('students', 'columns', 'limits', 'grades', 'languageProgram');
    }

    public function maximum(Assignment $work): ?int
    {
        $room = $work->subject->schoolClass;
        if ($room->program !== 'Khmer') return 10;

        $month = ($work->score_month ?? $work->due_date)->format('Y-m');
        $cache = request()->attributes;
        $key = "assignment_limits.$room->id.$month";
        if (!$cache->has($key)) {
            try {
                $columns = $this->sheet($room, request()->user(), $month)['columns'];
                $cache->set($key, collect($columns)->whereNotNull('subject')->pluck('max', 'subject')->all());
            } catch (ValidationException) {
                $cache->set($key, []);
            }
        }
        return $cache->get($key)[$work->subject_id] ?? null;
    }

    public function recordAssignment(Assignment $work, User $teacher, array $ids, string|float|int $score): void
    {
        $room = SchoolClass::lockForUpdate()->findOrFail($work->subject->school_class_id);
        if ($room->program !== 'Khmer') {
            if ($score > 10) throw ValidationException::withMessages(['score'=>'Maximum score is 10.']);
            return;
        }

        $month = ($work->score_month ?? $work->due_date)->format('Y-m');
        $sheet = $this->sheet($room, $teacher, $month);
        $column = $sheet['columns']['subject'.$work->subject_id] ?? null;
        if (!$column || array_diff($ids, $sheet['students']->keys()->all())) {
            throw ValidationException::withMessages(['score'=>'Check the subject and class enrollment before grading.']);
        }
        abort_unless($column['editable'], 403);
        if ($score > $column['max']) {
            throw ValidationException::withMessages(['score'=>'Maximum score is '.$column['max'].'.']);
        }
        $scheme = $sheet['limits'];
        unset($scheme['homework']);
        $this->save($room, $month.'-01', $column, $scheme, $sheet['grades'], array_fill_keys($ids, $score));
    }

    public function save(SchoolClass $room, string $date, array $column, array $scheme, $grades, array $rows): void
    {
        $exam = $column['exam'];
        foreach ($rows as $id => $value) {
            $exam ??= Examination::create([
                'subject_id' => $column['subject'], 'date' => $date,
                'name' => 'Monthly score', 'total_marks' => $column['max'],
                'score_class_id' => $room->id, 'score_scheme' => $scheme,
            ])->id;
            $grade = $grades->get($exam.'.'.$id) ?? new Grade([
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
}
