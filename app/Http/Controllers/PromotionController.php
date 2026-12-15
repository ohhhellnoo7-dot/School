<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\Program;
use App\Models\Student;
use App\Support\AcademicYear;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PromotionController extends Controller
{
    public function index(Request $request)
    {
        $data = $this->preview($request);
        $data['profiles'] = $data['students']->loadMissing('user')->keyBy('id');

        $view = view('school.promotions', $data);
        if ($request->header('X-Promotion-Preview') === '1') {
            return response($view->fragment('promotion'))->header('Cache-Control', 'private, no-store');
        }

        return $view;
    }

    public function graduates(Request $request)
    {
        $request->validate(['year' => 'sometimes|digits:4', 'program' => 'sometimes|string|max:255']);
        $zone = config('classrooms.timezone');
        $history = DB::table('student_promotions')->where('decision', 'graduated');
        $programs = collect(Program::names())
            ->merge(ClassGroup::active()->distinct()->pluck('program'))
            ->merge((clone $history)->distinct()->pluck('program'))
            ->filter()->unique()->sort()->values();
        $program = $request->input('program');
        $records = (clone $history)->get(['program', 'decided_at']);
        $years = $records->groupBy(fn ($record) => Carbon::parse($record->decided_at)->timezone($zone)->year)
            ->map(fn ($group) => $program === null ? $group->count() : $group->where('program', $program)->count())
            ->sortKeysDesc();
        $year = $request->integer('year', $years->keys()->first() ?? now($zone)->year);
        if ($program !== null) {
            $history->where('program', $program);
        }
        $start = Carbon::create($year, 1, 1, 0, 0, 0, $zone);
        $graduates = $history->join('students', 'students.id', '=', 'student_promotions.student_id')
            ->where('decided_at', '>=', $start->copy()->timezone(config('app.timezone')))
            ->where('decided_at', '<', $start->copy()->addYear()->timezone(config('app.timezone')))
            ->select('student_promotions.*', 'students.name', 'students.student_number')
            ->orderBy('program')->orderBy('students.name')->orderBy('student_promotions.id')
            ->paginate(50)->withQueryString();
        foreach ($graduates as $graduate) {
            $graduate->snapshot = json_decode($graduate->graduation_details ?? '{}', true);
            $graduate->date = Carbon::parse($graduate->decided_at)->timezone($zone)->format('d M Y');
        }

        return view('school.graduates', compact('years', 'year', 'programs', 'program', 'graduates'));
    }

    private function preview(Request $request, bool $writing = false): array
    {
        $request->validate(['program' => 'sometimes|required|string', 'group' => 'sometimes|integer']);
        $admin = $request->user()->role === 'administrator';
        $year = AcademicYear::current();
        $available = ClassGroup::active()->when(! $admin, fn ($q) => $q->promotionGroupsFor($request->user()))
            ->orderBy('grade')->orderBy('section')->get();
        $programs = $available->pluck('program')->unique()->sort()->values();
        $program = $request->input('program', $programs->contains('Khmer') ? 'Khmer' : $programs->first());
        abort_unless($program && $programs->containsStrict($program), 403);
        $groups = $available->where('program', $program);
        $group = $admin ? null : $groups->find($request->integer('group', $groups->first()->id));
        abort_unless($admin || $group, 403);

        $classes = ClassGroup::active()->forProgram($program)->orderBy('id')
            ->when($writing, fn ($q) => $q->lockForUpdate())
            ->with(['schoolClasses' => fn ($q) => $q->where('program', $program)])->get()
            ->flatMap(fn ($g) => $g->schoolClasses->each(fn ($c) => $c->setRelation('classGroup', $g)))->keyBy('id');
        $byClass = in_array($program, ClassGroup::CLASS_TEACHER_PROMOTIONS, true);
        $roster = $classes;
        if ($group) {
            $roster = $classes->where('class_group_id', $group->id);
            if ($byClass) {
                // A group can contain multiple sections or sessions with different teachers.
                $roster = $roster->where('teacher_id', $request->user()->id);
                abort_if($roster->isEmpty(), 403);
            }
        }
        $students = Student::where('status', 'active')->enrolledIn($roster->keys())
            ->orderBy('id')->when($writing, fn ($q) => $q->lockForUpdate())
            ->with(['studyClasses.classGroup'])->get();
        $decisions = DB::table('student_promotions')->where('academic_year', $year)
            ->where('program', $program)->get()->keyBy('student_id');
        $completed = $decisions->whereIn('decision', ['promoted', 'graduated'])->count();
        $rows = collect();
        foreach ($students as $student) {
            $decision = $decisions->get($student->id)?->decision;
            if ($decision && $decision !== 'hold') {
                continue;
            }
            $sources = $student->studyClasses->where('program', $program)->sortBy('id');
            $grade = $sources->first()->classGroup?->grade;
            $targets = [];
            $action = $grade === 12 ? 'Graduate' : 'Promote';
            foreach ($sources as $source) {
                if (! $classes->has($source->id) || ! $grade || $grade > 12 || $sources->pluck('class_group_id')->unique()->count() !== 1) {
                    $action = 'Review enrollment';
                    break;
                }
                if ($grade === 12) {
                    continue;
                }
                $matches = $classes->filter(fn ($c) => $c->classGroup?->grade === $grade + 1
                    && $c->session === $source->session && trim((string) $c->section) === trim((string) $source->section));
                if ($matches->count() !== 1) {
                    $action = 'Check next class';
                    break;
                }
                $targets[$source->id] = $matches->first()->id;
            }
            $rows[$student->id] = [
                'name' => $student->name, 'number' => $student->student_number,
                'class' => $sources->first()->grade_section, 'sessions' => $sources->pluck('session')->join(' / '),
                'source' => $sources->pluck('id')->all(), 'targets' => $targets,
                'action' => $decision === 'hold' ? 'Hold' : $action, 'grade' => $grade,
            ];
        }
        $token = hash('sha256', json_encode([$year, $program, $group?->id, $rows], JSON_THROW_ON_ERROR));
        if ($writing && $request->input('snapshot') !== $token) {
            throw ValidationException::withMessages(['snapshot' => 'The roster or decisions changed. Review the updated list and try again.']);
        }

        return compact('admin', 'byClass', 'year', 'programs', 'program', 'groups', 'group', 'rows', 'completed', 'token', 'students', 'classes');
    }

    public function holds(Request $request)
    {
        $request->validate(['hold' => 'sometimes|array', 'hold.*' => 'integer|distinct', 'group' => 'required|integer']);
        DB::transaction(function () use ($request) {
            $plan = $this->preview($request, true);
            $ids = collect($request->input('hold', []))->map(fn ($id) => (int) $id);
            abort_if($ids->diff($plan['rows']->keys())->isNotEmpty(), 403);
            foreach ($plan['rows'] as $id => $row) {
                if ($ids->contains($id) && $row['action'] !== 'Hold') {
                    $this->record($plan, $id, 'hold', $request->user()->id);
                } elseif (! $ids->contains($id) && $row['action'] === 'Hold') {
                    DB::table('student_promotions')->where('academic_year', $plan['year'])
                        ->where('program', $plan['program'])->where('student_id', $id)->where('decision', 'hold')->delete();
                }
            }
        });

        return back()->with('success', 'Promotion decisions saved.');
    }

    public function pass(Request $request)
    {
        $request->validate([
            'program' => 'required|string', 'confirm' => 'accepted',
            'selection' => 'required_if:scope,selected|array|min:1',
            'selection.*' => 'integer|distinct',
        ]);
        $count = DB::transaction(function () use ($request) {
            $plan = $this->preview($request, true);
            $count = 0;
            $selected = collect($request->input('selection', []));
            if ($selected->diff($plan['rows']->whereIn('action', ['Promote', 'Graduate'])->keys())->isNotEmpty()) {
                throw ValidationException::withMessages(['selection' => 'Review the selected students and try again.']);
            }
            foreach ($plan['students'] as $student) {
                if ($selected->isNotEmpty() && !$selected->contains($student->id)) {
                    continue;
                }
                $row = $plan['rows']->get($student->id);
                if (! $row || ! in_array($row['action'], ['Promote', 'Graduate'], true)) {
                    continue;
                }
                $primary = $student->school_class_id;
                if ($row['action'] === 'Graduate') {
                    $other = $student->studyClasses->whereNotIn('id', $row['source'])->first();
                    if (! $other) {
                        // The last class is required on the student record.
                        $student->update(['status' => 'graduated']);
                    } else {
                        $student->studyClasses()->detach($row['source']);
                        if (in_array($primary, $row['source'])) {
                            $student->update(['school_class_id' => $other->id]);
                        }
                    }
                    $decision = 'graduated';
                } else {
                    $student->studyClasses()->detach($row['source']);
                    foreach ($row['targets'] as $target) {
                        $student->studyClasses()->attach($target, ['class_group_id' => $plan['classes'][$target]->class_group_id]);
                    }
                    if (isset($row['targets'][$primary])) {
                        $student->update(['school_class_id' => $row['targets'][$primary]]);
                    }
                    $decision = 'promoted';
                }
                $this->record($plan, $student->id, $decision, $request->user()->id);
                $count++;
            }

            return $count;
        });

        return back()->with('success', "Updated $count students in ".$request->input('program').'.');
    }

    private function record(array $plan, int $id, string $decision, int $actor): void
    {
        $row = $plan['rows'][$id];
        DB::table('student_promotions')->insert([
            'student_id' => $id, 'program' => $plan['program'], 'academic_year' => $plan['year'],
            'decision' => $decision, 'source_classes' => json_encode($row['source']),
            'graduation_details' => $decision === 'graduated'
                ? json_encode(collect($row)->only(['name', 'number', 'class', 'sessions']), JSON_THROW_ON_ERROR)
                : null,
            'destination_classes' => json_encode($decision === 'promoted' ? array_values($row['targets']) : []),
            'decided_by' => $actor, 'decided_at' => now(),
        ]);
    }
}
