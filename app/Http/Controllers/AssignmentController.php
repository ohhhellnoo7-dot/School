<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\AssignmentStudent;
use App\Models\Examination;
use App\Models\Subject;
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
            $rows = $visible->select(['id', 'updated_at', 'score_month', 'due_date'])->orderBy('id')->get();
            // A team switch or grade can change the available teams without changing headcount.
            $teams = AssignmentStudent::whereIn('assignment_id', $rows->modelKeys())
                ->whereNotNull('team')->orderBy('assignment_id')->orderBy('student_id')
                ->get(['assignment_id', 'student_id', 'team', 'team_score'])
                ->map(fn ($member) => [$member->assignment_id, $member->student_id, $member->team, $member->team_score !== null]);
            $rows = $rows->map(fn ($row) => $row->getAttributes());
            $counts['currentMonth'] = now(config('classrooms.timezone'))->format('Y-m');
            $revisions = \App\Models\AssignmentSubmission::where('student_id', $user->student?->id)
                ->orderBy('id')->pluck('revision', 'id');
            $teamScores = AssignmentStudent::where('student_id', $user->student?->id)
                ->whereNotNull('team_score')->orderBy('assignment_id')->pluck('team_score', 'assignment_id');
            $counts['version'] = hash('sha256', json_encode([$rows, $teams, $counts, $revisions, $teamScores]));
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
        $periods = $this->assignments($request)->with(['author', 'subject.teacher', 'subject.schoolClass.teacher',
            'submissions' => fn ($files) => $files->where('student_id', $student?->id)->select('id', 'assignment_id', 'filename', 'updated_at', 'score'),
        ])->get()
            ->groupBy(function ($work) {
                $room = $work->subject->schoolClass;
                $created = $room->program !== 'Khmer' && $room->homework_month_policy === 'created';
                return ($work->score_month ?? ($created ? $work->created_at : null) ?? $work->due_date)->format('Y-m');
            })->sortKeysDesc();
        $currentPeriod = now(config('classrooms.timezone'))->format('Y-m');
        $selectedPeriod = $periods->has($currentPeriod) ? $currentPeriod : $periods->keys()->first();
        $calendarYears = $periods->keys()->map(fn ($period) => (int) substr($period, 0, 4))->unique();
        return view('school.assignments.student', compact('periods', 'student', 'currentPeriod', 'selectedPeriod', 'calendarYears'));
    }

    public function index(Request $request, ?Assignment $editing = null)
    {
        $user = $request->user();
        $admin = $user->role === 'administrator';
        $query = $admin
            ? SchoolModules::query('assignments', $user)->latest('due_date')->latest('id')
                ->with(['subject.schoolClass.classGroup', 'participants:id,assignment_id,team'])->withCount('submissions')
            : $this->assignments($request)->with([
                'submissions:id,assignment_id,student_id,filename,updated_at,score,revision', 'submissions.student:id,name',
            ]);
        $query->with(['subject.schoolClass' => fn ($classes) => $classes->withCount('students')]);
        $subjects = $admin ? collect() : SchoolModules::assignmentSubjects($user)->with('schoolClass.classGroup')
            ->orderBy('name')->get()->groupBy('school_class_id');
        $filters = $request->validate([
            'teacher' => $admin ? 'nullable|integer|min:1' : 'exclude',
            'search' => 'nullable|string|max:100', 'state' => 'nullable|in:published,draft,archived',
            'course' => 'nullable|string|max:255', 'grade' => 'nullable|string|max:100', 'term' => 'nullable|string|max:50',
        ]);
        $state = $filters['state'] ?? $editing?->publication_state ?? 'published';
        $search = $filters['search'] ?? '';
        $catalog = SchoolModules::query('assignments', $user)->with('subject.schoolClass')
            ->when($admin, fn ($q) => $q->with(['author:id,name', 'subject.teacher:id,name', 'subject.schoolClass.teacher:id,name']))
            ->select(['id', 'subject_id', 'author_id', 'publication_state', 'term', 'due_date', 'due_time'])
            ->withCount(['participants as teams_count' => fn ($q) => $q->select(DB::raw('count(distinct team)'))])
            ->get();
        $owners = $admin ? $catalog->mapWithKeys(fn ($item) => [
            $item->id => $item->author ?? $item->subject->teacher ?? $item->subject->schoolClass->teacher,
        ]) : collect();
        $teachers = $owners->filter()->unique('id')->sortBy('name');
        if (isset($filters['teacher'])) {
            $catalog = $catalog->filter(fn ($item) => $owners[$item->id]?->id === (int) $filters['teacher']);
        }
        $counts = $catalog->countBy('publication_state');
        $published = $catalog->where('publication_state', 'published');
        $next = $published->map(fn ($item) => $item->deadline())->filter(fn ($date) => $date->isFuture())->min();
        $options = [
            'course' => $catalog->map(fn ($item) => $item->courseLabel())->unique()->sort(),
            'grade' => $catalog->pluck('subject.schoolClass.name')->unique()->sort(SORT_NATURAL),
            'term' => $catalog->pluck('term')->filter(fn ($value) => filled($value))->unique()->sort(SORT_NATURAL),
        ];
        $matching = $catalog->where('publication_state', $state)->filter(fn ($item) =>
            (!isset($filters['course']) || $item->courseLabel() === $filters['course'])
            && (!isset($filters['grade']) || $item->subject->schoolClass->name === $filters['grade'])
            && (!isset($filters['term']) || $item->term === $filters['term']));
        $works = $query->whereKey($matching->modelKeys())->when($search !== '', fn ($q) => $q->where(fn ($match) => $match
            ->whereLike('title', "%$search%")->orWhereLike('description', "%$search%")
            ->orWhereHas('subject', fn ($subject) => $subject->whereLike('name', "%$search%"))))
            ->paginate(12)->withQueryString();

        $examSubjects = $admin
            ? Subject::query()->whereHas('schoolClass', fn ($classes) => $classes->where('program', '!=', 'Khmer'))
            : SchoolModules::assignmentSubjects($user)->whereHas('schoolClass', fn ($classes) => $classes->where('program', '!=', 'Khmer'));
        $onlineExams = Examination::query()->whereNotNull('questions')
            ->whereIn('subject_id', $examSubjects->select('subjects.id'))
            ->with('subject.schoolClass.classGroup')
            ->withCount(['attempts as submissions_count' => fn ($attempts) => $attempts->whereNotNull('submitted_at')])
            ->orderByDesc('date')->orderByDesc('id')->limit(50)->get();

        return view('school.assignments.teacher', compact('admin', 'owners', 'teachers', 'subjects', 'works', 'editing', 'search', 'filters', 'state', 'counts', 'published', 'next', 'options', 'onlineExams'));
    }

    public function publication(Request $request, int $id)
    {
        abort_unless($request->user()->role === 'teacher', 403);
        $state = $request->validate(['state' => 'required|in:archived,published'])['state'];
        DB::transaction(function () use ($request, $id, $state) {
            $work = SchoolModules::query('assignments', $request->user())->lockForUpdate()->findOrFail($id);
            if ($work->publication_state === 'draft' && $state === 'published' && $work->deadline()->isPast()) {
                throw ValidationException::withMessages(['state' => 'Edit the draft and set a future deadline before publishing.']);
            }
            abort_if($state === 'archived' && $work->publication_state !== 'published', 409);
            $work->update(['publication_state' => $state]);
        });

        return redirect()->route('modules.index', ['assignments', 'state' => $state]);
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
            'term' => 'nullable|string|max:50',
            'description' => 'required|string|max:10000',
            'due_date' => ['required', 'date_format:Y-m-d'],
            'score_month' => 'nullable|date_format:Y-m',
            'due_time' => 'sometimes|nullable|date_format:H:i',
            'mode' => 'sometimes|required|in:individual,team',
            'team_size' => 'required_if:mode,team|nullable|integer|min:2|max:32767',
        ]);
        if (isset($data['score_month'])) $data['score_month'] .= '-01';
        if (($data['mode'] ?? null) === 'individual') {
            $data['team_size'] = null;
        }
        unset($data['mode']);
        if ($teacher && !$editing) {
            $data['author_id'] = $request->user()->id;
            $data['publication_state'] = $request->validate(['publication_state' => 'sometimes|in:draft,published'])['publication_state'] ?? 'published';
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
                    $siblings = Assignment::where('author_id', $work->author_id)->where('publication_state', $work->publication_state)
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
            $data['publication_state'] = $work->publication_state ?? $data['publication_state'] ?? 'published';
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

        if (($data['publication_state'] ?? $record->publication_state) === 'draft') {
            return redirect()->route('modules.index', ['assignments', 'state' => 'draft'])->with('success', 'Draft saved.');
        }
        return redirect()->route('modules.index', 'assignments')
            ->with('success', $allClasses ? "Assignment saved for $count classes." :
                ($editing ? 'Assignment updated.' : 'Assignment published.'));
    }

    private function saveClassWork(Assignment $work, array $data, bool $teacher): void
    {
        $previousMonth = ($work->score_month ?? $work->due_date)?->format('Y-m');
        $work->fill($data);
        if ($work->exists && ($work->isDirty('score_month') || $previousMonth !== ($work->score_month ?? $work->due_date)->format('Y-m'))
            && ($work->submissions()->whereNotNull('score')->exists() || $work->participants()->whereNotNull('team_score')->exists())) {
            throw ValidationException::withMessages(['score_month' => 'Keep the original scoring month for graded work.']);
        }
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

    public function leave(Request $request, int $id)
    {
        $student = $this->student($request);
        $team = $request->validate(['team' => 'required|integer|min:1'])['team'];
        DB::transaction(function () use ($request, $id, $student, $team) {
            $work = SchoolModules::query('assignments', $request->user())->lockForUpdate()->findOrFail($id);
            if (!$work->team_size || $work->deadline()->isPast()) {
                throw ValidationException::withMessages(['team' => 'Team changes are closed for this assignment.']);
            }
            if ($work->submissions()->where('student_id', $student->id)->exists()) {
                throw ValidationException::withMessages(['team' => 'Unsubmit your file before leaving the team.']);
            }
            $changed = $work->participants()->where('student_id', $student->id)
                ->where('team', $team)->update(['team' => null]);
            if (!$changed) {
                throw ValidationException::withMessages(['team' => 'You are no longer in that group.']);
            }
        }, 3);

        if ($request->expectsJson()) return response()->noContent();

        return redirect()->route('assignments.inbox')->withFragment('teams-'.$id)
            ->with('success', 'You left the group. You can join another group or start a new one.');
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
            } elseif ($members->where('team', $team)->whereNotNull('team_score')->isNotEmpty()) {
                throw ValidationException::withMessages(['team' => 'That team has already been graded. Choose another team.']);
            }
            AssignmentStudent::upsert([[
                'assignment_id' => $id, 'student_id' => $student->id, 'team' => $team, 'read_at' => now(),
            ]], ['assignment_id', 'student_id'], ['team', 'read_at']);
        }, 3);

        if ($request->expectsJson()) return response()->noContent();

        return back()->with('joined', $id)->with('success', 'You joined a team.');
    }
}
