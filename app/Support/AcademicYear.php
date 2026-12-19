<?php

namespace App\Support;

class AcademicYear
{
    public static function scoreYears(): array
    {
        $year = now(config('classrooms.timezone'))->year;

        return range($year - 5, $year + 5);
    }

    public static function current(): string
    {
        $year = now(config('classrooms.timezone'))->year;

        return $year.'-'.($year + 1);
    }

    /** Unknown legacy years remain a commitment until explicitly resolved. */
    public static function overlaps(?string $a, ?string $b): bool
    {
        return ! $a || ! $b || $a === $b;
    }
}
