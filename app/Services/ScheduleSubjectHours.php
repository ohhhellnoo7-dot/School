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
            ->with('requirements')->orderBy('grade')->orderBy('stream')->get()
            ->filter(fn (CurriculumProfile $profile) => $this->hasCustomHours($profile)
                && $classes->has($profile->grade.':'.$profile->stream))
            ->map(fn (CurriculumProfile $profile) => [
                'group' => $profile->grade.':'.$profile->stream,
                'label' => $profile->label,
                'sections' => $classes->get($profile->grade.':'.$profile->stream)->whereNotNull('section')
                    ->sortBy('section', SORT_NATURAL)->unique('section')->map(fn (SchoolClass $class) => [
                        'name' => $class->section, 'classId' => $class->id,
                    ])->values(),
            ])->values();
    }

    private function hasCustomHours(CurriculumProfile $profile): bool
    {
        $saved = $profile->requirements->pluck('weekly_minutes', 'name')->map(fn ($minutes) => (int) $minutes)->filter()->sortKeys();
        if ($saved->sum() !== 1200) return false;

        foreach (KhmerCurriculumService::DEFAULT_PROFILES as [$grade, $stream, $hours]) {
            if ((int) $profile->grade === $grade && $profile->stream === $stream) {
                $original = collect($hours)->map(fn (int $hours) => $hours * 60)->sortKeys();

                return $saved->all() !== $original->all();
            }
        }

        return false;
    }

    public function follow(string $year, string $group, ?string $section, ?int $lessonId = null, ?string $recipient = null): void
    {
        [$grade, $stream] = explode(':', $group, 2);
        app(TeacherManagementService::class)->locked(function () use ($year, $group, $grade, $stream, $section, $lessonId, $recipient) {
            $profile = CurriculumProfile::where('program', 'Khmer')->where('grade', $grade)->where('stream', $stream)->first();
            $classes = $this->classesByGrade()->get($group, collect())
                ->when($section !== null, fn (Collection $classes) => $classes->where('section', $section));
            if (! $profile || $classes->isEmpty()) {
                throw ValidationException::withMessages(['section' => __('Choose a class in this grade or stream.')]);
            }

            $owners = $classes->map->timetableOwnerId()->unique()->values();
            if ($lessonId !== null) {
                $ownerId = Schedule::forAcademicYear($year)->whereIn('school_class_id', $owners)->whereKey($lessonId)->value('school_class_id');
                if (!$ownerId) {
                    throw ValidationException::withMessages(['lesson' => __('Choose an available lesson in this class.')]);
                }
                $owners = collect([$ownerId]);
            }
            $resetBatch = DB::table('timetable_reset_settings')->where('id', 1)->value('batch');
            if (DB::table('timetable_class_resets')->whereIn('timetable_owner_id', $owners)->where('academic_year', $year)->exists()
                || ($resetBatch && Schedule::withoutGlobalScope('active')->whereIn('school_class_id', $owners)
                    ->forAcademicYear($year)->where('reset_batch', $resetBatch)->exists())) {
                throw ValidationException::withMessages(['section' => __('Finish or restore the schedule draft before applying saved hours.')]);
            }

            foreach (SchoolClass::whereIn('id', $owners)->get() as $class) {
                $this->followClass($year, $class, $profile, $lessonId, $recipient);
            }
        });
    }

    public function replacementOptions(SchoolClass $class, Collection $weeklySubjects): array
    {
        $profile = app(KhmerCurriculumService::class)->profileFor($class);
        if (!$profile || !$this->hasCustomHours($profile)) return [];

        $targets = $profile->requirements->pluck('weekly_minutes', 'name');
        $current = $weeklySubjects->keyBy(fn ($subject) => KhmerCurriculumService::ALIASES[$subject['name']] ?? $subject['name']);
        $recipients = $targets->filter(fn ($minutes, $name) =>
            $minutes - max($current->get($name)['target'] ?? 0, $current->get($name)['minutes'] ?? 0) >= 60)->keys();
        if ($recipients->isEmpty()) return [];

        return [
            'group' => $profile->grade.':'.$profile->stream,
            'donors' => $weeklySubjects->filter(fn ($subject) => $subject['minutes'] >= 60
                && $subject['target'] - $targets->get(KhmerCurriculumService::ALIASES[$subject['name']] ?? $subject['name'], 0) >= 60)->keys(),
            'recipients' => $recipients,
        ];
    }

    private function followClass(string $year, SchoolClass $class, CurriculumProfile $profile, ?int $lessonId, ?string $recipient): void
    {
        $lessons = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
            ->whereNotNull('subject_id')->with('subject:id,name')->orderBy('day')->orderBy('starts_at')->orderBy('id')
            ->get()->toBase()->filter(fn (Schedule $lesson) => $lesson->subject && !$lesson->isRelaxation())
            ->groupBy(fn (Schedule $lesson) => KhmerCurriculumService::ALIASES[$lesson->subject->name] ?? $lesson->subject->name);
        $duration = fn (Schedule $lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at);
        $scheduled = $lessons->map(fn (Collection $entries) => $entries->sum($duration));
        $before = $this->classAllocations($class);
        $previous = collect($before)->groupBy(fn (array $subject) => KhmerCurriculumService::ALIASES[$subject['name']] ?? $subject['name'])
            ->map(fn ($subjects) => (int) $subjects->max('required_weekly_minutes'));
        $originals = $replacements = [];
        $relaxation = $class->weekly_relaxation_minutes;
        $targets = $profile->requirements->pluck('weekly_minutes', 'name');
        app(KhmerCurriculumService::class)->configure($class, $profile);
        $subjects = $class->subjects()->whereNotNull('curriculum_requirement_id')->get()->keyBy('name');

        $donors = $lessons->keys()->mapWithKeys(fn (string $name) => [
            $name => min($previous->get($name, $scheduled[$name]) - $targets->get($name, 0), $scheduled[$name]),
        ])->filter(fn (int $minutes) => $minutes >= 60);

        if ($lessonId !== null) {
            $donor = $donors->keys()->first(fn ($name) => $lessons[$name]->contains('id', $lessonId));
            $lesson = $donor === null ? null : $lessons[$donor]->firstWhere('id', $lessonId);
            if (!$lesson || $duration($lesson) < 60
                || $targets->get($recipient, 0) - max($previous->get($recipient, 0), $scheduled->get($recipient, 0)) < 60) {
                throw ValidationException::withMessages(['lesson' => __('That replacement is no longer available. Reload the class schedule and choose again.')]);
            }

            [$remainder, $replacement] = $this->replaceLessonHour($lesson, $subjects[$recipient]);
            $originals[] = $lesson->id;
            $replacements = array_filter([$remainder?->id, $replacement->id]);
            // Apply one hour to this class while the saved grade targets remain available for later replacements.
            foreach ($this->classAllocations($class) as $id => $fields) {
                $old = $before[$id] ?? ['required_weekly_minutes' => 0, 'curriculum_requirement_id' => null];
                $name = KhmerCurriculumService::ALIASES[$fields['name']] ?? $fields['name'];
                $delta = match ($id) {
                    (int) $lesson->subject_id => -60,
                    (int) $subjects[$recipient]->id => 60,
                    default => 0,
                };
                if ($delta) {
                    $minutes = max(0, $previous->get($name, $scheduled->get($name, 0)) + $delta);
                    $old['required_weekly_minutes'] = $minutes;
                    $old['lesson_minutes'] = KhmerLessonDuration::forAllocation($name, $minutes);
                    $old['curriculum_requirement_id'] = $fields['curriculum_requirement_id'];
                }
                DB::table('subjects')->where('id', $id)->update($old);
            }
            $class->update(['weekly_relaxation_minutes' => $relaxation]);
        }

        foreach ($lessonId === null ? $targets : [] as $name => $target) {
            $minutes = $target - max($previous->get($name, 0), $scheduled->get($name, 0));
            while ($minutes >= 60 && $donors->isNotEmpty()) {
                $donor = $donors->keys()->first();
                $lesson = $lessons[$donor]->first(fn (Schedule $entry) => $duration($entry) === 60)
                    ?? $lessons[$donor]->first(fn (Schedule $entry) => $duration($entry) > 60);
                if (!$lesson) {
                    $donors->forget($donor);
                    continue;
                }

                [$remainder, $replacement] = $this->replaceLessonHour($lesson, $subjects[$name]);
                // A previously created remainder may be split again in the same operation.
                if (isset($replacements[$lesson->id])) {
                    unset($replacements[$lesson->id]);
                } else {
                    $originals[] = $lesson->id;
                }
                $replacements[$replacement->id] = $replacement->id;
                if ($remainder) $replacements[$remainder->id] = $remainder->id;
                $lessons[$donor] = $lessons[$donor]->reject(fn (Schedule $entry) => $entry->is($lesson));
                if ($remainder) $lessons[$donor]->push($remainder);
                $donors[$donor] -= 60;
                if ($donors[$donor] < 60) $donors->forget($donor);
                $minutes -= 60;
            }
        }

        $after = $this->classAllocations($class);
        if ($originals || $before !== $after || (int) $relaxation !== 0) {
            DB::table('schedule_follow_changes')->insert([
                'school_class_id' => $class->id, 'academic_year' => $year,
                'snapshot' => json_encode([
                    'originals' => $originals, 'replacements' => array_values($replacements),
                    'before' => $before, 'after' => $after, 'relaxation' => $relaxation,
                ], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function classAllocations(SchoolClass $class): array
    {
        return $class->subjects()->orderBy('id')->get(['id', 'name', 'required_weekly_minutes', 'lesson_minutes', 'curriculum_requirement_id'])
            ->keyBy('id')->map(fn (Subject $subject) => $subject->only(['name', 'required_weekly_minutes', 'lesson_minutes', 'curriculum_requirement_id']))->all();
    }

    public function canRestoreFollow(string $year, SchoolClass $class): bool
    {
        return $this->followChange($year, $class->timetableOwnerId()) !== null
            || $this->legacyFollowSnapshot($year, $class->timetableOwner()) !== null;
    }

    public function restoreFollow(string $year, SchoolClass $class): void
    {
        app(TeacherManagementService::class)->locked(function () use ($year, $class) {
            $owner = $class->timetableOwner();
            $change = $this->followChange($year, $owner->id);
            $snapshot = $change ? json_decode($change->snapshot, true, flags: JSON_THROW_ON_ERROR)
                : $this->legacyFollowSnapshot($year, $owner);
            $error = fn () => ValidationException::withMessages(['class' => __('The Follow change could not be restored because the timetable or subject hours have changed.')]);
            $current = $this->classAllocations($owner);
            if (!$snapshot || $snapshot['after'] !== array_intersect_key($current, $snapshot['after'])
                || collect(array_diff_key($current, $snapshot['after']))->contains(fn ($subject) => $subject['required_weekly_minutes'] > 0)) {
                throw $error();
            }

            $originals = Schedule::withoutGlobalScope('active')->whereIn('id', $snapshot['originals'])->whereNotNull('cancelled_at')->get();
            $replacements = Schedule::whereIn('id', $snapshot['replacements'])->get();
            if ($originals->count() !== count($snapshot['originals']) || $replacements->count() !== count($snapshot['replacements'])) {
                throw $error();
            }
            foreach ($originals as $lesson) {
                $conflict = Schedule::forAcademicYear($year)->where('day', $lesson->day)
                    ->whereNotIn('id', $snapshot['replacements'])
                    ->where(function ($query) use ($lesson) {
                        $query->where('school_class_id', $lesson->school_class_id)
                            ->when($lesson->teacher_id, fn ($query) => $query->orWhere('teacher_id', $lesson->teacher_id))
                            ->when($lesson->classroom_id, fn ($query) => $query->orWhere('classroom_id', $lesson->classroom_id));
                    })->get(['starts_at', 'ends_at'])->contains(fn (Schedule $other) =>
                        TeacherManagementService::overlaps($lesson->starts_at, $lesson->ends_at, $other->starts_at, $other->ends_at));
                if ($conflict) throw $error();
            }

            Schedule::whereIn('id', $snapshot['replacements'])->update(['cancelled_at' => now()]);
            Schedule::withoutGlobalScope('active')->whereIn('id', $snapshot['originals'])->update(['cancelled_at' => null]);
            foreach ($snapshot['after'] as $id => $fields) {
                DB::table('subjects')->where('id', $id)->update($snapshot['before'][$id] ?? [
                    'required_weekly_minutes' => 0, 'curriculum_requirement_id' => null,
                ]);
            }
            $owner->update(['weekly_relaxation_minutes' => $snapshot['relaxation']]);
            if ($change) {
                DB::table('schedule_follow_changes')->where('id', $change->id)->delete();
            }
        });
    }

    private function followChange(string $year, int $ownerId): ?object
    {
        return DB::table('schedule_follow_changes')->where('school_class_id', $ownerId)
            ->where('academic_year', $year)->latest('id')->first();
    }

    private function legacyFollowSnapshot(string $year, SchoolClass $class): ?array
    {
        // Earlier Follow changes created unassigned replacements at the cancellation timestamp.
        $lessons = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)->whereNotNull('subject_id')->get();
        $unassigned = $lessons->whereNull('teacher_id')->filter(fn (Schedule $lesson) => $lesson->created_at
            && TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at) === 60);
        if ($unassigned->isEmpty()) return null;

        $cancelled = Schedule::withoutGlobalScope('active')->forAcademicYear($year)->where('school_class_id', $class->id)
            ->whereIn('cancelled_at', $unassigned->pluck('created_at')->unique()->all())->whereNotNull('subject_id')
            ->whereNull('reset_batch')->orderByDesc('cancelled_at')->get();
        $after = $this->classAllocations($class);
        foreach ($cancelled as $original) {
            $sameSlot = $lessons->filter(fn (Schedule $lesson) => $lesson->day === $original->day
                && $lesson->academic_year === $original->academic_year && $lesson->room === $original->room
                && $lesson->classroom_id === $original->classroom_id && $lesson->created_at?->eq($original->cancelled_at));
            $recipients = $unassigned->intersect($sameSlot)->filter(fn (Schedule $lesson) =>
                $lesson->subject_id !== $original->subject_id && substr($lesson->ends_at, 0, 5) === substr($original->ends_at, 0, 5));
            if ($recipients->count() !== 1) continue;
            $recipient = $recipients->first();
            $parts = collect([$recipient]);
            if (substr($recipient->starts_at, 0, 5) !== substr($original->starts_at, 0, 5)) {
                $remainder = $sameSlot->first(fn (Schedule $lesson) => $lesson->subject_id === $original->subject_id
                    && $lesson->teacher_id === $original->teacher_id && $lesson->starts_at === $original->starts_at
                    && substr($lesson->ends_at, 0, 5) === substr($recipient->starts_at, 0, 5));
                if (!$remainder) continue;
                $parts->push($remainder);
            }
            if (!isset($after[$original->subject_id], $after[$recipient->subject_id])
                || $after[$recipient->subject_id]['required_weekly_minutes'] < 60) continue;
            $before = $after;
            foreach ([$original->subject_id => 60, $recipient->subject_id => -60] as $id => $delta) {
                $before[$id]['required_weekly_minutes'] += $delta;
                $before[$id]['lesson_minutes'] = KhmerLessonDuration::forAllocation($before[$id]['name'], $before[$id]['required_weekly_minutes']);
            }

            return [
                'originals' => [$original->id], 'replacements' => $parts->pluck('id')->all(),
                'before' => $before, 'after' => $after, 'relaxation' => $class->weekly_relaxation_minutes,
            ];
        }

        return null;
    }

    private function replaceLessonHour(Schedule $lesson, Subject $recipient): array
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

        return [$remainder, $replacement];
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
