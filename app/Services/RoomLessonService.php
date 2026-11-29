<?php

namespace App\Services;

use App\Models\{Classroom, Schedule};
use Illuminate\Support\Collection;

class RoomLessonService
{
    public static function roomKey(?string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', preg_replace('/^room\s*/i', '', strtolower(trim($name ?? ''))));
    }

    /** Reservations establish occupancy; the shared lesson establishes activity. */
    public function lessons(Classroom $room, Collection $lessons): Collection
    {
        return $lessons->filter(fn (Schedule $lesson) => $lesson->classroom_id && (int) $lesson->classroom_id === (int) $room->id)->sortBy('starts_at')->values();
    }

    public static function timeRanges(Collection $lessons): string
    {
        $ranges = [];
        foreach ($lessons->sortBy('starts_at') as $lesson) {
            $start = substr($lesson->starts_at, 0, 5);
            $end = substr($lesson->ends_at, 0, 5);
            $last = array_key_last($ranges);
            if ($last !== null && $start <= $ranges[$last][1]) {
                $ranges[$last][1] = max($end, $ranges[$last][1]);
            } else {
                $ranges[] = [$start, $end];
            }
        }

        return collect($ranges)->map(fn (array $range) => implode('–', $range))->join(', ');
    }

    public function activity(Classroom $room, Collection $lessons, int $minute, mixed $reservation): array
    {
        $roomLessons = $this->lessons($room, $lessons);
        $currentLessons = $roomLessons->filter(fn ($s) => TeacherManagementService::minute($s->starts_at) <= $minute && TeacherManagementService::minute($s->ends_at) > $minute);
        $currentLesson = $currentLessons->first();
        $nextLesson = $roomLessons->first(fn ($s) => TeacherManagementService::minute($s->starts_at) > $minute);
        $occupancy = $reservation || $currentLesson ? 'Occupied' : 'Available';
        if ($room->status === Classroom::STATUS_OUT_OF_SERVICE) $occupancy = 'Out of service';
        $activity = $currentLesson ? ($currentLesson->isRelaxation() ? 'Scheduled relaxation' : $currentLesson->subject?->name) : ($reservation ? 'Free Period' : 'No Class');
        if ($reservation && data_get($reservation, 'classGroup.program') === 'Khmer' && (! $currentLesson || $currentLesson->isRelaxation())) $activity = 'Incomplete timetable';
        $roomMismatch = $currentLesson && ! in_array(self::roomKey($currentLesson->room), [self::roomKey($room->room_number), self::roomKey($room->name)], true);
        return compact('currentLesson', 'nextLesson', 'occupancy', 'activity', 'roomMismatch') + ['lessonConflict' => $currentLessons->count() > 1];
    }
}
