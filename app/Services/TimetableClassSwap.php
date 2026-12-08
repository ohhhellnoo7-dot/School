<?php

namespace App\Services;

use App\Models\ClassroomBooking;
use App\Models\Schedule;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TimetableClassSwap
{
    public function __construct(private LessonManagementService $lessons) {}

    public function renew(string $batch, ?int $focus, ?string $year): array
    {
        $originals = Schedule::withoutGlobalScope('active')->where('reset_batch', $batch)->with('subject')->get();
        $byClass = $originals->filter(fn ($lesson) => ! $year || ! $lesson->academic_year || $lesson->academic_year === $year)
            ->groupBy('school_class_id');
        $classes = SchoolClass::with(['classGroup', 'subjects'])->whereKey($byClass->keys()->filter()->all())
            ->whereNull('shared_timetable_class_id')->orderBy('id')->get();
        $bookings = ClassroomBooking::with(['classSession', 'classroom'])
            ->whereIn('class_group_id', $classes->pluck('class_group_id')->filter())->get()->groupBy('class_group_id');
        $error = __('No compatible class timetable could be swapped. You can still restore the saved schedules.');

        foreach ($classes as $left) {
            if ($focus && $left->id !== $focus) {
                continue;
            }
            foreach ($classes as $right) {
                if (! $this->compatible($left, $right)) {
                    continue;
                }

                $rows = [];
                foreach ([[$left, $right], [$right, $left]] as [$source, $destination]) {
                    $subjects = $destination->subjects->keyBy('name');
                    $room = $byClass[$destination->id]->groupBy('classroom_id')
                        ->sortByDesc(fn ($entries) => $entries->count())->first()->first();
                    foreach ($byClass[$source->id] as $lesson) {
                        $subject = $subjects->get($lesson->subject?->name);
                        if ($lesson->subject_id && ! $subject) {
                            continue 3;
                        }
                        $booking = $bookings->get($destination->class_group_id, collect())
                            ->first(fn ($booking) => $booking->day_of_week === $lesson->day
                                && $booking->classSession?->session === $destination->session
                                && TeacherManagementService::overlaps($lesson->starts_at, $lesson->ends_at, $booking->starts_at, $booking->ends_at));
                        $rows[$lesson->id] = [
                            'school_class_id' => $destination->id,
                            'subject_id' => $subject?->id,
                            'classroom_id' => $booking?->classroom_id ?? $room->classroom_id,
                            'room' => $booking?->classroom?->room_number ?? $room->room,
                            'teacher_attendance_starts_on' => max($lesson->teacher_attendance_starts_on, today()->toDateString()),
                        ];
                    }
                }

                try {
                    DB::transaction(function () use ($originals, $rows, $batch, $year) {
                        foreach ($originals->chunk(200) as $chunk) {
                            DB::table('schedules')->insert($chunk->map(fn ($lesson) => array_replace(
                                $lesson->replicate()->getAttributes(),
                                ['cancelled_at' => null, 'reset_batch' => null, 'renewal_batch' => $batch,
                                    'created_at' => now(), 'updated_at' => now()],
                                $rows[$lesson->id] ?? [],
                            ))->values()->all());
                        }
                        foreach (Schedule::where('renewal_batch', $batch)->whereIn('school_class_id',
                            array_unique(array_column($rows, 'school_class_id')))
                            ->when($year, fn ($query) => $query->forAcademicYear($year))->get() as $lesson) {
                            if ($lesson->classroom_id && ($lesson->subject_id || $lesson->isRelaxation())) {
                                $this->lessons->validate($lesson, teacherRules: false);
                            }
                        }
                    });

                    return [$left->class_group_id, $right->class_group_id, count($rows)];
                } catch (ValidationException $exception) {
                    $error = collect($exception->errors())->flatten()->first();
                }
            }
        }

        throw ValidationException::withMessages(['renew' => $error]);
    }

    private function compatible(SchoolClass $left, SchoolClass $right): bool
    {
        $a = $left->classGroup;
        $b = $right->classGroup;

        return $left->id !== $right->id && $a && $b && $a->id !== $b->id
            && $a->status === 'active' && $b->status === 'active'
            && $a->grade === $b->grade && $a->section !== $b->section
            && ($a->stream ?: $a::assignedStream($a->program, $a->grade, $a->section))
                === ($b->stream ?: $b::assignedStream($b->program, $b->grade, $b->section)) 
            && ($a->class_days ?? 'weekday') === ($b->class_days ?? 'weekday')
            && $left->program === $right->program && $left->session === $right->session
            && $left->sessionHours() === $right->sessionHours();
    }
}
