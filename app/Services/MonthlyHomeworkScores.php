<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\SchoolClass;
use Carbon\CarbonImmutable;

class MonthlyHomeworkScores
{
    public function assignments(SchoolClass $room)
    {
        return Assignment::whereIn('subject_id', $room->subjects()->select('subjects.id'))
            ->whereIn('publication_state', ['published', 'archived']);
    }

    public function calculate(SchoolClass $room, array $studentIds, string $month): array
    {
        return $this->report($room, $studentIds, $month, false)['marks'];
    }

    public function report(SchoolClass $room, array $studentIds, string $month, bool $details = true): array
    {
        $start = CarbonImmutable::parse($month.'-01');
        $works = $this->assignments($room)
            ->where('due_date', '>=', $start->toDateString())
            ->where('due_date', '<', $start->addMonth()->toDateString())
            ->with(['submissions' => fn ($q) => $q->whereIn('student_id', $studentIds)
                ->select('assignment_id', 'student_id', 'score')])
            ->orderBy('due_date')->orderBy('due_time')->orderBy('id')
            ->get(['id', 'title', 'subject_id', 'due_date', 'due_time', 'publication_state', 'team_size']);
        if ($details) $works->load('subject:id,name');
        $works->whereNotNull('team_size')->load('participants:assignment_id,student_id,team,team_score');

        $scores = [];
        $assignments = [];
        $students = [];
        foreach ($works as $work) {
            $files = $work->submissions->keyBy('student_id');
            $members = $work->team_size ? $work->participants->toBase()->keyBy('student_id') : collect();
            $submittedTeams = $members->only($files->keys())->whereNotNull('team')->keyBy('team');
            $missingIsZero = $work->deadline()->isPast();
            if ($details) {
                $assignments[] = [
                    'title' => $work->title, 'subject' => $work->subject?->name,
                    'due' => $work->deadline()->format('M j, Y, g:i A'),
                    'team' => (bool) $work->team_size, 'archived' => $work->publication_state === 'archived',
                ];
            }
            foreach ($studentIds as $id) {
                $file = $files->get($id);
                $member = $members->get($id);
                $score = $member?->team_score ?? $file?->score;
                $submitted = $score !== null || $file || $submittedTeams->has($member?->team);
                if ($details) {
                    $students[$id] ??= ['completed' => 0, 'items' => []];
                    if ($submitted) $students[$id]['completed']++;
                    $students[$id]['items'][] = $score !== null ? (float) $score
                        : ($submitted ? 'Pending grading' : ($missingIsZero ? 'Missing' : 'Not due yet'));
                }
                if ($score !== null || (!$submitted && $missingIsZero)) {
                    $scores[$id][$work->subject_id][] = (float) ($score ?? 0);
                }
            }
        }

        // Average within each subject first so extra assignments do not increase its weight.
        $marks = [];
        foreach ($scores as $id => $subjects) {
            $marks[$id] = round(collect($subjects)->avg(fn ($values) => array_sum($values) / count($values)), 2);
        }
        return compact('marks', 'assignments', 'students');
    }
}
