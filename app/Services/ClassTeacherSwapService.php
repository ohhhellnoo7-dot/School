<?php

namespace App\Services;

use App\Models\{ClassGroup, ClassroomBooking, Schedule, SchoolClass, Subject, User};
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ClassTeacherSwapService
{
    public function replace(ClassGroup $group, ?int $previousTeacher, int $incomingTeacher): void
    {
        app(TeacherManagementService::class)->locked(function () use ($group, $previousTeacher, $incomingTeacher) {
            $group = $group->fresh();
            if ((int) $group->teacher_id !== (int) $previousTeacher) {
                throw ValidationException::withMessages(['teacher_id' => 'The class teacher changed. Reload the page before assigning a teacher.']);
            }
            try {
                [$lessonIds, $bookingIds] = $this->moveAssignments($group, $previousTeacher, $incomingTeacher);
                $this->validateAssignments($lessonIds, $bookingIds);
            } catch (ValidationException $error) {
                throw ValidationException::withMessages(['teacher_id' => collect($error->errors())->flatten()->join(' ')]);
            }
        });
    }

    public function swap(ClassGroup $source, ClassGroup $target, int $sourceTeacher, int $targetTeacher): int
    {
        return app(TeacherManagementService::class)->locked(function () use ($source, $target, $sourceTeacher, $targetTeacher) {
            $source = $source->fresh();
            $target = $target->fresh();
            if ($source->is($target) || $source->program !== $target->program) {
                $this->fail('Choose another class in the same program.');
            }
            if (!$sourceTeacher || !$targetTeacher || $sourceTeacher === $targetTeacher ||
                (int) $source->teacher_id !== $sourceTeacher || (int) $target->teacher_id !== $targetTeacher) {
                $this->fail('Teacher assignments changed or are missing. Reload the page before swapping.');
            }
            foreach ([$sourceTeacher, $targetTeacher] as $teacherId) {
                $teacher = User::whereKey($teacherId)->where('role', 'teacher')
                    ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->first();
                if (! $teacher || ! in_array($source->program, $teacher->teachingPrograms(), true)) {
                    $this->fail('Both class teachers must be active and assigned to this program.');
                }
            }

            $lessonIds = collect();
            $bookingIds = collect();
            foreach ([[$source, $sourceTeacher, $targetTeacher], [$target, $targetTeacher, $sourceTeacher]] as [$group, $old, $new]) {
                [$movedLessons, $movedBookings] = $this->moveAssignments($group, $old, $new);
                $lessonIds = $lessonIds->merge($movedLessons);
                $bookingIds = $bookingIds->merge($movedBookings);
            }

            // Validate the complete swap, after both sides have moved, in one transaction.
            try {
                $this->validateAssignments($lessonIds, $bookingIds);
            } catch (ValidationException $error) {
                $this->fail('Teachers could not be swapped: '.collect($error->errors())->flatten()->join(' '));
            }
            return $lessonIds->count();
        });
    }

    private function moveAssignments(ClassGroup $group, ?int $old, int $new): array
    {
        $classIds = $group->schoolClasses()->withoutGlobalScope('unmerged')->pluck('id');
        $lessons = Schedule::whereIn('school_class_id', $classIds)->where('teacher_id', $old)
            ->where('entry_type', Schedule::TYPE_ACADEMIC);
        $lessonIds = $lessons->pluck('id');
        $lessons->update(['teacher_id' => $new, 'teacher_attendance_starts_on' => today()->toDateString()]);
        Subject::whereIn('school_class_id', $classIds)->where('teacher_id', $old)->update(['teacher_id' => $new]);
        SchoolClass::withoutGlobalScope('unmerged')->whereIn('id', $classIds)->where('teacher_id', $old)->update(['teacher_id' => $new]);
        $bookings = $group->bookings()->where('teacher_id', $old);
        $bookingIds = $old === null ? collect() : $bookings->pluck('id');
        if ($bookingIds->isNotEmpty()) $bookings->update(['teacher_id' => $new]);
        $group->update(['teacher_id' => $new]);
        return [$lessonIds, $bookingIds];
    }

    private function validateAssignments(Collection $lessonIds, Collection $bookingIds): void
    {
        $service = app(LessonManagementService::class);
        foreach (Schedule::whereIn('id', $lessonIds)->get() as $lesson) {
            $service->validate($lesson);
            $service->startAttendanceForAssignment($lesson, $lesson->teacher);
            $groupId = SchoolClass::findOrFail($lesson->school_class_id)->class_group_id;
            if (ClassroomBooking::where('teacher_id', $lesson->teacher_id)->where('class_group_id', '!=', $groupId)
                ->where('day_of_week', $lesson->day)->where('starts_at', '<', $lesson->ends_at)->where('ends_at', '>', $lesson->starts_at)->exists()) {
                $this->fail('The incoming teacher has an overlapping reservation for another class.');
            }
        }
        foreach (ClassroomBooking::whereIn('id', $bookingIds)->get() as $booking) {
            if (Schedule::where('teacher_id', $booking->teacher_id)->where('day', $booking->day_of_week)
                ->where('starts_at', '<', $booking->ends_at)->where('ends_at', '>', $booking->starts_at)
                ->whereHas('schoolClass', fn ($q) => $q->where('class_group_id', '!=', $booking->class_group_id)->orWhereNull('class_group_id'))->exists()) {
                $this->fail('The incoming teacher has an overlapping lesson for another class.');
            }
            app(ClassroomBookingService::class)->update($booking, $booking->only([
                'class_group_id', 'class_session_id', 'classroom_id', 'teacher_id',
                'day_of_week', 'starts_at', 'ends_at',
            ]));
        }
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['swap_class_group_id' => $message]);
    }
}
