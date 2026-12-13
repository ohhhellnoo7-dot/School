<?php

namespace App\Services;

use App\Models\SchoolClass;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class MonthlyAttendanceScores
{
    public function rules(string $month): array
    {
        $row = DB::table('attendance_score_rules')->where('effective_month', '<=', $month.'-01')
            ->orderByDesc('effective_month')->first(['start', 'absent', 'excused', 'late']);

        return $row ? array_map('floatval', (array) $row)
            : ['start'=>10, 'absent'=>1, 'excused'=>0.5, 'late'=>0.75];
    }

    public function calculate(SchoolClass $room, Collection $students, string $month, array $rules): array
    {
        $students->load('studyClasses');
        $records = app(ClassAttendanceReportService::class)->forMonth(
            new Collection([$room]), $students, CarbonImmutable::parse($month.'-01')
        )->groupBy('student_id');
        $automatic = $students->mapWithKeys(function ($student) use ($records, $rules) {
            $points = (int) round($rules['start'] * 100);
            foreach ($records->get($student->id, []) as $record) {
                $points -= (int) round(($rules[$record->status] ?? 0) * 100);
            }
            return [$student->id => max(0, $points) / 100];
        });
        $overrides = DB::table('attendance_scores')->where('school_class_id', $room->id)
            ->where('month', $month.'-01')->whereIn('student_id', $students->modelKeys())->pluck('marks', 'student_id');

        $attendance = $overrides->map(fn ($value) => min($rules['start'], (float) $value))->union($automatic);
        return compact('automatic', 'attendance', 'overrides');
    }
}
