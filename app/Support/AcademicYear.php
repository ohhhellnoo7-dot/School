<?php

namespace App\Support;

use App\Models\Schedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

class AcademicYear
{
    public static function scoreYears(): array
    {
        $year = now(config('classrooms.timezone'))->year;

        return range($year - 5, $year + 5);
    }

    public static function current(): string
    {
        return self::forDate(now(config('classrooms.timezone')));
    }

    public static function forDate(CarbonInterface $date): string
    {
        $year = $date->year;
        $current = $year.'-'.($year + 1);
        if (! Schema::hasTable('schedules')) {
            return $current;
        }

        $previous = ($year - 1).'-'.$year;
        $availableYears = Schedule::whereIn('academic_year', [$current, $previous])
            ->distinct()->pluck('academic_year');

        // Keep the existing school year active across January until a timetable for
        // the new year has actually been published.
        if ($availableYears->contains($current)) {
            return $current;
        }
        if ($availableYears->contains($previous)) {
            return $previous;
        }

        return $current;
    }

    /** Unknown legacy years remain a commitment until explicitly resolved. */
    public static function overlaps(?string $a, ?string $b): bool
    {
        return ! $a || ! $b || $a === $b;
    }
}
