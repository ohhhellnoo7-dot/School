<?php

namespace App\Services;

use App\Models\{ClassGroup, CurriculumProfile, Schedule, SchoolClass, Subject};
use App\Support\KhmerLessonDuration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ScheduleSubjectHours
{
    public function subjectNames(array $groups): Collection
    {
        return collect($groups)->flatMap(fn ($group) => array_keys($group['subjects']))
            ->merge(DB::table('schedule_catalog_subjects')->pluck('name'))
            ->unique(fn (string $name) => Str::lower($name))->sort(SORT_NATURAL | SORT_FLAG_CASE);
    }

    public function forAcademicYear(string $year): array
    {
        $classes = $this->classesByGrade();
        $ownerIds = $classes->flatten(1)->map->timetableOwnerId()->unique()->values();
        $lessons = Schedule::forAcademicYear($year)->whereIn('school_class_id', $ownerIds)
            ->whereNotNull('subject_id')->get(['school_class_id', 'subject_id', 'entry_type', 'starts_at', 'ends_at'])
            ->groupBy('school_class_id');
        $subjects = Subject::whereIn('school_class_id', $ownerIds)
            ->orWhereIn('id', $lessons->collapse()->pluck('subject_id')->unique()->values())
            ->get(['id', 'school_class_id', 'name', 'required_weekly_minutes']);
        $subjectsByOwner = $subjects->groupBy('school_class_id');
        $subjectsById = $subjects->toBase()->keyBy('id');
        $profiles = CurriculumProfile::where('program', 'Khmer')->whereBetween('grade', [7, 12])
            ->with('requirements')->get()->keyBy(fn (CurriculumProfile $profile) => $profile->grade.':'.$profile->stream);
        $draft = app(ClassResetDraft::class);
        $groups = [];

        foreach (range(7, 12) as $grade) {
            foreach ($grade < 11 ? ['' => ''] : ClassGroup::STREAMS as $stream => $label) {
                $key = $grade.':'.$stream;
                $owners = $classes->get($key, collect())->map->timetableOwnerId()->unique();
                $requirements = $profiles->get($key)?->requirements->pluck('weekly_minutes', 'name') ?? collect();
                $totals = $requirements->map(fn ($target) => ['scheduled' => 0, 'target' => $owners->isEmpty() ? $target : 0])->all();

                foreach ($owners as $owner) {
                    $minutes = $draft->minutesBySubject($lessons->get($owner, collect()));
                    $ownerSubjects = $subjectsByOwner->get($owner, collect())->keyBy('id')
                        ->union($subjectsById->only($minutes->keys()->all()));
                    $byName = $ownerSubjects->groupBy(fn (Subject $subject) => KhmerCurriculumService::ALIASES[$subject->name] ?? $subject->name);

                    foreach ($requirements->keys()->merge($byName->keys())->unique() as $name) {
                        $entries = $byName->get($name, collect());
                        $scheduled = $entries->sum(fn (Subject $subject) => $minutes->get($subject->id, 0));
                        $target = $entries->max('required_weekly_minutes') ?: $requirements->get($name, 0);
                        $totals[$name] ??= ['scheduled' => 0, 'target' => 0];
                        $totals[$name]['scheduled'] += $scheduled;
                        $totals[$name]['target'] += $target;
                    }
                }

                ksort($totals, SORT_NATURAL | SORT_FLAG_CASE);
                $allocations = collect($totals)->map(fn ($subject) => (int) round($subject['target'] / max(1, $owners->count()) / 60))->filter();
                $configured = $requirements->sum() === 1200;
                if ($configured) {
                    $allocations = $requirements->map(fn ($minutes) => intdiv($minutes, 60))->filter()->sortKeys(SORT_NATURAL | SORT_FLAG_CASE);
                }
                $groups[] = [
                    'grade' => $grade, 'stream' => $label, 'stream_key' => $stream,
                    'subjects' => $totals, 'allocations' => $allocations, 'configured' => $configured,
                ];
            }
        }

        return $groups;
    }

    public function transferHour(string $year, int $grade, string $stream, string $donorName, string $name, bool $applyToClasses = true): void
    {
        app(TeacherManagementService::class)->locked(function () use ($year, $grade, $stream, $donorName, $name, $applyToClasses) {
            $profile = CurriculumProfile::where('program', 'Khmer')->where('grade', $grade)
                ->where('stream', $stream)->lockForUpdate()->first();
            $requirements = $profile?->requirements()->get();
            if ($requirements?->sum('weekly_minutes') !== 1200) {
                throw ValidationException::withMessages(['donor' => __('This grade needs a 20-hour curriculum before transferring hours.')]);
            }

            $donor = $requirements->firstWhere('name', $donorName);
            if (! $donor || $donor->weekly_minutes < 60) {
                throw ValidationException::withMessages(['donor' => __('Choose a subject with at least one hour to give.')]);
            }
            $key = Str::lower(Str::squish($name));
            $name = $this->subjectNames($this->forAcademicYear($year))
                ->first(fn (string $subject) => Str::lower($subject) === $key);
            if ($name === null) {
                throw ValidationException::withMessages(['name' => __('Choose a subject from the catalog.')]);
            }
            $recipient = $requirements->first(fn ($subject) => Str::lower($subject->name) === $key);
            if ($recipient?->is($donor)) {
                throw ValidationException::withMessages(['name' => __('Choose a different subject to receive the hour.')]);
            }
            $name = $recipient?->name ?? $name;
            $newMinutes = ($recipient?->weekly_minutes ?? 0) + 60;
            $profile->requirements()->updateOrCreate(['name' => $name], [
                'weekly_minutes' => $newMinutes, 'lesson_minutes' => KhmerLessonDuration::forAllocation($name, $newMinutes),
                'position' => $recipient?->position ?? $requirements->max('position') + 1,
            ]);

            $remaining = $donor->weekly_minutes - 60;
            $donor->update(['weekly_minutes' => $remaining, 'lesson_minutes' => KhmerLessonDuration::forAllocation($donor->name, $remaining)]);

            if ($applyToClasses) {
                $this->applyToClasses($profile, $this->classesByGrade()->get($grade.':'.$stream, collect()));
            }
        });
    }

    public function followOptions(): Collection
    {
        $classes = $this->classesByGrade();

        return CurriculumProfile::where('program', 'Khmer')->whereBetween('grade', [7, 12])
            ->withSum('requirements', 'weekly_minutes')->orderBy('grade')->orderBy('stream')->get()
            ->filter(fn (CurriculumProfile $profile) => (int) $profile->requirements_sum_weekly_minutes === 1200
                && $classes->has($profile->grade.':'.$profile->stream))
            ->map(fn (CurriculumProfile $profile) => [
                'group' => $profile->grade.':'.$profile->stream,
                'label' => $profile->label,
                'sections' => $classes->get($profile->grade.':'.$profile->stream)->pluck('section')->filter()->unique()->sort(SORT_NATURAL)->values(),
            ])->values();
    }

    public function follow(string $year, string $group, ?string $section): void
    {
        [$grade, $stream] = explode(':', $group, 2);
        app(TeacherManagementService::class)->locked(function () use ($year, $group, $grade, $stream, $section) {
            $profile = CurriculumProfile::where('program', 'Khmer')->where('grade', $grade)->where('stream', $stream)->first();
            $classes = $this->classesByGrade()->get($group, collect())
                ->when($section !== null, fn (Collection $classes) => $classes->where('section', $section));
            if (! $profile || $classes->isEmpty()) {
                throw ValidationException::withMessages(['section' => __('Choose a class in this grade or stream.')]);
            }

            $owners = $classes->map->timetableOwnerId()->unique()->values();
            $resetBatch = DB::table('timetable_reset_settings')->where('id', 1)->value('batch');
            if (DB::table('timetable_class_resets')->whereIn('timetable_owner_id', $owners)->where('academic_year', $year)->exists()
                || ($resetBatch && Schedule::withoutGlobalScope('active')->whereIn('school_class_id', $owners)
                    ->forAcademicYear($year)->where('reset_batch', $resetBatch)->exists())) {
                throw ValidationException::withMessages(['section' => __('Finish or restore the schedule draft before applying saved hours.')]);
            }

            foreach (SchoolClass::whereIn('id', $owners)->get() as $class) {
                $this->followClass($year, $class, $profile);
            }
        });
    }

    private function followClass(string $year, SchoolClass $class, CurriculumProfile $profile): void
    {
        $lessons = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
            ->whereNotNull('subject_id')->with('subject:id,name')->orderBy('day')->orderBy('starts_at')->orderBy('id')
            ->get()->toBase()->filter(fn (Schedule $lesson) => $lesson->subject && !$lesson->isRelaxation())
            ->groupBy(fn (Schedule $lesson) => KhmerCurriculumService::ALIASES[$lesson->subject->name] ?? $lesson->subject->name);
        $duration = fn (Schedule $lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at);
        $scheduled = $lessons->map(fn (Collection $entries) => $entries->sum($duration));
        $previous = $class->subjects()->get()->groupBy(fn (Subject $subject) => KhmerCurriculumService::ALIASES[$subject->name] ?? $subject->name)
            ->map(fn ($subjects) => (int) $subjects->max('required_weekly_minutes'));
        $targets = $profile->requirements->pluck('weekly_minutes', 'name');
        app(KhmerCurriculumService::class)->configure($class, $profile);
        $subjects = $class->subjects()->whereNotNull('curriculum_requirement_id')->get()->keyBy('name');

        $donors = $lessons->keys()->mapWithKeys(fn (string $name) => [
            $name => min($previous->get($name, $scheduled[$name]), $scheduled[$name]) - $targets->get($name, 0),
        ])->filter(fn (int $minutes) => $minutes >= 60);

        foreach ($targets as $name => $target) {
            $minutes = $target - max($previous->get($name, 0), $scheduled->get($name, 0));
            while ($minutes >= 60 && $donors->isNotEmpty()) {
                $donor = $donors->keys()->first();
                $lesson = $lessons[$donor]->first(fn (Schedule $entry) => $duration($entry) === 60)
                    ?? $lessons[$donor]->first(fn (Schedule $entry) => $duration($entry) > 60);
                if (!$lesson) {
                    $donors->forget($donor);
                    continue;
                }

                $remainder = $this->replaceLessonHour($lesson, $subjects[$name]);
                $lessons[$donor] = $lessons[$donor]->reject(fn (Schedule $entry) => $entry->is($lesson));
                if ($remainder) $lessons[$donor]->push($remainder);
                $donors[$donor] -= 60;
                if ($donors[$donor] < 60) $donors->forget($donor);
                $minutes -= 60;
            }
        }
    }

    private function replaceLessonHour(Schedule $lesson, Subject $recipient): ?Schedule
    {
        $end = TeacherManagementService::minute($lesson->ends_at);
        $split = $end - 60;
        $start = sprintf('%02d:%02d', intdiv($split, 60), $split % 60);
        $remainder = $split > TeacherManagementService::minute($lesson->starts_at)
            ? $lesson->replicate()->fill(['ends_at' => $start]) : null;
        $replacement = $lesson->replicate()->fill([
            'subject_id' => $recipient->id, 'teacher_id' => null, 'starts_at' => $start,
        ]);
        // The existing room and time are reused. The new subject awaits a qualified teacher.
        Schedule::whereKey($lesson->id)->update(['cancelled_at' => now()]);
        foreach (array_filter([$remainder, $replacement]) as $entry) {
            $entry->id = DB::table('schedules')->insertGetId($entry->getAttributes() + [
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $remainder;
    }

    private function applyToClasses(CurriculumProfile $profile, Collection $classes): void
    {
        $curriculum = app(KhmerCurriculumService::class);
        $ownerIds = $classes->map->timetableOwnerId()->unique()->values();
        foreach (SchoolClass::whereIn('id', $ownerIds)->get() as $class) {
            $curriculum->configure($class, $profile);
        }
    }

    public function restoreOriginalHours(): void
    {
        app(TeacherManagementService::class)->locked(function () {
            app(TimetableBackup::class)->create(['curriculum_profiles', 'curriculum_requirements', 'school_classes', 'subjects']);
            $classes = $this->classesByGrade();
            $curriculum = app(KhmerCurriculumService::class);

            foreach (KhmerCurriculumService::DEFAULT_PROFILES as [$grade, $stream, $hours]) {
                $profile = CurriculumProfile::firstOrCreate(['program' => 'Khmer', 'grade' => $grade, 'stream' => $stream]);
                $positions = 0;
                $ids = [];
                foreach ($hours as $name => $weeklyHours) {
                    $minutes = $weeklyHours * 60;
                    $ids[] = $profile->requirements()->updateOrCreate(['name' => $name], [
                        'weekly_minutes' => $minutes,
                        'lesson_minutes' => KhmerLessonDuration::forAllocation($name, $minutes),
                        'position' => ++$positions,
                    ])->id;
                }
                $profile->requirements()->whereNotIn('id', $ids)->delete();
                $profile->update(['status' => 'provisional']);

                foreach ($classes->get($grade.':'.$stream, collect())->whereNull('shared_timetable_class_id') as $class) {
                    $curriculum->configure($class, $profile);
                }
            }
        });
    }

    private function classesByGrade(): Collection
    {
        return SchoolClass::where('program', 'Khmer')->with('classGroup')->get()
            ->reject(fn (SchoolClass $class) => $class->classGroup?->status === 'inactive')
            ->groupBy(function (SchoolClass $class) {
                preg_match('/\d+/', $class->name, $match);
                $grade = (int) ($class->classGroup?->grade ?? $match[0] ?? 0);

                return $grade.':'.($grade >= 11 ? $class->classGroup?->stream : '');
            });
    }
}
