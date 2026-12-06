<?php

namespace App\Models;

use App\Models\Concerns\ExcludesSchoolHolidayAttendance;
use Illuminate\Database\Eloquent\Model;

class TeacherSessionAttendance extends Model
{
    use ExcludesSchoolHolidayAttendance;

    protected $guarded = [];

    public function setDateAttribute($value): void
    {
        $this->attributes['date'] = \Carbon\Carbon::parse($value)->toDateString();
    }

    protected function casts(): array
    {
        return ['date' => 'date', 'scanned_at' => 'datetime', 'scheduled_start' => 'datetime', 'scheduled_end' => 'datetime', 'checked_out_at' => 'datetime', 'admin_confirmed' => 'boolean'];
    }

    public function recordedStart(): ?\Illuminate\Support\Carbon
    {
        return $this->scanned_at ?? ($this->admin_confirmed ? $this->scheduled_start : null);
    }

    public function recordedEnd(): ?\Illuminate\Support\Carbon
    {
        return $this->checked_out_at ?? ($this->admin_confirmed ? $this->scheduled_end : null);
    }
}
