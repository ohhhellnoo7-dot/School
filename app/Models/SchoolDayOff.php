<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Carbon\CarbonImmutable;

class SchoolDayOff extends Model
{
    protected $table = 'school_days_off';
    protected $guarded = [];
    protected $casts = ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'cancelled_at' => 'datetime'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function startsOn(): Attribute
    {
        return Attribute::set(fn ($date) => CarbonImmutable::parse($date)->toDateString());
    }

    protected function endsOn(): Attribute
    {
        return Attribute::set(fn ($date) => CarbonImmutable::parse($date)->toDateString());
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    public function scopeAnnounced(Builder $query): Builder
    {
        return $query->active()->where('ends_on', '>=', today()->toDateString());
    }
}
