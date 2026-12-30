<?php

namespace App\Http\Controllers;

use App\Models\Examination;
use App\Models\ExaminationAttempt;
use App\Models\Grade;
use App\Models\Subject;
use App\Models\User;
use App\Support\SchoolModules;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnlineExaminationController extends Controller
{
    private function eligibleSubjects(User $user)
    {
        abort_unless(in_array($user->role, ['teacher', 'administrator'], true), 403);
        $subjects = $user->role === 'administrator'
            ? Subject::query()
            : SchoolModules::assignmentSubjects($user);

        return $subjects->whereHas('schoolClass', fn ($classes) => $classes->where('program', '!=', 'Khmer'))
            ->with(['schoolClass.classGroup', 'schoolClass.schedules' => fn ($lessons) => $lessons->select('id', 'school_class_id', 'day')])
            ->orderBy('name');
    }

    private function classDays(Subject $subject): string
    {
        $days = $subject->schoolClass->classGroup?->class_days;
        if ($days) return $days;

        $scheduled = $subject->schoolClass->schedules->pluck('day');
        return $scheduled->isNotEmpty() && $scheduled->every(fn ($day) => in_array($day, ['Saturday', 'Sunday'], true))
            ? 'weekend' : 'weekday';
    }

    public function index(Request $request)
    {
        $subjectQuery = $this->eligibleSubjects($request->user())->select('subjects.id');
        $rows = Examination::query()->whereNotNull('questions')
            ->whereIn('subject_id', $subjectQuery)
            ->with('subject.schoolClass.classGroup')
            ->withCount(['attempts as submissions_count' => fn ($attempts) => $attempts->whereNotNull('submitted_at')])
            ->orderByDesc('date')->orderByDesc('id')->limit(300)->get();
        $exams = $rows->groupBy(fn ($exam) => $exam->online_group_id ?: 'exam-'.$exam->id)
            ->map(function (Collection $sections) {
                $exam = $sections->sortBy('id')->first();
                $exam->online_subjects = $sections->pluck('subject.name')->filter()->unique()->values();
                $exam->online_total_marks = $sections->sum('total_marks');
                $exam->online_section_count = $sections->count();
                return $exam;
            })->values();

        return view('school.online-exams.index', compact('exams'));
    }

    public function create(Request $request)
    {
        $subjects = $this->eligibleSubjects($request->user())->get();
        $classes = $subjects->groupBy('school_class_id')->map(function (Collection $classSubjects) {
            $room = $classSubjects->first()->schoolClass;
            $room->setRelation('examSubjects', $classSubjects);
            $room->examDays = $this->classDays($classSubjects->first());
            return $room;
        })->sortBy(fn ($room) => [$room->examDays === 'weekend' ? 1 : 0, $room->name, $room->section, $room->session])->values();
        $subjectsByName = $subjects->unique('name')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $courses = $subjectsByName->pluck('name');

        return view('school.online-exams.create', compact('classes', 'subjectsByName', 'courses'));
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $subjects = $this->eligibleSubjects($user)->get();
        $classIds = $subjects->pluck('school_class_id')->unique()->all();
        $courseNames = $subjects->pluck('name')->filter()->unique()->values()->all();
        $data = $request->validate([
            'target_mode' => ['required', Rule::in(['single', 'all'])],
            'target_class_id' => ['required_if:target_mode,single', 'nullable', 'integer', Rule::in($classIds)],
            'class_days' => ['required_if:target_mode,all', 'nullable', Rule::in(['all', 'weekday', 'weekend'])],
            'name' => 'required|string|max:255',
            'instructions' => 'nullable|string|max:5000',
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'start_time' => 'required|date_format:H:i',
            'duration_hours' => 'required|numeric|min:0.5|max:8',
            'sections' => 'required|array|min:1|max:15',
            'sections.*.subject_name' => ['required', 'string', 'max:255', 'distinct', Rule::in($courseNames)],
            'sections.*.questions' => 'required|array|min:1|max:100',
            'sections.*.questions.*.type' => ['required', Rule::in(['written', 'multiple_choice'])],
            'sections.*.questions.*.prompt' => 'required|string|max:5000',
            'sections.*.questions.*.points' => 'required|integer|min:1|max:1000',
            'sections.*.questions.*.choices' => 'sometimes|array|max:8',
            'sections.*.questions.*.choices.*' => 'nullable|string|max:500',
            'sections.*.questions.*.answer' => 'nullable|integer|min:0|max:7',
            'source_file' => 'nullable|file|mimes:pdf,doc,docx,txt,png,jpg,jpeg,mp3,wav,m4a,ogg|max:20480',
        ]);

        $cleanSections = [];
        foreach ($data['sections'] as $sectionIndex => $section) {
            $cleanQuestions = [];
            $sectionTotal = 0;
            foreach ($section['questions'] as $questionIndex => $question) {
                $points = (int) $question['points'];
                $sectionTotal += $points;
                $clean = ['type' => $question['type'], 'prompt' => trim($question['prompt']), 'points' => $points];
                if ($question['type'] === 'multiple_choice') {
                    $choices = collect($question['choices'] ?? [])->map(fn ($choice) => trim((string) $choice))->values();
                    if ($choices->count() < 2 || $choices->contains('') || $choices->count() !== $choices->unique()->count()) {
                        throw ValidationException::withMessages(["sections.$sectionIndex.questions.$questionIndex.choices" => 'Multiple-choice questions need at least two different answer choices.']);
                    }
                    $answer = $question['answer'] ?? null;
                    if ($answer === null || (int) $answer >= $choices->count()) {
                        throw ValidationException::withMessages(["sections.$sectionIndex.questions.$questionIndex.answer" => 'Choose the correct answer for each multiple-choice question.']);
                    }
                    $clean['choices'] = $choices->all();
                    $clean['answer'] = (int) $answer;
                }
                $cleanQuestions[] = $clean;
            }
            if ($sectionTotal < 10) {
                throw ValidationException::withMessages(["sections.$sectionIndex.questions" => 'Each subject section must be worth at least 10 points.']);
            }
            if ($sectionTotal > 99999) {
                throw ValidationException::withMessages(["sections.$sectionIndex.questions" => 'Each subject section must be worth 99,999 points or less.']);
            }
            $cleanSections[] = [
                'subject_name' => $section['subject_name'],
                'questions' => $cleanQuestions,
                'total_marks' => $sectionTotal,
            ];
        }

        $startsAt = Carbon::parse($data['date'], config('classrooms.timezone'))->setTimeFromTimeString($data['start_time']);
        if ($startsAt->lte(now(config('classrooms.timezone')))) {
            throw ValidationException::withMessages(['start_time' => 'Choose a future examination start time.']);
        }

        $subjectsByClass = $subjects->groupBy('school_class_id');
        if ($data['target_mode'] === 'single') {
            $targetClassId = (int) $data['target_class_id'];
            $classSubjects = $subjectsByClass->get($targetClassId, collect());
            foreach ($cleanSections as $sectionIndex => $section) {
                if (!$classSubjects->contains('name', $section['subject_name'])) {
                    throw ValidationException::withMessages(["sections.$sectionIndex.subject_name" => 'Choose a subject assigned to the selected class.']);
                }
            }
            $plans = collect([$targetClassId => $cleanSections]);
        } else {
            $plans = $subjectsByClass->mapWithKeys(function (Collection $classSubjects, $classId) use ($cleanSections, $data) {
                $classDays = $this->classDays($classSubjects->first());
                if ($data['class_days'] !== 'all' && $data['class_days'] !== $classDays) return [];
                $availableNames = $classSubjects->pluck('name')->all();
                $matching = collect($cleanSections)->filter(fn ($section) => in_array($section['subject_name'], $availableNames, true))->values();
                return $matching->isEmpty() ? [] : [$classId => $matching];
            });
            if ($plans->isEmpty()) {
                throw ValidationException::withMessages(['class_days' => 'No eligible classes contain the selected subject sections.']);
            }
        }

        $filePath = $request->file('source_file')?->store('examinations/question-sources', 'local');
        $sourceFileName = $request->file('source_file')?->getClientOriginalName();
        try {
            DB::transaction(function () use ($plans, $subjectsByClass, $data, $filePath, $sourceFileName, $user) {
                foreach ($plans as $classId => $sections) {
                    $classSubjects = $subjectsByClass->get($classId, collect());
                    $groupId = (string) Str::uuid();
                    foreach ($sections as $section) {
                        $subject = $classSubjects->firstWhere('name', $section['subject_name']);
                        if (!$subject) continue;
                        Examination::create([
                            'name' => trim($data['name']),
                            'subject_id' => $subject->id,
                            'date' => $data['date'],
                            'total_marks' => $section['total_marks'],
                            'skill' => $subject->name,
                            'start_time' => $data['start_time'],
                            'duration_minutes' => (int) round((float) $data['duration_hours'] * 60),
                            'questions' => $section['questions'],
                            'instructions' => filled($data['instructions'] ?? null) ? trim($data['instructions']) : null,
                            'source_file_path' => $filePath,
                            'source_file_name' => $filePath ? $this->safeFileName($sourceFileName) : null,
                            'author_id' => $user->id,
                            'online_group_id' => $groupId,
                        ]);
                    }
                }
            });
        } catch (\Throwable $error) {
            if ($filePath) Storage::disk('local')->delete($filePath);
            throw $error;
        }

        return redirect()->route('modules.index', 'assignments')->with('success',
            'Examination saved for '.$plans->count().' class'.($plans->count() === 1 ? '' : 'es').'.')
            ->withFragment('online-examinations');
    }

    private function safeFileName(?string $original): string
    {
        return Str::limit(basename($original ?: 'question-source'), 255, '');
    }

    private function studentGroup(Request $request, int $id): Collection
    {
        $user = $request->user();
        abort_unless($user->role === 'student' && $user->student, 403);
        $selected = SchoolModules::query('examinations', $user)->whereKey($id)->whereNotNull('questions')->firstOrFail();
        $query = Examination::query()->whereNotNull('questions')
            ->whereIn('subject_id', SchoolModules::subjects($user)->select('subjects.id'));
        $selected->online_group_id
            ? $query->where('online_group_id', $selected->online_group_id)
            : $query->whereKey($selected->id);
        $group = $query->with('subject.schoolClass')->orderBy('id')->get();
        abort_if($group->isEmpty(), 404);
        return $group;
    }

    private function teacherGroup(Request $request, int $id): Collection
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['teacher', 'administrator'], true), 403);
        $subjects = $user->role === 'administrator' ? Subject::query() : SchoolModules::assignmentSubjects($user);
        $selected = Examination::query()->whereKey($id)->whereNotNull('questions')
            ->whereIn('subject_id', $subjects->select('subjects.id'))->firstOrFail();
        $query = Examination::query()->whereNotNull('questions')
            ->whereIn('subject_id', $subjects->select('subjects.id'));
        $selected->online_group_id
            ? $query->where('online_group_id', $selected->online_group_id)
            : $query->whereKey($selected->id);
        $group = $query->with('subject.schoolClass')->orderBy('id')->get();
        abort_if($group->isEmpty(), 404);
        return $group;
    }

    private function displaySections(Collection $group): Collection
    {
        return $group->map(function (Examination $exam) {
            $questions = collect($exam->questions)->map(function ($question) {
                unset($question['answer']);
                return $question;
            })->all();
            return ['exam' => $exam, 'questions' => $questions];
        });
    }

    public function take(Request $request, int $id)
    {
        $group = $this->studentGroup($request, $id);
        $exam = $group->first();
        $student = $request->user()->student;
        $attempt = $exam->attempts()->where('student_id', $student->id)->first();
        $now = now(config('classrooms.timezone'));
        $startsAt = $exam->startsAt();
        $endsAt = $exam->endsAt();
        $available = $startsAt && $endsAt && $now->greaterThanOrEqualTo($startsAt) && $now->lessThanOrEqualTo($endsAt);
        if (!$attempt && $available) {
            $attempt = $exam->attempts()->firstOrCreate(['student_id' => $student->id], ['started_at' => $now]);
        }
        $sections = $this->displaySections($group);
        $totalMarks = $group->sum('total_marks');

        return view('school.online-exams.take', compact('exam', 'sections', 'attempt', 'startsAt', 'endsAt', 'available', 'totalMarks'));
    }

    public function submit(Request $request, int $id)
    {
        $group = $this->studentGroup($request, $id);
        $exam = $group->first();
        $student = $request->user()->student;
        $attempt = $exam->attempts()->where('student_id', $student->id)->firstOrFail();
        if ($attempt->submitted_at) return redirect()->route('online-exams.take', $exam->id)->with('success', 'Your answers have already been submitted.');
        if (now(config('classrooms.timezone'))->gt($exam->endsAt()->copy()->addSeconds(30))) {
            throw ValidationException::withMessages(['answers' => 'The examination time has ended. Answers were not submitted.']);
        }
        $data = $request->validate([
            'answers' => 'nullable|array',
            'answers.*' => 'nullable|array',
            'answers.*.*' => 'nullable|string|max:5000',
        ]);
        $answers = [];
        $scores = [];
        $sectionTotals = [];
        $overall = 0;
        $needsReview = false;
        foreach ($group as $section) {
            $sectionAnswers = $data['answers'][$section->id] ?? [];
            $answers[$section->id] = [];
            $scores[$section->id] = [];
            $sectionTotal = 0;
            foreach ($section->questions as $index => $question) {
                $answer = $sectionAnswers[$index] ?? null;
                if ($question['type'] === 'multiple_choice' && $answer !== null
                    && filter_var($answer, FILTER_VALIDATE_INT) === false) {
                    throw ValidationException::withMessages(["answers.$section->id.$index" => 'Select one of the listed answer choices.']);
                }
                if ($question['type'] === 'multiple_choice' && $answer !== null
                    && (int) $answer >= count($question['choices'] ?? [])) {
                    throw ValidationException::withMessages(["answers.$section->id.$index" => 'Select one of the listed answer choices.']);
                }
                $answers[$section->id][$index] = $answer === null ? null : trim($answer);
                if ($question['type'] === 'multiple_choice') {
                    $score = isset($answer) && (int) $answer === (int) $question['answer'] ? (int) $question['points'] : 0;
                    $scores[$section->id][$index] = $score;
                    $sectionTotal += $score;
                } else {
                    $scores[$section->id][$index] = null;
                    $needsReview = true;
                }
            }
            $sectionTotals[$section->id] = $sectionTotal;
            $overall += $sectionTotal;
        }

        DB::transaction(function () use ($attempt, $group, $answers, $scores, $sectionTotals, $overall, $needsReview, $student) {
            $locked = ExaminationAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($locked->submitted_at) return;
            $locked->update([
                'answers' => $answers,
                'question_scores' => $scores,
                'marks' => $needsReview ? null : $overall,
                'submitted_at' => now(config('classrooms.timezone')),
                'graded_at' => $needsReview ? null : now(config('classrooms.timezone')),
            ]);
            if (!$needsReview) {
                foreach ($group as $section) {
                    Grade::updateOrCreate(
                        ['student_id' => $student->id, 'examination_id' => $section->id],
                        ['marks' => $sectionTotals[$section->id], 'remarks' => 'Automatically scored online examination.']
                    );
                }
            }
        });

        return redirect()->route('online-exams.take', $exam->id)->with('success', $needsReview
            ? 'Your answers were submitted. Your teacher will score the written answers.'
            : 'Your answers were submitted and the multiple-choice questions were scored.');
    }

    public function source(Request $request, int $id)
    {
        $group = $request->user()->role === 'student'
            ? $this->studentGroup($request, $id)
            : $this->teacherGroup($request, $id);
        $exam = $group->first();
        abort_unless($exam->source_file_path && Storage::disk('local')->exists($exam->source_file_path), 404);
        return Storage::disk('local')->download($exam->source_file_path, $exam->source_file_name ?: 'question-source');
    }

    public function attempts(Request $request, int $id)
    {
        $group = $this->teacherGroup($request, $id);
        $exam = $group->first();
        $sections = $this->displaySections($group);
        $attempts = $exam->attempts()->with('student:id,name,student_number')
            ->whereNotNull('submitted_at')->orderBy('submitted_at')->get();
        $totalMarks = $group->sum('total_marks');
        return view('school.online-exams.attempts', compact('exam', 'sections', 'attempts', 'totalMarks'));
    }

    public function grade(Request $request, int $id, int $attemptId)
    {
        $group = $this->teacherGroup($request, $id);
        $exam = $group->first();
        $attempt = $exam->attempts()->with('student')->whereKey($attemptId)->whereNotNull('submitted_at')->firstOrFail();
        $data = $request->validate([
            'scores' => 'nullable|array',
            'scores.*' => 'nullable|array',
            'scores.*.*' => 'nullable|numeric|min:0|max:1000',
        ]);
        $scores = $attempt->question_scores ?? [];
        $sectionTotals = [];
        $overall = 0;
        foreach ($group as $section) {
            $sectionScores = $scores[$section->id] ?? [];
            $sectionTotal = 0;
            foreach ($section->questions as $index => $question) {
                if ($question['type'] === 'multiple_choice') {
                    $score = (float) ($sectionScores[$index] ?? 0);
                } else {
                    $raw = $data['scores'][$section->id][$index] ?? null;
                    if ($raw === null || (float) $raw > (float) $question['points']) {
                        throw ValidationException::withMessages(["scores.{$section->id}.$index" => 'Enter a score from zero to the points available for each written answer.']);
                    }
                    $score = round((float) $raw, 2);
                    $sectionScores[$index] = $score;
                }
                $sectionTotal += $score;
            }
            $scores[$section->id] = $sectionScores;
            $sectionTotals[$section->id] = $sectionTotal;
            $overall += $sectionTotal;
        }
        DB::transaction(function () use ($request, $group, $exam, $attempt, $scores, $sectionTotals, $overall) {
            $locked = ExaminationAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'question_scores' => $scores,
                'marks' => $overall,
                'graded_by' => $request->user()->id,
                'graded_at' => now(config('classrooms.timezone')),
            ]);
            foreach ($group as $section) {
                Grade::updateOrCreate(
                    ['student_id' => $locked->student_id, 'examination_id' => $section->id],
                    ['marks' => $sectionTotals[$section->id], 'remarks' => 'Online examination scored by teacher.']
                );
            }
        });

        return redirect()->route('online-exams.attempts', $exam->id)->with('success', 'Scores saved for '.$attempt->student->name.'.');
    }
}
