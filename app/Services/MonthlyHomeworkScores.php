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
        $start = CarbonImmutable::parse($month.'-01');
        $works = $this->assignments($room)
            ->where('due_date', '>=', $start->toDateString())
            ->where('due_date', '<', $start->addMonth()->toDateString())
            ->with(['submissions' => fn ($q) => $q->whereIn('student_id', $studentIds)
                ->select('assignment_id', 'student_id', 'score')])
            ->get(['id', 'subject_id', 'due_date', 'due_time', 'publication_state', 'team_size']);
        $works->whereNotNull('team_size')->load('participants:assignment_id,student_id,team,team_score');

        $scores = [];
        foreach ($works as $work) {
            $files = $work->submissions->keyBy('student_id');
            $members = $work->team_size ? $work->participants->toBase()->keyBy('student_id') : collect();
            $submittedTeams = $members->only($files->keys())->whereNotNull('team')->keyBy('team');
            $missingIsZero = $work->publication_state === 'published' && $work->deadline()->isPast();
            foreach ($studentIds as $id) {
                $file = $files->get($id);
                $member = $members->get($id);
                $score = $member?->team_score ?? $file?->score;
                $submitted = $file || $submittedTeams->has($member?->team);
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
        return $marks;
    }
}
