<?php

namespace App\Services;

use App\Models\{ClassGroup, Schedule, SchoolClass, Subject, User};
use App\Support\AcademicYear;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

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
                    ->whereNotNull('subject_id')
                    ->with('teacher')])
                ->orderBy('grade')->orderBy('section')->orderBy('id')->get();

            $counts = $groups->flatMap(fn (ClassGroup $group) => array_keys($group->homeroomAssignments()))->countBy();
            $candidates = $groups->mapWithKeys(fn (ClassGroup $group) => [
                $group->id => $this->subjectTeachers($group),
            ]);
            $assigned = 0;
            $missing = [];
            $managedGroups = DB::table('homeroom_assignment_history')->distinct()->pluck('class_group_id');
            foreach ($groups->whereNull('homeroom_teacher_id')->whereNull('second_homeroom_teacher_id')->whereNotIn('id', $managedGroups) as $group) {
                $teachers = $candidates->get($group->id);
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
        return $group->schoolClasses->flatMap(fn ($class) => $class->subjects
            ->filter(fn ($subject) => $subject->required_weekly_minutes === null || $subject->required_weekly_minutes > 0)->pluck('teacher')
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

        $end = $month->copy()->endOfMonth()->toDateString();
        $unchanged = ClassGroup::forProgram('Khmer')->active()->where('homeroom_teacher_id', $teacherId)
            ->where('homeroom_starts_on', '<=', $end)
            ->whereNotExists(fn ($history) => $history->from('homeroom_assignment_history')
                ->whereColumn('class_group_id', 'class_groups.id'))
            ->sum('homeroom_sessions');

        $managed = DB::table('homeroom_assignment_history as assignment')
            ->join('class_groups', 'class_groups.id', '=', 'assignment.class_group_id')
            ->where('class_groups.program', 'Khmer')->where('class_groups.status', 'active')
            ->where(fn ($teachers) => $teachers->where('assignment.teacher_id', $teacherId)
                ->orWhere('assignment.second_homeroom_teacher_id', $teacherId))
            ->where('assignment.effective_month', '<=', $end)
            ->whereNotExists(fn ($later) => $later->from('homeroom_assignment_history as later')
                ->whereColumn('later.class_group_id', 'assignment.class_group_id')
                ->whereColumn('later.effective_month', '>', 'assignment.effective_month')
                ->where('later.effective_month', '<=', $end))
            ->selectRaw('COALESCE(SUM(CASE WHEN assignment.teacher_id = ? THEN assignment.sessions WHEN assignment.second_homeroom_teacher_id = ? THEN 1 ELSE 0 END), 0) as sessions', [$teacherId, $teacherId])
            ->value('sessions');

        return ($unchanged + $managed) * self::CENTS_PER_SESSION;
    }

    public function taughtClasses(User $teacher): Builder
    {
        $assignedClasses = Subject::forTeaching()->where('teacher_id', $teacher->id)->select('school_class_id');
        return SchoolClass::query()->where(function ($classes) use ($teacher, $assignedClasses) {
            $classes->whereIn('school_classes.id', $assignedClasses)
                ->orWhereIn('school_classes.shared_timetable_class_id', $assignedClasses)
                ->orWhere(fn ($scheduled) => $scheduled->scheduledForTeacher($teacher));
        });
    }

    public function teachersForClass(ClassGroup $group): Collection
    {
        $classes = $group->schoolClasses()->get(['id', 'shared_timetable_class_id']);
        $classIds = $classes->pluck('id')->merge($classes->pluck('shared_timetable_class_id')->filter())->unique();

        return Subject::forTeaching()->whereIn('school_class_id', $classIds)->pluck('teacher_id')
            ->merge(Schedule::forAcademicYear(AcademicYear::current())->whereIn('school_class_id', $classIds)
                ->whereNotNull('subject_id')->pluck('teacher_id'))
            ->filter()->unique()->values();
    }

    /** Call inside the teacher management transaction. */
    public function changeAssignment(ClassGroup $group, array $assignments): void
    {
        $assignments = array_filter($assignments);
        $teacherId = array_key_first($assignments);
        $sessions = $assignments[$teacherId] ?? 0;
        $secondTeacherId = array_keys($assignments)[1] ?? null;
        $month = today(config('classrooms.timezone'))->startOfMonth()->toDateString();
        $history = DB::table('homeroom_assignment_history');
        if ($group->homeroomAssignments() && $group->homeroom_starts_on && $group->homeroom_starts_on < $month
            && ! (clone $history)->where('class_group_id', $group->id)->exists()) {
            $history->insert([
                'class_group_id' => $group->id,
                'effective_month' => $group->homeroom_starts_on,
                'teacher_id' => $group->homeroom_teacher_id,
                'second_homeroom_teacher_id' => $group->second_homeroom_teacher_id,
                'sessions' => $group->homeroom_sessions,
            ]);
        }
        $history->updateOrInsert(
            ['class_group_id' => $group->id, 'effective_month' => $month],
            ['teacher_id' => $teacherId, 'sessions' => $sessions, 'second_homeroom_teacher_id' => $secondTeacherId],
        );
        $group->update([
            'homeroom_teacher_id' => $teacherId,
            'second_homeroom_teacher_id' => $secondTeacherId,
            'homeroom_starts_on' => $teacherId ? $month : null,
            'homeroom_sessions' => $sessions,
        ]);
    }
}
