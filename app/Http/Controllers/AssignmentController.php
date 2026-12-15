<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\AssignmentStudent;
use App\Support\SchoolModules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AssignmentController extends Controller
{
    private function assignments(Request $request)
    {
        return SchoolModules::query('assignments', $request->user())
            ->with(['subject.schoolClass.classGroup', 'participants.student:id,name,user_id,photo,gender',
                'participants.student.user:id,profile_photo_path,gender'])
            ->latest('due_date')->latest('id');
    }

    public function inbox(Request $request)
    {
        abort_unless($request->user()->role === 'student', 403);
        $student = $request->user()->student;
        $profiles = $this->assignments($request)->with(['author', 'subject.teacher', 'subject.schoolClass.teacher'])->get()
            ->groupBy(fn ($work) => $work->author_id ?: $work->subject->teacher_id ?: $work->subject->schoolClass->teacher_id ?: 0);
        return view('school.assignments.student', compact('profiles', 'student'));
    }

    public function index(Request $request, ?Assignment $editing = null)
    {
        $user = $request->user();
        $query = $this->assignments($request);
        $subjects = SchoolModules::assignmentSubjects($user)->with('schoolClass.classGroup')
            ->orderBy('name')->get()->groupBy('school_class_id');
        $search = $request->validate(['search' => 'nullable|string|max:100'])['search'] ?? '';
        $works = $query->when($search !== '', fn ($q) => $q->where(fn ($match) => $match
            ->whereLike('title', "%$search%")->orWhereLike('description', "%$search%")
            ->orWhereHas('subject', fn ($subject) => $subject->whereLike('name', "%$search%"))))
            ->paginate(12)->withQueryString();

        return view('school.assignments.teacher', compact('subjects', 'works', 'editing', 'search'));
    }

    public function save(Request $request, Assignment $record)
    {
        $teacher = $request->user()->role === 'teacher';
        $editing = $record->exists;
        $allClasses = $teacher && !$editing && $request->input('subject_id') === 'all';
        $eligible = SchoolModules::assignmentSubjects($request->user());
        if ($teacher) {
            $programs = (clone $eligible)->with('schoolClass:id,program')->get(['school_class_id'])
                ->pluck('schoolClass.program')->concat($request->user()->teachingPrograms())->unique();
            $request->validate(['program' => [$programs->count() > 1 ? 'required' : 'sometimes', 'string', Rule::in($programs)]]);
            $program = $request->input('program', $programs->first());
            $eligible->whereHas('schoolClass', fn ($class) => $class->where('program', $program));
        }
        $data = $request->validate([
            'subject_id' => $allClasses ? ['in:all'] : ['required', 'integer', Rule::in($eligible->pluck('id'))],
            'subject_name' => $allClasses && $program === 'Khmer' ? ['required', 'string', 'max:255'] : ['exclude'],
            'title' => 'required|string|max:255',
            'description' => 'required|string|max:10000',
            'due_date' => ['required', 'date_format:Y-m-d'],
            'due_time' => 'sometimes|nullable|date_format:H:i',
            'mode' => 'sometimes|required|in:individual,team',
            'team_size' => 'required_if:mode,team|nullable|integer|min:2|max:32767',
        ]);
        if (($data['mode'] ?? null) === 'individual') {
            $data['team_size'] = null;
        }
        unset($data['mode']);
        if ($teacher && !$editing) {
            $data['author_id'] = $request->user()->id;
        }

        $count = DB::transaction(function () use ($request, $record, $data, $teacher, $allClasses, $eligible) {
            if ($allClasses) {
                $targets = $eligible
                    ->when(isset($data['subject_name']), fn ($query) => $query->where('name', $data['subject_name']))
                    ->orderBy('id')->lockForUpdate()
                    ->get()->unique('school_class_id');
                if ($targets->isEmpty()) {
                    throw ValidationException::withMessages(['subject_name' => 'No assigned classes were found for this subject.']);
                }
                unset($data['subject_name']);
                $data['subject_id'] = $targets->first()->id;
            }
            $work = $record->exists
                ? SchoolModules::query('assignments', $request->user())->lockForUpdate()->findOrFail($record->id)
                : $record;
            $work->fill($data);
            if ($teacher && (!$work->exists || $work->isDirty(['due_date', 'due_time'])) && $work->deadline()->isPast()) {
                throw ValidationException::withMessages(['due_date' => 'Choose a deadline in the future.']);
            }
            if ($work->exists && $work->isDirty(['subject_id', 'team_size'])
                && $work->participants()->whereNotNull('team')->exists()) {
                throw ValidationException::withMessages(['team_size' => 'Students have already joined teams. Keep the same subject and team size.']);
            }
            if ($work->exists && $work->isDirty()) {
                $work->participants()->update(['read_at' => null]);
            }
            if ($allClasses) {
                foreach ($targets as $target) {
                    Assignment::create(['subject_id' => $target->id] + $data);
                }
                return $targets->count();
            }
            $work->save();
            return 1;
        });

        return redirect()->route('modules.index', 'assignments')
            ->with('success', $allClasses ? "Assignment published to $count classes." :
                ($editing ? 'Assignment updated.' : 'Assignment published.'));
    }

    private function student(Request $request)
    {
        abort_unless($request->user()->role === 'student' && $request->user()->student, 403);
        return $request->user()->student;
    }

    public function read(Request $request)
    {
        $student = $this->student($request);
        $ids = $request->validate(['ids' => 'required|array', 'ids.*' => 'integer'])['ids'];
        $visible = SchoolModules::query('assignments', $request->user())->whereKey($ids)->pluck('id');
        abort_unless($visible->count() === count($ids), 403);
        AssignmentStudent::upsert($visible->map(fn ($id) => [
            'assignment_id' => $id, 'student_id' => $student->id, 'read_at' => now(),
        ])->all(), ['assignment_id', 'student_id'], ['read_at']);

        return response()->noContent();
    }

    public function join(Request $request, int $id)
    {
        $student = $this->student($request);
        $team = (int) $request->validate(['team' => 'required|integer|min:0'])['team'];
        DB::transaction(function () use ($request, $student, $id, $team) {
            // Serialize seat claims and changes to the limit on the same assignment.
            $work = SchoolModules::query('assignments', $request->user())->lockForUpdate()->findOrFail($id);
            if (!$work->team_size || $work->deadline()->isPast()) {
                throw ValidationException::withMessages(['team' => 'This assignment is closed to team sign-ups.']);
            }
            $members = $work->participants()->whereNotNull('team')->get();
            if ($members->contains('student_id', $student->id)) {
                throw ValidationException::withMessages(['team' => 'You already belong to a team for this assignment.']);
            }
            if ($team === 0) {
                $team = $members->max('team') + 1;
            } elseif (!$members->contains('team', $team) || $members->where('team', $team)->count() >= $work->team_size) {
                throw ValidationException::withMessages(['team' => 'That team is unavailable. Choose another team.']);
            }
            AssignmentStudent::upsert([[
                'assignment_id' => $id, 'student_id' => $student->id, 'team' => $team, 'read_at' => now(),
            ]], ['assignment_id', 'student_id'], ['team', 'read_at']);
        }, 3);

        return back()->with('joined', $id)->with('success', 'You joined a team.');
    }
}
