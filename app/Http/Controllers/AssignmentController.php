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

    public function status(Request $request)
    {
        $user = $request->user();
        abort_unless($user->role === 'student', 403);
        $visible = SchoolModules::query('assignments', $user);
        $counts = [
            'unread' => Assignment::unreadCountFor($user),
            'upcoming' => (clone $visible)->byDeadline()->count(),
        ];
        if ($request->has('version')) {
            $rows = $visible->select(['id', 'updated_at'])->orderBy('id')
                ->withCount(['participants as members' => fn ($q) => $q->whereNotNull('team')])
                ->get()->map(fn ($row) => [$row->id, $row->getRawOriginal('updated_at'), $row->members]);
            $counts['version'] = hash('sha256', json_encode([$rows, $counts]));
            if ($request->query('version') !== $counts['version']) {
                $counts['html'] = $this->inbox($request)->fragment('profiles');
            }
        }

        return response()->json($counts)->header('Cache-Control', 'private, no-store');
    }

    public function inbox(Request $request)
    {
        abort_unless($request->user()->role === 'student', 403);
        $student = $request->user()->student;
        $profiles = $this->assignments($request)->with(['author', 'subject.teacher', 'subject.schoolClass.teacher',
            'submissions' => fn ($files) => $files->where('student_id', $student?->id)->select('id', 'assignment_id', 'updated_at'),
        ])->get()
            ->groupBy(fn ($work) => $work->author_id ?: $work->subject->teacher_id ?: $work->subject->schoolClass->teacher_id ?: 0);
        return view('school.assignments.student', compact('profiles', 'student'));
    }

    public function index(Request $request, ?Assignment $editing = null)
    {
        $user = $request->user();
        $query = $this->assignments($request)->with([
            'submissions:id,assignment_id,student_id,filename,updated_at', 'submissions.student:id,name',
        ]);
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
        $allClasses = $teacher && $request->input('subject_id') === 'all';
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
                    ->get();
                if ($targets->isEmpty()) {
                    throw ValidationException::withMessages(['subject_name' => 'No assigned classes were found for this subject.']);
                }
                unset($data['subject_name']);
            }
            $work = $record->exists
                ? SchoolModules::query('assignments', $request->user())->lockForUpdate()->findOrFail($record->id)
                : $record;
            if (!$allClasses) {
                if ($work->exists && $work->subject_id != $data['subject_id']) {
                    $data['publication_id'] = null;
                }
                $this->saveClassWork($work, $data, $teacher);
                return 1;
            }

            $copies = collect();
            if ($work->exists) {
                if (!$targets->contains('id', $work->subject_id)) {
                    throw ValidationException::withMessages(['subject_id' => 'Keep the original program and subject when updating all classes.']);
                }
                if ($work->author_id === $request->user()->id) {
                    $siblings = Assignment::where('author_id', $work->author_id)
                        ->whereIn('subject_id', $targets->modelKeys());
                    if ($work->publication_id) {
                        $siblings->where('publication_id', $work->publication_id);
                    } elseif ($work->created_at) {
                        // Older bulk posts shared a timestamp and identical assignment details.
                        $siblings->whereNull('publication_id')->where(\Illuminate\Support\Arr::only($work->getRawOriginal(), [
                            'created_at', 'title', 'description', 'due_date', 'due_time', 'team_size',
                        ]));
                    } else {
                        $siblings->whereKey($work->id);
                    }
                    $copies = $siblings->lockForUpdate()->get()->keyBy('subject_id');
                }
                $copies->put($work->subject_id, $work);
            }
            $data['publication_id'] = $work->publication_id ?: (string) \Illuminate\Support\Str::uuid();
            $data['author_id'] = $request->user()->id;
            $classes = $targets->groupBy('school_class_id');
            foreach ($classes as $subjects) {
                // A class can have multiple subject records. Preserve its existing assignment and teams.
                $target = $subjects->first(fn ($subject) => $copies->has($subject->id)) ?? $subjects->first();
                $this->saveClassWork($copies->get($target->id) ?? new Assignment(),
                    ['subject_id' => $target->id] + $data, true);
            }
            return $classes->count();
        });

        return redirect()->route('modules.index', 'assignments')
            ->with('success', $allClasses ? "Assignment saved for $count classes." :
                ($editing ? 'Assignment updated.' : 'Assignment published.'));
    }

    private function saveClassWork(Assignment $work, array $data, bool $teacher): void
    {
        $work->fill($data);
        if ($work->exists && $work->isDirty(['subject_id', 'team_size']) && $work->submissions()->exists()) {
            throw ValidationException::withMessages(['subject_id' => 'Keep the class, subject and team format for assignments with submitted files.']);
        }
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
        $work->save();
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
