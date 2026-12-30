<?php

namespace App\Http\Controllers;

use App\Models\Examination;
use App\Models\ExaminationAttempt;
use App\Models\Grade;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\SchoolModules;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnlineExaminationController extends Controller
{
    private const SKILLS = ['Vocabulary', 'Reading', 'Listening', 'Grammar', 'Writing'];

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

    public function create(Request $request)
    {
        $subjects = $this->eligibleSubjects($request->user())->get();
        $classes = $subjects->groupBy('school_class_id')->map(function ($classSubjects) {
            $room = $classSubjects->first()->schoolClass;
            $days = $room->classGroup?->class_days;
            if (!$days) {
                $scheduledDays = $room->schedules->pluck('day');
                $days = $scheduledDays->isNotEmpty() && $scheduledDays->every(fn ($day) => in_array($day, ['Saturday', 'Sunday'], true))
                    ? 'weekend' : 'weekday';
            }
            $room->setRelation('examSubjects', $classSubjects);
            $room->examDays = $days;
            return $room;
        })->sortBy(fn ($room) => [$room->examDays === 'weekend' ? 1 : 0, $room->name, $room->section, $room->session])->values();
        $courses = $subjects->pluck('name')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();

        return view('school.online-exams.create', compact('classes', 'courses'));
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $subjects = $this->eligibleSubjects($user)->get();
        $classIds = $subjects->pluck('school_class_id')->unique()->all();
        $subjectIds = $subjects->modelKeys();
        $courseNames = $subjects->pluck('name')->filter()->unique()->values()->all();
        $data = $request->validate([
            'target_mode' => ['required', Rule::in(['single', 'all'])],
            'target_class_id' => ['required_if:target_mode,single', 'nullable', 'integer', Rule::in($classIds)],
            'subject_id' => ['required_if:target_mode,single', 'nullable', 'integer', Rule::in($subjectIds)],
            'course_name' => ['required_if:target_mode,all', 'nullable', 'string', Rule::in($courseNames)],
            'class_days' => ['required_if:target_mode,all', 'nullable', Rule::in(['all', 'weekday', 'weekend'])],
            'skill' => ['required', Rule::in(self::SKILLS)],
            'name' => 'required|string|max:255',
            'instructions' => 'nullable|string|max:5000',
            'date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'start_time' => 'required|date_format:H:i',
            'duration_hours' => 'required|numeric|min:0.5|max:8',
            'questions' => 'required|array|min:1|max:100',
            'questions.*.type' => ['required', Rule::in(['written', 'multiple_choice'])],
            'questions.*.prompt' => 'required|string|max:5000',
            'questions.*.points' => 'required|integer|min:1|max:1000',
            'questions.*.choices' => 'sometimes|array|max:8',
            'questions.*.choices.*' => 'nullable|string|max:500',
            'questions.*.answer' => 'nullable|integer|min:0|max:7',
            'source_file' => 'nullable|file|mimes:pdf,doc,docx,txt,png,jpg,jpeg,mp3,wav,m4a,ogg|max:20480',
        ]);

        $questions = [];
        $total = 0;
        foreach ($data['questions'] as $index => $question) {
            $points = (int) $question['points'];
            $total += $points;
            $clean = [
                'type' => $question['type'],
                'prompt' => trim($question['prompt']),
                'points' => $points,
            ];
            if ($question['type'] === 'multiple_choice') {
                $choices = collect($question['choices'] ?? [])->map(fn ($choice) => trim((string) $choice))->values();
                if ($choices->count() < 2 || $choices->contains('') || $choices->count() !== $choices->unique()->count()) {
                    throw ValidationException::withMessages(["questions.$index.choices" => 'Multiple-choice questions need at least two different answer choices.']);
                }
                $answer = $question['answer'] ?? null;
                if ($answer === null || (int) $answer >= $choices->count()) {
                    throw ValidationException::withMessages(["questions.$index.answer" => 'Choose the correct answer for each multiple-choice question.']);
                }
                $clean['choices'] = $choices->all();
                $clean['answer'] = (int) $answer;
            }
            $questions[] = $clean;
        }
        if ($total < 10) {
            throw ValidationException::withMessages(['questions' => 'The examination must be worth at least 10 points.']);
        }

        $startsAt = Carbon::parse($data['date'], config('classrooms.timezone'))
            ->setTimeFromTimeString($data['start_time']);
        if ($startsAt->lte(now(config('classrooms.timezone')))) {
            throw ValidationException::withMessages(['start_time' => 'Choose a future examination start time.']);
        }

        if ($data['target_mode'] === 'single') {
            $subject = $subjects->firstWhere('id', (int) $data['subject_id']);
            if (!$subject || (int) $subject->school_class_id !== (int) $data['target_class_id']) {
                throw ValidationException::withMessages(['subject_id' => 'Choose a course belonging to the selected class.']);
            }
            $targets = collect([$subject]);
        } else {
            $targets = $subjects->filter(fn ($subject) => $subject->name === $data['course_name'])
                ->filter(function ($subject) use ($data) {
                    if ($data['class_days'] === 'all') return true;
                    $days = $subject->schoolClass->classGroup?->class_days;
                    if (!$days) {
                        $scheduled = $subject->schoolClass->schedules->pluck('day');
                        $days = $scheduled->isNotEmpty() && $scheduled->every(fn ($day) => in_array($day, ['Saturday', 'Sunday'], true))
                            ? 'weekend' : 'weekday';
                    }
                    return $days === $data['class_days'];
                })->unique('school_class_id')->values();
            if ($targets->isEmpty()) {
                throw ValidationException::withMessages(['class_days' => 'No eligible classes match this course and weekday/weekend choice.']);
            }
        }

        $filePath = $request->file('source_file')?->store('examinations/question-sources', 'local');
        $sourceFileName = $request->file('source_file')?->getClientOriginalName();
        try {
            DB::transaction(function () use ($targets, $data, $questions, $total, $filePath, $sourceFileName, $user) {
                foreach ($targets as $subject) {
                    Examination::create([
                        'name' => trim($data['name']),
                        'subject_id' => $subject->id,
                        'date' => $data['date'],
                        'total_marks' => $total,
                        'skill' => $data['skill'],
                        'start_time' => $data['start_time'],
                        'duration_minutes' => (int) round((float) $data['duration_hours'] * 60),
                        'questions' => $questions,
                        'instructions' => filled($data['instructions'] ?? null) ? trim($data['instructions']) : null,
                        'source_file_path' => $filePath,
                        'source_file_name' => $filePath ? $this->safeFileName($sourceFileName) : null,
                        'author_id' => $user->id,
                    ]);
                }
            });
        } catch (\Throwable $error) {
            if ($filePath) Storage::disk('local')->delete($filePath);
            throw $error;
        }

        $message = $data['target_mode'] === 'all'
            ? 'Examination published to '.$targets->count().' classes.'
            : 'Examination published to the selected class.';

        return redirect()->route('modules.index', ['assignments', 'state' => 'published'])
            ->with('success', $message)->withFragment('online-examinations');
    }

    private function safeFileName(?string $original): string
    {
        return \Illuminate\Support\Str::limit(basename($original ?: 'question-source'), 255, '');
    }

    private function examForStudent(Request $request, int $id): Examination
    {
        abort_unless($request->user()->role === 'student' && $request->user()->student, 403);
        return SchoolModules::query('examinations', $request->user())->whereKey($id)
            ->whereNotNull('questions')->with('subject.schoolClass')->firstOrFail();
    }

    private function examForTeacher(Request $request, int $id): Examination
    {
        $user = $request->user();
        abort_unless(in_array($user->role, ['teacher', 'administrator'], true), 403);
        $subjects = $user->role === 'administrator' ? Subject::query() : SchoolModules::assignmentSubjects($user);
        return Examination::whereKey($id)->whereNotNull('questions')->whereIn('subject_id', $subjects->select('id'))
            ->with('subject.schoolClass')->firstOrFail();
    }

    public function take(Request $request, int $id)
    {
        $exam = $this->examForStudent($request, $id);
        $student = $request->user()->student;
        $attempt = $exam->attempts()->where('student_id', $student->id)->first();
        $now = now(config('classrooms.timezone'));
        $startsAt = $exam->startsAt();
        $endsAt = $exam->endsAt();
        $available = $startsAt && $endsAt && $now->greaterThanOrEqualTo($startsAt) && $now->lessThanOrEqualTo($endsAt);
        if (!$attempt && $available) {
            $attempt = $exam->attempts()->firstOrCreate(
                ['student_id' => $student->id], ['started_at' => $now]
            );
        }

        $questions = collect($exam->questions)->map(function ($question) {
            unset($question['answer']);
            return $question;
        })->all();

        return view('school.online-exams.take', compact('exam', 'attempt', 'questions', 'startsAt', 'endsAt', 'available'));
    }

    public function submit(Request $request, int $id)
    {
        $exam = $this->examForStudent($request, $id);
        $student = $request->user()->student;
        $attempt = $exam->attempts()->where('student_id', $student->id)->firstOrFail();
        if ($attempt->submitted_at) return redirect()->route('online-exams.take', $exam->id)->with('success', 'Your answers have already been submitted.');
        if (now(config('classrooms.timezone'))->gt($exam->endsAt()->copy()->addSeconds(30))) {
            throw ValidationException::withMessages(['answers' => 'The examination time has ended. Answers were not submitted.']);
        }
        $data = $request->validate(['answers' => 'nullable|array', 'answers.*' => 'nullable|string|max:5000']);
        $answers = [];
        foreach ($exam->questions as $index => $question) {
            $answer = $data['answers'][$index] ?? null;
            if ($question['type'] === 'multiple_choice' && $answer !== null
                && filter_var($answer, FILTER_VALIDATE_INT) === false) {
                throw ValidationException::withMessages(["answers.$index" => 'Select one of the listed answer choices.']);
            }
            if ($question['type'] === 'multiple_choice' && $answer !== null
                && (int) $answer >= count($question['choices'] ?? [])) {
                throw ValidationException::withMessages(["answers.$index" => 'Select one of the listed answer choices.']);
            }
            $answers[$index] = $answer === null ? null : trim($answer);
        }
        $scoreByQuestion = [];
        $autoTotal = 0;
        $needsReview = false;
        foreach ($exam->questions as $index => $question) {
            if ($question['type'] === 'multiple_choice') {
                $earned = isset($answers[$index]) && (int) $answers[$index] === (int) $question['answer']
                    ? (int) $question['points'] : 0;
                $scoreByQuestion[$index] = $earned;
                $autoTotal += $earned;
            } else {
                $scoreByQuestion[$index] = null;
                $needsReview = true;
            }
        }

        DB::transaction(function () use ($attempt, $exam, $answers, $scoreByQuestion, $autoTotal, $needsReview, $student) {
            $locked = ExaminationAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($locked->submitted_at) return;
            $locked->update([
                'answers' => $answers,
                'question_scores' => $scoreByQuestion,
                'marks' => $needsReview ? null : $autoTotal,
                'submitted_at' => now(config('classrooms.timezone')),
            ]);
            if (!$needsReview) {
                Grade::updateOrCreate(
                    ['student_id' => $student->id, 'examination_id' => $exam->id],
                    ['marks' => $autoTotal, 'remarks' => 'Automatically scored online examination.']
                );
            }
        });

        return redirect()->route('online-exams.take', $exam->id)->with('success', $needsReview
            ? 'Your answers were submitted. Your teacher will score the written questions.'
            : 'Your answers were submitted and your multiple-choice score is ready.');
    }

    public function source(Request $request, int $id)
    {
        $user = $request->user();
        if ($user->role === 'student') {
            $exam = $this->examForStudent($request, $id);
        } else {
            $exam = $this->examForTeacher($request, $id);
        }
        abort_unless($exam->source_file_path && Storage::disk('local')->exists($exam->source_file_path), 404);
        return Storage::disk('local')->download($exam->source_file_path, $exam->source_file_name ?: 'question-source');
    }

    public function attempts(Request $request, int $id)
    {
        $exam = $this->examForTeacher($request, $id);
        $attempts = $exam->attempts()->with('student:id,name,student_number')
            ->whereNotNull('submitted_at')->orderBy('submitted_at')->get();
        return view('school.online-exams.attempts', compact('exam', 'attempts'));
    }

    public function grade(Request $request, int $id, int $attemptId)
    {
        $exam = $this->examForTeacher($request, $id);
        $attempt = $exam->attempts()->with('student')->whereKey($attemptId)->whereNotNull('submitted_at')->firstOrFail();
        $data = $request->validate(['scores' => 'nullable|array', 'scores.*' => 'nullable|numeric|min:0|max:1000']);
        $scores = $attempt->question_scores ?? [];
        $total = 0;
        foreach ($exam->questions as $index => $question) {
            if ($question['type'] === 'multiple_choice') {
                $score = (float) ($scores[$index] ?? 0);
            } else {
                $raw = $data['scores'][$index] ?? null;
                if ($raw === null || (float) $raw > (float) $question['points']) {
                    throw ValidationException::withMessages(["scores.$index" => 'Enter a score from zero to the points available for each written answer.']);
                }
                $score = round((float) $raw, 2);
                $scores[$index] = $score;
            }
            $total += $score;
        }
        DB::transaction(function () use ($request, $exam, $attempt, $scores, $total) {
            $locked = ExaminationAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'question_scores' => $scores,
                'marks' => $total,
                'graded_by' => $request->user()->id,
                'graded_at' => now(config('classrooms.timezone')),
            ]);
            Grade::updateOrCreate(
                ['student_id' => $locked->student_id, 'examination_id' => $exam->id],
                ['marks' => $total, 'remarks' => 'Online examination scored by teacher.']
            );
        });

        return redirect()->route('online-exams.attempts', $exam->id)->with('success', 'Score saved for '.$attempt->student->name.'.');
    }
}
