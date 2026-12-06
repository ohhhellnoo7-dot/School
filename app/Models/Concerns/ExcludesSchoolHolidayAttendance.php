<?php

namespace App\Models\Concerns;

use App\Services\SchoolHolidayClosure;
use Illuminate\Database\Eloquent\Builder;

trait ExcludesSchoolHolidayAttendance
{
    protected static function bootExcludesSchoolHolidayAttendance(): void
    {
        static::addGlobalScope('school-holiday', function (Builder $query): void {
            $dates = app(SchoolHolidayClosure::class)->calendarDates();
            $connection = $query->getQuery()->getConnection();
            $date = $query->qualifyColumn('date');
            if ($connection->getDriverName() === 'sqlite') {
                // SQLite also stores date casts as timestamps.
                $column = $connection->getQueryGrammar()->wrap($date);
                $date = $connection->raw("date({$column})");
            }

            if ($dates !== []) {
                $query->whereNotExists($connection->table('school_holiday_settings')
                    ->where('id', 1)->where('enabled', true)->whereIn($date, $dates));
            }
            $query->whereNotExists($connection->table('school_days_off')->whereNull('cancelled_at')
                ->whereColumn('school_days_off.starts_on', '<=', $date)
                ->whereColumn('school_days_off.ends_on', '>=', $date));
        });
    }
}

