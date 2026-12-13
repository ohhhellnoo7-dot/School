<?php

namespace App\Services;

use Illuminate\Support\Collection;

class MonthlyStandings
{
    public const MINIMUMS = [
        'A+' => 95, 'A' => 90, 'B+' => 85, 'B' => 80, 'C+' => 75,
        'C' => 70, 'D' => 60, 'E' => 50, 'F' => 0,
    ];

    public static function calculate(Collection $results): Collection
    {
        $ranks = [];
        foreach ($results->pluck('total')->filter(fn ($score) => $score !== null)->sortDesc()->values() as $i => $score) {
            $ranks[(int) round($score * 100)] ??= $i + 1;
        }

        return $results->map(function ($result) use ($ranks) {
            $result['rank'] = $result['total'] === null ? null : $ranks[(int) round($result['total'] * 100)];
            $result['grade'] = null;
            if ($result['average'] !== null) {
                foreach (self::MINIMUMS as $letter => $minimum) {
                    if ($result['average'] >= $minimum) {
                        $result['grade'] = $letter;
                        break;
                    }
                }
            }
            return $result;
        });
    }
}
