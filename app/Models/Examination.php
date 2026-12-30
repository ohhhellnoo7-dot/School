<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Examination extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date', 'score_scheme' => 'array', 'questions' => 'array'];
    }

    public function attempts()
    {
        return $this->hasMany(ExaminationAttempt::class);
    }

    public function startsAt(): ?\Illuminate\Support\Carbon
    {
        if (!$this->start_time) return null;
        return $this->date->copy()->setTimezone(config('classrooms.timezone'))
            ->setTimeFromTimeString($this->start_time);
    }

    public function endsAt(): ?\Illuminate\Support\Carbon
    {
        return $this->startsAt()?->addMinutes((int) $this->duration_minutes);
    }

    public function isOnline(): bool
    {
        return is_array($this->questions) && count($this->questions) > 0;
    }

    public function scopeOnePerOnlineGroup($query)
    {
        return $query->where(fn ($rows) => $rows->whereNull('online_group_id')
            ->orWhereNotExists(fn ($earlier) => $earlier->selectRaw('1')->from('examinations as earlier_online_exam')
                ->whereColumn('earlier_online_exam.online_group_id', 'examinations.online_group_id')
                ->whereColumn('earlier_online_exam.id', '<', 'examinations.id')));
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }
}
