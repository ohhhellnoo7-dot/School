<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Assignment extends Model
{
    protected $guarded = [];

    public static function pendingReviewsFor(User $teacher): int
    {
        abort_unless($teacher->role === 'teacher', 403);
        $published = \App\Support\SchoolModules::query('assignments', $teacher)
            ->where('publication_state', 'published')->select('id');

        return AssignmentSubmission::whereIn('assignment_id', $published)->whereNull('score')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('assignment_students as member')
                ->whereColumn('member.assignment_id', 'assignment_submissions.assignment_id')
                ->whereColumn('member.student_id', 'assignment_submissions.student_id')
                ->whereNotNull('member.team_score'))
            ->count();
    }

    public function courseLabel(): string
    {
        $room = $this->subject->schoolClass;
        return $this->author_id && $room->program !== 'Khmer'
            ? $room->program.' · '.$room->grade_section
            : $this->subject->name;
    }

    public static function unreadCountFor(User $user): int
    {
        if ($user->role !== 'student' || !$user->student) {
            return 0;
        }

        return \App\Support\SchoolModules::query('assignments', $user)
            ->whereDoesntHave('participants', fn ($rows) => $rows
                ->where('student_id', $user->student->id)->whereNotNull('read_at'))
            ->count();
    }

    public function author()
    {
        return $this->belongsTo(User::class);
    }

    public function submissions()
    {
        return $this->hasMany(AssignmentSubmission::class);
    }

    public function participants()
    {
        return $this->hasMany(AssignmentStudent::class);
    }

    public function deadline()
    {
        return $this->due_date->copy()->setTimeFromTimeString($this->due_time ?: '23:59:59');
    }

    public function scopeByDeadline($query, bool $overdue = false)
    {
        $now = now();
        return $query->where(fn ($dates) => $dates
            ->whereDate('due_date', $overdue ? '<' : '>', $now)
            ->orWhere(fn ($today) => $today->whereDate('due_date', $now)
                ->where(fn ($time) => $time->whereTime('due_time', $overdue ? '<' : '>=', $now)
                    ->when(!$overdue, fn ($legacy) => $legacy->orWhereNull('due_time')))));
    }

    protected function casts(): array
    {
        return ['due_date' => 'date', 'score_month' => 'date'];
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }
}
