<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeSalaryProfile extends Model
{
    protected $guarded = [];

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id')->withoutGlobalScope('archived');
    }

    protected function casts(): array
    {
        return ['service_started_on' => 'date', 'day_sessions' => 'integer', 'evening_sessions' => 'integer'];
    }
}
