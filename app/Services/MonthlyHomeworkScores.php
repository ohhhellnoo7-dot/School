<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\SchoolClass;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MonthlyHomeworkScores
{
    public function assignments(SchoolClass $room)
    {
        return Assignment::whereIn('subject_id', $room->subjects()->select('subjects.id'))
            ->whereIn('publication_state', ['published', 'archived']);
    }

    public function calculate(SchoolClass $room, array $studentIds, string $month): array
    {
        return $this->report($room, $studentIds, $month)['marks'];
    }

    public function report(SchoolClass $room, array $studentIds, string $month, bool $allowCorrections = false): array
    {
        $saved = DB::table('homework_finalizations')->where('school_class_id', $room->id)
            ->where('month', $month.'-01')->latest('id')->first();
        if ($saved) {
            $report = json_decode($saved->report, true, 512, JSON_THROW_ON_ERROR);
            foreach (['students', 'marks'] as $key) {
                $report[$key] = array_intersect_key($report[$key], array_flip($studentIds));
            }
            $report['revision'] = $saved->id;
        } else {
            $report = $this->live($room, $studentIds, $month, $allowCorrections);
        }

        $manual = DB::table('english_activity_scores')->where('school_class_id', $room->id)
            ->where('month', $month.'-01')->where('activity', 'homework')
            ->whereIn('student_id', array_keys($report['students']))->pluck('marks', 'student_id');
        foreach ($manual as $id => $score) {
            $report['students'][$id]['manual'] = true;
            $report['marks'][$id] = (float) $score;
        }
        return $report;
    }

    public function live(SchoolClass $room, array $studentIds, string $month, bool $allowCorrections = false): array
    {
        $start = CarbonImmutable::parse($month.'-01', 'Asia/Phnom_Penh');
        $policy = $room->homework_month_policy ?? 'deadline';
        $date = DB::raw($policy === 'created' ? 'COALESCE(score_month, created_at)' : 'COALESCE(score_month, due_date)');
        // A policy or deadline change must not move a finalized assignment into a second month.
        $latest = DB::table('homework_finalizations')->where('school_class_id', $room->id)
            ->where('month', '!=', $month.'-01')->groupBy('month')->selectRaw('max(id)');
        $locked = DB::table('homework_finalizations')->whereIn('id', $latest)
            ->select('report->assignment_ids as ids')->get()
            ->flatMap(fn ($row) => json_decode($row->ids ?? '[]', true, 512, JSON_THROW_ON_ERROR));
        $works = $this->assignments($room)
            ->whereIntegerNotInRaw('id', $locked->all())
            ->where($date, '>=', $start->toDateString())
            ->where($date, '<', $start->addMonth()->toDateString())
            ->with(['subject:id,name', 'submissions' => fn ($q) => $q
                ->select('id', 'assignment_id', 'student_id', 'score', 'revision')->orderBy('id')])
            ->orderBy('subject_id')->orderBy('due_date')->orderBy('id')
            ->get(['id', 'title', 'subject_id', 'due_date', 'due_time', 'team_size']);
        $works->whereNotNull('team_size')->load('participants:assignment_id,student_id,team,team_score');

        // A historical exam row alone does not establish enrollment in this class.
        $studentIds = $room->students()->whereIn('students.id', $studentIds)->distinct()->pluck('students.id')->all();
        $students = array_fill_keys($studentIds, [
            'subjects'=>[], 'eligible'=>0, 'graded'=>0, 'missing'=>0, 'pending'=>0,
        ]);
        $now = now('Asia/Phnom_Penh');
        foreach ($works as $work) {
            $files = $work->submissions->keyBy('student_id');
            $members = $work->team_size ? $work->participants->toBase()->keyBy('student_id') : collect();
            $submittedTeams = $members->only($files->keys())->whereNotNull('team')->keyBy('team');
            $deadline = $work->deadline()->shiftTimezone('Asia/Phnom_Penh');
            $overdue = $deadline->lt($now);
            foreach ($studentIds as $id) {
                $file = $files->get($id);
                $member = $members->get($id);
                $score = $member?->team_score ?? $file?->score;
                $submitted = $file || ($member?->team && $submittedTeams->has($member->team));
                $state = $score !== null ? 'graded' : ($submitted ? 'pending' : ($overdue ? 'missing' : 'upcoming'));
                if ($state !== 'upcoming') $students[$id][$state]++;
                $subject = &$students[$id]['subjects'][$work->subject_id];
                $subject['name'] = $work->subject->name;
                $item = [
                    'title'=>$work->title, 'due'=>$deadline->format('M j, Y g:i A'), 'team'=>(bool) $work->team_size,
                    'state'=>$state, 'score'=>$score !== null ? min(10, max(0, (float) $score)) : ($state === 'missing' ? 0 : null),
                ];
                if ($allowCorrections && $file) {
                    $item['correction'] = route('assignments.score', [$work->id, $file->id]);
                    $item['revision'] = $file->revision ?? 'legacy';
                }
                $subject['items'][] = $item;
                unset($subject);
            }
        }

        // Average within each subject first so extra assignments do not increase its weight.
        $marks = [];
        foreach ($students as $id => &$student) {
            $averages = [];
            foreach ($student['subjects'] as &$subject) {
                $average = collect($subject['items'])->avg('score');
                if ($average !== null) $averages[] = $average;
                $subject['average'] = $average === null ? null : number_format($average, 2, '.', '');
            }
            unset($subject);
            $student['eligible'] = count($averages);
            if ($averages) $marks[$id] = round(array_sum($averages) / count($averages), 2);
        }
        unset($student);
        return compact('marks', 'students', 'policy', 'month') + ['revision'=>0, 'assignment_ids'=>$works->modelKeys()];
    }
}
