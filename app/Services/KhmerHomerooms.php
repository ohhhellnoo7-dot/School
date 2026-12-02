<?php

namespace App\Services;

use App\Models\{ClassGroup, Schedule, User};
use App\Support\AcademicYear;
use Carbon\Carbon;

class KhmerHomerooms
{
    public const SESSIONS = 2;
    public const CENTS_PER_SESSION = 1000;

    public function assignMissing(): array
    {
        return app(TeacherManagementService::class)->locked(function () {
            $groups = ClassGroup::forProgram('Khmer')->active()
                ->with(['schoolClasses.subjects.teacher', 'schoolClasses.schedules' => fn ($query) => $query
                    ->forAcademicYear(AcademicYear::current())->where('entry_type', Schedule::TYPE_ACADEMIC)
                    ->with('teacher')])
                ->orderBy('grade')->orderBy('section')->orderBy('id')->get();

            $counts = $groups->pluck('homeroom_teacher_id')->filter()->countBy();
            $candidates = $groups->mapWithKeys(fn (ClassGroup $group) => [
                $group->id => $this->subjectTeachers($group),
            ]);
            $assigned = 0;
            $missing = [];
            foreach ($groups->whereNull('homeroom_teacher_id') as $group) {
                $teachers = $candidates->get($group->id);
                if ($teachers->isEmpty()) {
                    $teachers = $groups->where('grade', $group->grade)->where('stream', $group->stream)
                        ->flatMap(fn (ClassGroup $peer) => $candidates->get($peer->id))->unique('teacher.id');
                }
                $teacher = $teachers->sortBy(fn ($assignment) => [
                        $counts->get($assignment['teacher']->id, 0),
                        -$assignment['sessions'],
                        $assignment['teacher']->id,
                    ])->first()['teacher'] ?? null;

                if (! $teacher) {
                    $missing[] = $group->display_name;
                    continue;
                }
                $group->update([
                    'homeroom_teacher_id' => $teacher->id,
                    'homeroom_starts_on' => today(config('classrooms.timezone'))->startOfMonth()->toDateString(),
                ]);
                $counts->put($teacher->id, $counts->get($teacher->id, 0) + 1);
                $assigned++;
            }

            return ['assigned' => $assigned, 'missing' => $missing];
        });
    }

    private function subjectTeachers(ClassGroup $group): \Illuminate\Support\Collection
    {
        return $group->schoolClasses->flatMap(fn ($class) => $class->subjects->pluck('teacher')
            ->merge($class->schedules->pluck('teacher'))->filter()->unique('id'))
            ->filter(fn (User $teacher) => $teacher->role === 'teacher' && $teacher->status === 'active'
                && $teacher->program === 'Khmer' && ! $teacher->requiresTeacherConfirmation()
                && ! str_starts_with(strtolower($teacher->name), 'planned '))
            ->groupBy('id')->map(fn ($teachers) => ['teacher' => $teachers->first(), 'sessions' => $teachers->count()])->values();
    }

    public function allowance(?int $teacherId, Carbon $month): int
    {
        if ($teacherId === null) {
            return 0;
        }

        return ClassGroup::forProgram('Khmer')->active()->where('homeroom_teacher_id', $teacherId)
            ->where('homeroom_starts_on', '<=', $month->copy()->endOfMonth()->toDateString())
            ->count() * self::SESSIONS * self::CENTS_PER_SESSION;
    }
}
