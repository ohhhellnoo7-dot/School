<?php

namespace App\Services;

use App\Models\ClassGroup;
use App\Models\CurriculumProfile;
use App\Models\SchoolClass;
use Illuminate\Validation\ValidationException;

class KhmerScoreScale
{
    // Grades 7–10, senior science, senior social science.
    private const DEFAULTS = [
        'Mathematics' => [100, 125, 75],
        'Biology' => [50, 75, 50],
        'Chemistry' => [50, 75, 50],
        'Civics' => [50, 50, 75],
        'English' => [50, 50, 50],
        'Geography' => [50, 50, 75],
        'History' => [50, 50, 75],
        'ICT' => [50, 50, 50],
        'Khmer Literature' => [100, 75, 125],
        'Physical Education' => [50, 50, 50],
        'Physics' => [50, 75, 50],
    ];

    public static function profiles(): array
    {
        $profiles = [];
        foreach (range(7, 12) as $grade) {
            foreach ($grade < 11 ? [''] : ['science', 'social_science'] as $stream) {
                $profiles[$grade.($stream ? '-'.$stream : '')] = [
                    'program' => 'Khmer', 'grade' => $grade, 'stream' => $stream,
                ];
            }
        }
        return $profiles;
    }

    public static function grade(SchoolClass $room): ?int
    {
        return $room->classGroup?->grade ?? (preg_match('/\d+/', $room->name, $match) ? (int) $match[0] : null);
    }

    public static function stream(SchoolClass $room): ?string
    {
        return $room->classGroup?->stream ?: ClassGroup::assignedStream($room->program, (int) self::grade($room), $room->section);
    }

    public static function maxima(array $profile): array
    {
        $index = match ($profile['stream']) {
            'science' => 1, 'social_science' => 2, default => 0,
        };
        $custom = CurriculumProfile::where($profile)->first()?->score_maxima ?? [];
        $values = [];
        foreach (self::DEFAULTS as $name => $defaults) {
            $values[$name] = (int) ($custom[$name] ?? $defaults[$index]);
        }
        return $values;
    }

    public static function forRoom(SchoolClass $room): ?array
    {
        $grade = self::grade($room);
        if ($room->program !== 'Khmer' || $grade < 7 || $grade > 12) {
            return null;
        }
        $stream = $grade > 10 ? self::stream($room) : '';
        if ($grade > 10 && !isset(ClassGroup::STREAMS[$stream])) {
            throw ValidationException::withMessages(['class' => 'Assign a Science or Social Science track before scoring this class.']);
        }
        return self::maxima(['program' => 'Khmer', 'grade' => $grade, 'stream' => $stream]);
    }

    public static function subjectName(string $name): string
    {
        $name = trim($name);
        $aliases = KhmerCurriculumService::ALIASES + ['Math' => 'Mathematics'];
        foreach ($aliases as $alias => $canonical) {
            if (strcasecmp($name, $alias) === 0) return $canonical;
        }
        foreach (array_keys(self::DEFAULTS) as $canonical) {
            if (strcasecmp($name, $canonical) === 0) return $canonical;
        }
        return $name;
    }

    public static function context(SchoolClass $room, string $date, string $type, string $subject, array $teachers): array
    {
        $year = (int) substr($date, 0, 4);
        return [
            'academic_year' => $year.'-'.($year + 1), 'program' => $room->program,
            'grade' => self::grade($room), 'track' => self::stream($room),
            'class_id' => $room->id, 'class' => $room->name, 'section' => $room->section,
            'subject' => $subject, 'examination_type' => $type, 'score_month' => substr($date, 0, 7),
            'assigned_teacher_ids' => $teachers,
        ];
    }

    /** All arithmetic uses hundredths of a mark. Null never counts as a graded zero. */
    public static function result(array $limits, array $marks): array
    {
        $sum = 0;
        $graded = 0;
        foreach ($limits as $key => $limit) {
            if (!isset($marks[$key])) continue;
            $points = (int) round((float) $marks[$key] * 100);
            if ($points < 0 || $points > $limit * 100) {
                throw ValidationException::withMessages(['score' => "A score must be between 0 and $limit."]);
            }
            $sum += $points;
            $graded++;
        }
        $maximum = array_sum($limits);
        $complete = $maximum > 0 && $graded === count($limits);
        return [
            'total' => $graded ? $sum / 100 : null, 'maximum' => $maximum,
            'average' => $complete ? number_format($sum / $maximum, 2, '.', '') : null,
        ];
    }
}
