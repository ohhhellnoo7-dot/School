<?php

namespace App\Services;

use Illuminate\Support\Collection;

class MonthlyStandings
{
    public const MINIMUMS = [
        'A+' => 95, 'A' => 90, 'B+' => 85, 'B' => 80, 'C+' => 75,
        'C' => 70, 'D' => 60, 'E' => 50, 'F' => 0,
    ];

    public static function forSheet(array $sheet): array
    {
        $limits = $sheet['limits'];
        $students = $sheet['students'];
        $rows = $students->mapWithKeys(fn ($student) => [
            $student->id => ['attendance'=>$sheet['attendance'][$student->id]] + ($sheet['marks'][$student->id] ?? []),
        ]);
        $results = self::calculate($rows->map(function ($marks, $id) use ($limits, $sheet) {
            $result = KhmerScoreScale::result($limits, $marks);
            // An automatic attendance balance alone is not a monthly result.
            if (!array_filter(array_intersect_key($marks, $limits), fn ($v, $k) => $k !== 'attendance' && $v !== null, ARRAY_FILTER_USE_BOTH)) {
                $result['total'] = null;
            }
            $result['provisional'] = $result['average'] === null
                || (isset($limits['homework']) && (!$sheet['homeworkReport']['revision']
                    || ($sheet['homeworkReport']['students'][$id]['pending'] ?? 0) > 0));
            return $result;
        }));
        $completed = $results->whereNotNull('average');
        $averages = [];
        foreach ($limits as $key => $limit) {
            $mean = $rows->avg($key);
            $averages[$key] = $mean === null ? '–' : self::displayScore($mean).' / '.$limit;
        }
        $summary = [
            'completed'=>$completed->count(),
            'average'=>$completed->isEmpty() ? null : self::displayScore($completed->avg('total') * 100 / array_sum($limits)),
            'provisional'=>$results->contains('provisional', true),
            'averages'=>$averages,
        ];
        return compact('results', 'summary');
    }

    public static function calculate(Collection $results): Collection
    {
        $ranks = [];
        foreach ($results->whereNotNull('average')->pluck('total')->sortDesc()->values() as $i => $score) {
            $ranks[(int) round($score * 100)] ??= $i + 1;
        }

        return $results->map(function ($result) use ($ranks) {
            $result['rank'] = $result['average'] === null ? null : $ranks[(int) round($result['total'] * 100)];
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

    private static function displayScore(float|int|string $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
