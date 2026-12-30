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
    public function assignedSubjectKeys(array $groups): Collection
    {
        return collect($groups)->flatMap(fn ($group) => array_keys($group['subjects']))
            ->map(fn ($name) => Str::lower(Str::squish($name)))->flip();
    }

    public function subjectNames(array $groups): Collection
    {
        return collect($groups)->flatMap(fn ($group) => array_keys($group['subjects']))
            ->merge(DB::table('schedule_catalog_subjects')->pluck('name'))
            ->unique(fn (string $name) => Str::lower($name))->sort(SORT_NATURAL | SORT_FLAG_CASE);
    }

    public function periodMinutes(Collection $lessons, \App\Models\EveningStudyPeriod $period): Collection
    {
        $minutes = [];
        foreach ($lessons as $lesson) {
            if (!$lesson->subject_id || $lesson->isRelaxation()) continue;
            $duration = TeacherManagementService::duration(
                max(substr($lesson->starts_at, 0, 5), substr($period->starts_at, 0, 5)),
                min(substr($lesson->ends_at, 0, 5), substr($period->ends_at, 0, 5))
            );
            if ($duration) $minutes[$lesson->subject_id] = ($minutes[$lesson->subject_id] ?? 0) + $duration;
        }
        return collect($minutes);
    }

    public function programHours(string $year, string $program, string $week, bool $labelEvenings = false): array
    {
        if ($program === 'Khmer') {
            return $week === 'weekday' ? $this->forAcademicYear($year) : [];
        }

        $classes = SchoolClass::with('classGroup')->where('program', $program)->get()
            ->reject(fn ($class) => $class->classGroup?->status === 'inactive')
            ->sortBy('label', SORT_NATURAL)->unique(fn ($class) => $class->timetableOwnerId());
        $owners = $classes->map->timetableOwnerId()->values();
        $periods = $labelEvenings && $classes->contains('session', 'Evening')
            ? \App\Models\EveningStudyPeriod::where('program', $program)->orderBy('id')->get()
            : collect();
        $lessons = Schedule::forAcademicYear($year)->whereIn('school_class_id', $owners)
            ->whereNotNull('subject_id')->get(['school_class_id', 'subject_id', 'day', 'entry_type', 'starts_at', 'ends_at'])
            ->groupBy('school_class_id');
        $subjects = Subject::whereIn('school_class_id', $owners)->orderBy('name')->get()->groupBy('school_class_id');
        $days = $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
        $draft = app(ClassResetDraft::class);
        $groups = [];
        foreach ($classes as $class) {
            $id = $class->timetableOwnerId();
            $all = $lessons->get($id, collect());
            $matching = $all->whereIn('day', $days);
            $type = $class->classGroup?->class_days;
            $classSubjects = $subjects->get($id, collect());
            $configured = $classSubjects->contains(fn ($subject) => isset($subject->schedule_targets[$year][$week]));
            if ($type ? $type !== $week : (!$configured && $matching->isEmpty() && ($week === 'weekend' || $all->isNotEmpty()))) continue;

            $minutes = $draft->minutesBySubject($matching);
            $weekend = $draft->usesWeekendTargets($class, collect(), $week);
            $classHours = $classSubjects->mapWithKeys(fn ($subject) => [
                $subject->name => ($subject->scheduleTarget($year, $week)
                    ?? $draft->target($subject, $minutes, [], weekendTargets: $weekend)) / 60,
            ]);
            $allocations = $classSubjects->mapWithKeys(fn ($subject) => [
                $subject->name => isset($subject->schedule_targets['settings'][$year][$week])
                    ? $subject->schedule_targets['settings'][$year][$week] / 60
                    : $classHours[$subject->name],
            ])->filter();
            $group = ['heading' => $class->label, 'allocations' => $allocations, 'configured' => false,
                'classHours' => $classHours->filter(),
                'catalog' => $allocations->keys()->merge($classSubjects
                    ->filter(fn ($subject) => $subject->schedule_targets['catalog'][$year][$week] ?? false)
                    ->pluck('name'))->unique()->values(),
                'owner' => $id, 'grade' => $class->timetableGrade(), 'session' => $class->session];
            if ($class->session !== 'Evening' || $periods->count() < 2) {
                $groups[] = $group;
                continue;
            }
            // Targets belong to the whole week. Count only scheduled minutes inside each period.
            $names = $classSubjects->pluck('name', 'id');
            $teaching = $matching->reject(fn ($lesson) => $lesson->isRelaxation());
            $before = count($groups);
            foreach ($periods as $index => $period) {
                $minutes = $this->periodMinutes($teaching, $period)
                    ->filter(fn ($value, $id) => $names->has($id))
                    ->mapWithKeys(fn ($value, $id) => [$names[$id] => $value]);
                if ($minutes->isEmpty() && $teaching->isNotEmpty()) continue;
                $groups[] = [
                    'heading' => preg_replace('/\bEvening\b(?= |$)/u', __('Evening '.($index + 1)), $class->label),
                    'periodIndex' => $index,
                    'classHours' => $minutes->sortKeys()->map(fn ($value) => $value / 60),
                ] + $group;
            }
            // Keep legacy schedules outside the configured period times accessible.
            if (count($groups) === $before) $groups[] = $group;
        }

        return $groups;
    }

    public function changeProgramSubject(array $data): void
    {
        app(TeacherManagementService::class)->locked(function () use ($data) {
            $year = $data['academic_year'];
            $week = $data['class_days'];
            $names = collect($data['names'] ?? [$data['name']])->map(fn ($name) => Str::squish($name));
            $keys = $names->map(fn ($name) => Str::lower($name))->flip();
            $stop = $data['operation'] === 'stop';
            $groups = collect($this->programHours($year, $data['program'], $week))
                ->filter(fn ($group) => ($data['grade'] === 'all' || $group['grade'] === (int) $data['grade'])
                    && ($data['session'] === 'all' || $group['session'] === $data['session']));
            if ($groups->isEmpty() || $keys->has('')) {
                throw ValidationException::withMessages(['name' => __('Enter a subject and select a matching class.')]);
            }
            $owners = $groups->pluck('owner');
            if (DB::table('timetable_class_resets')->where('academic_year', $year)->whereIn('timetable_owner_id', $owners)->exists()) {
                throw ValidationException::withMessages(['name' => __('Finish or restore the class schedule draft before changing subjects.')]);
            }
            $existing = Subject::whereIn('school_class_id', $owners)->lockForUpdate()->get()
                ->filter(fn ($subject) => $keys->has(Str::lower(Str::squish($subject->name))))->groupBy('school_class_id');
            $changed = 0;
            $stoppedIds = [];
            foreach ($groups as $group) {
                $matches = $existing->get($group['owner'], collect());
                $active = $group['catalog']->map(fn ($label) => Str::lower(Str::squish($label)))->flip();
                if ($stop) {
                    $items = $matches->filter(fn ($item) => $active->has(Str::lower(Str::squish($item->name))));
                } else {
                    if ($active->has(Str::lower($names->first()))) continue;
                    $items = [$matches->first() ?? new Subject([
                        'school_class_id' => $group['owner'], 'name' => $names->first(),
                        'code' => 'SCH-'.Str::uuid(), 'schedule_targets' => ['default' => 0],
                    ])];
                }
                foreach ($items as $item) {
                    $targets = $item->schedule_targets ?? [];
                    unset($targets['settings'][$year][$week]);
                    if ($stop) unset($targets['catalog'][$year][$week]);
                    elseif (!isset($data['hours'])) $targets['catalog'][$year][$week] = true;
                    $targets[$year][$week] = $stop ? 0 : (int) ($data['hours'] ?? 0) * 60;
                    $item->schedule_targets = $targets;
                    $item->save();
                    if ($stop) $stoppedIds[] = $item->id;
                    $changed++;
                }
            }
            if (!$changed) {
                throw ValidationException::withMessages(['name' => $stop
                    ? __('This subject is not active in the selected classes.')
                    : __('This subject already exists in all selected classes.')]);
            }
            if ($stop) {
                $lessons = Schedule::forAcademicYear($year)->whereIn('subject_id', $stoppedIds)
                    ->whereIn('day', $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS);
                if ((clone $lessons)->whereNull('academic_year')->exists()) {
                    throw ValidationException::withMessages(['name' => __('Assign an academic year to the matching lessons before stopping this subject.')]);
                }
                // A manually scheduled replacement may itself be stopped later.
                // Retire the earlier marker before releasing that time again.
                $prior = Schedule::withoutGlobalScope('active')->where('vacated_by_subject_stop', true)
                    ->where('academic_year', $year)->whereIn('school_class_id', $owners)->get();
                if ($prior->isNotEmpty()) {
                    $occupied = (clone $lessons)->get()->groupBy('school_class_id');
                    $superseded = $prior->filter(fn ($slot) => $occupied->get($slot->school_class_id)?->contains(
                        fn ($entry) => $entry->day === $slot->day && TeacherManagementService::overlaps(
                            $entry->starts_at, $entry->ends_at, $slot->starts_at, $slot->ends_at
                        )
                    ));
                    Schedule::withoutGlobalScope('active')->whereKey($superseded->modelKeys())->update(['vacated_by_subject_stop' => false]);
                }
                $lessons->update(['cancelled_at' => now(), 'vacated_by_subject_stop' => true]);
            }
        });
    }

    public function placeCatalogSubject(array $data): void
    {
        app(TeacherManagementService::class)->locked(function () use ($data) {
            $class = SchoolClass::findOrFail($data['class'])->timetableOwner();
            $year = $data['academic_year'];
            $week = $data['class_days'];
            $days = $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
            $name = $data['name'];
            $newTimeSlot = isset($data['day']);
            $invalid = fn () => ValidationException::withMessages(['name' => __('Choose a subject and an available period in the same program and week.')]);
            if ($class->program !== $data['program']
                || ($class->program === 'Khmer' && !isset($data['slot']) && !$newTimeSlot)
                || (!isset($data['slot']) && !$newTimeSlot && $class->session !== 'Evening')
                || DB::table('timetable_class_resets')->where('academic_year', $year)->where('timetable_owner_id', $class->id)->exists()) {
                throw $invalid();
            }
            if ($newTimeSlot && !in_array($data['day'], $days, true)) throw $invalid();
            // Validate against this class's schedule before any curriculum transfer.
            $classSubjects = $class->subjects()->get();
            $catalogSubject = $classSubjects->firstWhere('name', $name);
            $allLessons = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
                ->whereNotNull('subject_id')
                ->get(['subject_id', 'day', 'entry_type', 'starts_at', 'ends_at']);
            $matchingLessons = $allLessons->whereIn('day', $days);
            $configured = $classSubjects->contains(fn ($item) => isset($item->schedule_targets[$year][$week]));
            $classDays = $class->classGroup?->class_days;
            if ($class->classGroup?->status === 'inactive' || ($classDays && $classDays !== $week)
                || (! $classDays && ! $configured && $matchingLessons->isEmpty()
                    && ($week === 'weekend' || $allLessons->isNotEmpty()))) {
                throw $invalid();
            }
            $draft = app(ClassResetDraft::class);
            $used = $draft->minutesBySubject($matchingLessons);
            $weekendTargets = $draft->usesWeekendTargets($class, collect(), $week);
            $classHours = $classSubjects->mapWithKeys(fn ($item) => [
                $item->name => ($item->scheduleTarget($year, $week)
                    ?? $draft->target($item, $used, [], weekendTargets: $weekendTargets)) / 60,
            ]);
            $classTarget = (int) round($classHours->get($name, 0) * 60);
            $programHasSubject = $catalogSubject || Subject::where('name', $name)
                ->whereHas('schoolClass', fn ($query) => $query->where('program', $class->program))->exists()
                || ($class->program === 'Khmer' && DB::table('schedule_catalog_subjects')
                    ->where('name_key', Str::lower(Str::squish($name)))->exists());
            if (! $programHasSubject) throw $invalid();
            $empty = Schedule::vacatedSlots()->forAcademicYear($year)->where('school_class_id', $class->id)
                ->whereIn('day', $days)->lockForUpdate()->get();
            $slot = isset($data['slot']) ? $empty->find($data['slot']) : null;
            if (!$newTimeSlot && ($empty->isEmpty() || (isset($data['slot']) && !$slot))) throw $invalid();
            $duration = fn ($lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at);
            $minutes = $slot ? $duration($slot) : ($newTimeSlot
                ? TeacherManagementService::duration($data['starts_at'], $data['ends_at']) : $data['hours'] * 60);
            if ($class->program === 'Khmer') {
                $this->reallocateKhmerPlacementHours($class, $year, $week, $name, $minutes, $classSubjects, $used);
                $classSubjects = $class->subjects()->get();
                $used = $draft->minutesBySubject($matchingLessons);
                $classHours = $classSubjects->mapWithKeys(fn ($item) => [
                    $item->name => ($item->scheduleTarget($year, $week)
                        ?? $draft->target($item, $used, [], weekendTargets: $weekendTargets)) / 60,
                ]);
                $classTarget = (int) round($classHours->get($name, 0) * 60);
            }
            $subject = $class->subjects()->where('name', $name)->lockForUpdate()->first();
            $target = (int) round($classTarget);
            if ($class->program === 'Khmer') {
                if (!$subject || !$target || $used->get($subject->id, 0) + $minutes > $target) {
                    throw ValidationException::withMessages(['name' => __('This subject has no remaining weekly hours in this class.')]);
                }
                if ($slot) {
                    $this->fillStoppedSlots($data + ['subject' => $subject->id, 'slots' => [$slot->id]]);
                    return;
                }
            } elseif ($class->session === 'Evening' && ($newTimeSlot || $slot)) {
                $startsAt = $slot?->starts_at ?? $data['starts_at'];
                $endsAt = $slot?->ends_at ?? $data['ends_at'];
                $period = \App\Models\EveningStudyPeriod::where('program', $class->program)
                    ->where('starts_at', '<=', $startsAt)->where('ends_at', '>=', $endsAt)->first();
                if (!$period) throw $invalid();
                $periodMinutes = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
                    ->whereIn('day', $days)->where('starts_at', '>=', $period->starts_at)
                    ->where('ends_at', '<=', $period->ends_at)->get()
                    ->sum(fn ($lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at));
                if ($periodMinutes + $minutes > 300) {
                    throw ValidationException::withMessages(['name' => __('Each evening session can contain at most 5 hours in total.')]);
                }
                $subject ??= new Subject(['school_class_id' => $class->id, 'name' => $name,
                    'code' => 'SCH-'.Str::uuid(), 'schedule_targets' => ['default' => 0]]);
                $subject->save();
                $subjectTarget = $subject->scheduleTarget($year, $week) ?? (int) $subject->required_weekly_minutes;
                $this->setClassTarget($subject, $year, $week, max($subjectTarget, $used->get($subject->id, 0) + $minutes));
            } elseif ($target) {
                if (!$subject || (!$slot && !$newTimeSlot)) {
                    throw ValidationException::withMessages(['name' => __('This subject already has weekly hours. Use its remaining hours or choose another subject.')]);
                }
                // Each catalog drop adds one period to this subject's weekly allocation.
                $this->setClassTarget($subject, $year, $week, $target + $minutes);
            } else {
                $reserved = max(0, (int) round($classHours->sum() * 60) - $used->sum());
                if ($minutes + $reserved > $empty->sum($duration)) {
                    throw ValidationException::withMessages(['hours' => __('These periods are already reserved for other weekly subjects.')]);
                }
                $subject ??= new Subject(['school_class_id' => $class->id, 'name' => $name,
                    'code' => 'SCH-'.Str::uuid(), 'schedule_targets' => ['default' => 0]]);
                $this->setClassTarget($subject, $year, $week, $minutes);
            }
            if ($slot) {
                $this->fillStoppedSlots($data + ['subject' => $subject->id, 'slots' => [$slot->id]]);
            } elseif ($newTimeSlot) {
                $roomLesson = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
                    ->whereIn('day', $days)->whereNotNull('classroom_id')->get()
                    ->sortBy(fn ($lesson) => $lesson->day === $data['day'] ? 0 : 1)->first();
                if (!$roomLesson) throw ValidationException::withMessages(['name' => __('Assign a classroom to this class before adding a lesson in an empty period.')]);
                $teacherId = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
                    ->whereIn('day', $days)->where('subject_id', $subject->id)->whereNotNull('teacher_id')->value('teacher_id');
                $lesson = new Schedule([
                    'academic_year' => $year, 'school_class_id' => $class->id, 'day' => $data['day'],
                    'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'],
                    'classroom_id' => $roomLesson->classroom_id, 'room' => $roomLesson->room,
                    'entry_type' => Schedule::TYPE_ACADEMIC, 'subject_id' => $subject->id, 'teacher_id' => $teacherId,
                ]);
                app(LessonManagementService::class)->validate($lesson, teacherRules: $teacherId !== null);
                $lesson->saveQuietly();
            }
        });
    }

    public function fillStoppedSlots(array $data): void
    {
        app(TeacherManagementService::class)->locked(function () use ($data) {
            $class = SchoolClass::findOrFail($data['class'])->timetableOwner();
            $year = $data['academic_year'];
            $week = $data['class_days'];
            $days = $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
            $subject = Subject::where('school_class_id', $class->id)->lockForUpdate()->findOrFail($data['subject']);
            $target = $subject->scheduleTarget($year, $week);
            if ($target === null && $class->program === 'Khmer') {
                $target = (int) $subject->required_weekly_minutes;
            }
            if ($class->session === 'Evening') {
                if (count($data['slots']) !== 1) {
                    throw ValidationException::withMessages(['slots' => __('Choose one empty evening period.')]);
                }
                if ($target === null) {
                    $draft = app(ClassResetDraft::class);
                    $target = $draft->target($subject, collect(), [], weekendTargets: $draft->usesWeekendTargets($class, collect(), $week));
                }
            }
            if ($class->classGroup?->status === 'inactive'
                || ($class->classGroup?->class_days && $class->classGroup->class_days !== $week)
                || !$target || DB::table('timetable_class_resets')->where('academic_year', $year)
                    ->where('timetable_owner_id', $class->id)->exists()) {
                throw ValidationException::withMessages(['subject' => __('Choose an active added subject for this class and week.')]);
            }
            $slots = Schedule::vacatedSlots()->forAcademicYear($year)->where('school_class_id', $class->id)
                ->whereIn('day', $days)
                ->whereIn('id', $data['slots'])->lockForUpdate()->get();
            if ($slots->count() !== count($data['slots'])) {
                throw ValidationException::withMessages(['slots' => __('The empty periods changed. Reload Class records and try again.')]);
            }
            $scheduled = Schedule::forAcademicYear($year)->whereIn('day', $days)
                ->where('subject_id', $subject->id)->get();
            $minutes = $scheduled->concat($slots)->sum(fn ($entry) => TeacherManagementService::duration($entry->starts_at, $entry->ends_at));
            if ($minutes > $target) {
                if ($class->program === 'Khmer' || $class->session === 'Evening') {
                    throw ValidationException::withMessages(['slots' => __('This lesson would exceed the subject’s weekly hours.')]);
                }
                $targets = $subject->schedule_targets;
                $targets[$year][$week] = $minutes;
                $subject->schedule_targets = $targets;
                $subject->save();
            }
            $service = app(LessonManagementService::class);
            foreach ($slots as $slot) {
                $period = $class->session === 'Evening' ? \App\Models\EveningStudyPeriod::where('program', $class->program)
                    ->where('starts_at', '<=', $slot->starts_at)->where('ends_at', '>=', $slot->ends_at)->first() : null;
                $teachers = Schedule::forAcademicYear($year)->whereIn('day', $days)
                    ->where('school_class_id', $class->id)->where('entry_type', Schedule::TYPE_ACADEMIC)
                    ->when($period, fn ($q) => $q->where('starts_at', '>=', $period->starts_at)->where('ends_at', '<=', $period->ends_at))
                    ->whereNotNull('teacher_id')->distinct()->pluck('teacher_id');
                $teacherId = $teachers->isEmpty() ? ($slot->teacher_id ?? $class->teacher_id)
                    : ($teachers->count() === 1 ? $teachers->first() : null);
                $lesson = new Schedule($slot->only(['academic_year', 'school_class_id', 'day', 'starts_at', 'ends_at',
                    'classroom_id', 'room', 'room_change_reason']) + [
                    'subject_id' => $subject->id, 'entry_type' => Schedule::TYPE_ACADEMIC, 'teacher_id' => $teacherId,
                ]);
                if (!$lesson->classroom_id) {
                    throw ValidationException::withMessages(['slots' => __('A vacated lesson has no physical classroom. Assign a room using Add lesson.')]);
                }
                try {
                    $service->validate($lesson, teacherRules: $teacherId !== null);
                } catch (ValidationException $exception) {
                    $messages = collect($exception->errors())->flatten();
                    if (! $teacherId || ! $messages->contains(__('Teacher is unavailable during this lesson.'))) {
                        throw $exception;
                    }

                    // Non-Khmer classes keep their one assigned classroom teacher across subjects.
                    // Preserve that assignment when only the teacher's availability window rejects it.
                    if ($class->program === 'Khmer') $lesson->teacher_id = null;
                    $service->validate($lesson, teacherRules: false);
                }
                DB::table('schedules')->insert($lesson->getAttributes() + ['created_at' => now(), 'updated_at' => now()]);
            }
            Schedule::withoutGlobalScope('active')->whereKey($slots->modelKeys())
                ->update(['vacated_by_subject_stop' => false, 'binned_at' => null]);
        });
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
                    'ownerIds' => $owners->values()->all(),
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
        $sessionOrder = array_flip(['Morning', 'Afternoon', 'Evening']);

        return CurriculumProfile::where('program', 'Khmer')->whereBetween('grade', [7, 12])
            ->with('requirements')->orderBy('grade')->orderBy('stream')->get()
            ->filter(fn (CurriculumProfile $profile) => $this->hasCustomHours($profile)
                && $classes->has($profile->grade.':'.$profile->stream))
            ->map(fn (CurriculumProfile $profile) => [
                'group' => $profile->grade.':'.$profile->stream,
                'label' => $profile->label,
                'sections' => $classes->get($profile->grade.':'.$profile->stream)->whereNotNull('section')
                    ->sortBy([
                        fn (SchoolClass $a, SchoolClass $b) => strnatcasecmp($a->section, $b->section),
                        fn (SchoolClass $a, SchoolClass $b) => ($sessionOrder[$a->session] ?? 3) <=> ($sessionOrder[$b->session] ?? 3),
                    ])->unique(fn (SchoolClass $class) => $class->section.':'.$class->session)->map(fn (SchoolClass $class) => [
                        'label' => trim($profile->grade.$class->section.' '.($class->session ? __($class->session) : '')),
                        'classId' => $class->id,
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

    public function follow(string $year, string $group, ?string $section, int $lessonId, string $recipient, string $startsAt): void
    {
        [$grade, $stream] = explode(':', $group, 2);
        app(TeacherManagementService::class)->locked(function () use ($year, $group, $grade, $stream, $section, $lessonId, $recipient, $startsAt) {
            $profile = CurriculumProfile::where('program', 'Khmer')->where('grade', $grade)->where('stream', $stream)->first();
            $classes = $this->classesByGrade()->get($group, collect())
                ->when($section !== null, fn (Collection $classes) => $classes->where('section', $section));
            if (! $profile || $classes->isEmpty()) {
                throw ValidationException::withMessages(['section' => __('Choose a class in this grade or stream.')]);
            }

            $owners = $classes->map->timetableOwnerId()->unique()->values();
            $ownerId = Schedule::forAcademicYear($year)->whereIn('school_class_id', $owners)->whereKey($lessonId)->value('school_class_id');
            if (!$ownerId) {
                throw ValidationException::withMessages(['lesson' => __('Choose an available lesson in this class.')]);
            }
            $resetBatch = DB::table('timetable_reset_settings')->where('id', 1)->value('batch');
            if (DB::table('timetable_class_resets')->where('timetable_owner_id', $ownerId)->where('academic_year', $year)->exists()
                || ($resetBatch && Schedule::withoutGlobalScope('active')->where('school_class_id', $ownerId)
                    ->forAcademicYear($year)->where('reset_batch', $resetBatch)->exists())) {
                throw ValidationException::withMessages(['section' => __('Finish or restore the schedule draft before applying saved hours.')]);
            }

            $this->followClass($year, SchoolClass::findOrFail($ownerId), $profile, $lessonId, $recipient, $startsAt);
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

    private function setClassTarget(Subject $subject, string $year, string $week, int $minutes): void
    {
        $targets = $subject->schedule_targets ?? [];
        $targets[$year][$week] = $minutes;
        $subject->schedule_targets = $targets;
        $subject->save();
    }

    private function reallocateKhmerPlacementHours(
        SchoolClass $class,
        string $year,
        string $week,
        string $name,
        int $minutes,
        Collection $classSubjects,
        Collection $used,
    ): void {
        $curriculum = app(KhmerCurriculumService::class);
        $profile = $curriculum->profileFor($class);
        $canonicalName = KhmerCurriculumService::ALIASES[$name] ?? $name;
        $requirements = $profile?->requirements ?? collect();
        $profileTarget = (int) ($requirements->firstWhere('name', $canonicalName)?->weekly_minutes ?? 0);
        $draft = app(ClassResetDraft::class);
        $weekendTargets = $draft->usesWeekendTargets($class, collect(), $week);
        $usedByName = $classSubjects->groupBy(fn (Subject $subject) =>
            KhmerCurriculumService::ALIASES[$subject->name] ?? $subject->name
        )->map(fn (Collection $subjects) => $subjects->sum(fn (Subject $subject) => $used->get($subject->id, 0)));
        $targetsByName = $classSubjects->groupBy(fn (Subject $subject) =>
            KhmerCurriculumService::ALIASES[$subject->name] ?? $subject->name
        )->map(fn (Collection $subjects) => $subjects->sum(fn (Subject $subject) =>
            $subject->scheduleTarget($year, $week)
                ?? $draft->target($subject, $used, [], weekendTargets: $weekendTargets)
        ));
        $recipientTarget = $targetsByName->get($canonicalName, $profileTarget);
        $recipientUsed = $usedByName->get($canonicalName, 0);
        $needed = max(0, $recipientUsed + $minutes - $recipientTarget);
        if (!$needed) return;
        if (!$profile || $profileTarget > 0 || $recipientUsed > 0 || $needed % 60 !== 0) {
            throw ValidationException::withMessages(['name' => __('This subject needs weekly hours assigned before it can be placed.')]);
        }

        $donors = $requirements->filter(function ($requirement) use ($canonicalName, $needed, $usedByName, $targetsByName) {
            $donorName = $requirement->name;
            $donorTarget = $targetsByName->get($donorName, (int) $requirement->weekly_minutes);

            return $donorName !== $canonicalName
                && $donorTarget >= $needed
                && $donorTarget - $usedByName->get($donorName, 0) >= $needed;
        });
        if ($donors->count() !== 1) {
            throw ValidationException::withMessages(['name' => __('Choose a subject with unfilled weekly hours to give this period to the selected subject.')]);
        }

        $donorName = $donors->first()->name;
        for ($transferred = 0; $transferred < $needed; $transferred += 60) {
            $this->transferHour($year, (int) $profile->grade, (string) $profile->stream, $donorName, $canonicalName);
        }
    }

    public function removeClassSubject(array $data): int
    {
        return app(TeacherManagementService::class)->locked(function () use ($data) {
            $class = SchoolClass::findOrFail($data['class'])->timetableOwner();
            $year = $data['academic_year'];
            $week = $data['class_days'];
            $invalid = fn () => ValidationException::withMessages(['subject' => __('Check the class and weekly hours. Reload the schedule and try again.')]);
            if (!$class->program || $class->program === 'Khmer' || ($class->session === 'Evening' && isset($data['recipient']))
                || $class->classGroup?->status === 'inactive'
                || ($class->classGroup?->class_days && $class->classGroup->class_days !== $week)
                || DB::table('timetable_class_resets')->where('timetable_owner_id', $class->id)->where('academic_year', $year)->exists()) {
                throw $invalid();
            }
            $ids = array_filter([$data['subject'], $data['recipient'] ?? null]);
            $subjects = $class->subjects()->whereKey($ids)->lockForUpdate()->get()->keyBy('id');
            if ($subjects->count() !== count($ids)) throw $invalid();
            $from = $subjects[$data['subject']];
            $to = $subjects->get($data['recipient'] ?? null);
            $lessons = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
                ->whereIn('day', $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS)
                ->whereIn('subject_id', $subjects->keys())->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->lockForUpdate()->get();
            $draft = app(ClassResetDraft::class);
            $used = $draft->minutesBySubject($lessons);
            $targets = $subjects->map(fn ($subject) => $subject->scheduleTarget($year, $week)
                ?? $draft->target($subject, $used, [], weekendTargets: $draft->usesWeekendTargets($class, collect(), $week)));
            $moving = $lessons->where('subject_id', $from->id);
            if ($targets[$from->id] !== (int) $data['minutes'] || ($to && $moving->isEmpty())
                || ($to && $targets[$to->id] !== (int) $data['recipient_minutes'])
                || $moving->whereNull('academic_year')->isNotEmpty()
                || $used->sum() > $targets->sum()) throw $invalid();

            // Preserve the original settings across successive class-only transfers.
            foreach ($subjects as $subject) {
                $values = $subject->schedule_targets ?? [];
                $values['settings'][$year][$week] ??= $targets[$subject->id];
                $subject->schedule_targets = $values;
            }
            $this->setClassTarget($from, $year, $week, 0);
            if (!$to) {
                $movingIds = $moving->modelKeys();
                Schedule::whereKey($movingIds)->update(['cancelled_at' => now(), 'vacated_by_subject_stop' => true]);
                return 0;
            }
            $this->setClassTarget($to, $year, $week, $targets->sum());
            $teacherId = $lessons->where('subject_id', $to->id)->pluck('teacher_id')->filter()->first();
            $this->reassignLessons($moving, $to, $teacherId);
            return $moving->whereNull('teacher_id')->count();
        });
    }

    private function reassignLessons(Collection $selected, Subject $recipient, ?int $teacherId = null): void
    {
        // Apply the whole transfer before validating the resulting weekly timetable.
        $teacher = $teacherId ? \App\Models\User::findOrFail($teacherId) : null;
        Schedule::whereKey($selected->pluck('id')->all())->update(['subject_id' => $recipient->id]);
        foreach ($selected as $lesson) {
            $lesson->subject_id = $recipient->id;
            if ($teacher && $lesson->teacher_id != $teacherId) {
                $lesson->teacher_id = $teacherId;
                $lesson->teacher_attendance_starts_on = app(\App\Support\TeacherSessionPrograms::class)
                    ->attendanceStartForLesson($teacher, $lesson);
                Schedule::whereKey($lesson->id)->update([
                    'teacher_id' => $teacherId,
                    'teacher_attendance_starts_on' => $lesson->teacher_attendance_starts_on,
                ]);
            }
        }
        $rules = app(LessonManagementService::class);
        foreach ($selected as $lesson) {
            $changedTeacher = $lesson->isDirty('teacher_id');
            try {
                $rules->validate($lesson, teacherRules: $changedTeacher);
            } catch (ValidationException $error) {
                if (!$changedTeacher) throw $error;
                // Retry without a teacher. Class, room and curriculum errors still abort the transfer.
                $lesson->teacher_id = null;
                $lesson->teacher_attendance_starts_on = null;
                $rules->validate($lesson, teacherRules: false);
                Schedule::whereKey($lesson->id)->update([
                    'teacher_id' => null, 'teacher_attendance_starts_on' => null,
                ]);
            }
        }
    }

    public function allocateSubject(array $data): void
    {
        app(TeacherManagementService::class)->locked(function () use ($data) {
            $class = SchoolClass::findOrFail($data['class'])->timetableOwner();
            $year = $data['academic_year'];
            $name = $data['name'];
            $minutes = 60 * $data['hours'];
            $invalid = fn () => ValidationException::withMessages(['slots' => __('Choose matching weekday lessons in this class. Refresh if the schedule changed.')]);
            $evening = $class->session === 'Evening';
            if ($class->program !== $data['program'] || $class->program === 'Khmer'
                || ($evening && $class->classGroup?->class_days === 'weekend')
                || DB::table('timetable_class_resets')->where('timetable_owner_id', $class->id)->where('academic_year', $year)->exists()) {
                throw $invalid();
            }
            $groups = collect($this->programHours($year, $class->program, 'weekday'));
            $group = $groups->firstWhere('owner', $class->id);
            if (!$group || !$groups->contains(fn ($row) => $row['catalog']->containsStrict($name))) throw $invalid();
            $targets = $group['classHours']->map(fn ($hours) => (int) round(60 * $hours));
            $lessons = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
                ->whereIn('day', TeacherManagementService::DAYS)->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->whereNotNull('subject_id')->lockForUpdate()->get()->keyBy('id');
            $subjects = $class->subjects()->lockForUpdate()->get()->keyBy('id');
            $used = app(ClassResetDraft::class)->minutesBySubject($lessons);
            $rules = app(LessonManagementService::class);
            $selected = collect($data['slots'])->map(function ($choice) use ($lessons, $rules, $invalid, $year) {
                $lesson = $lessons->get($choice['id']);
                if (!$lesson || $lesson->academic_year !== $year || $rules->version($lesson) !== $choice['version']) throw $invalid();
                return $lesson;
            });
            $taken = app(ClassResetDraft::class)->minutesBySubject($selected);
            if ($taken->sum() !== $minutes || (!$evening && $used->sum() > 1200)) throw $invalid();
            $recipient = $subjects->firstWhere('name', $name) ?? new Subject([
                'school_class_id' => $class->id, 'name' => $name, 'code' => 'SCH-'.Str::uuid(), 'schedule_targets' => ['default' => 0],
            ]);
            // A newly added subject may already have pushed the plan above 20 hours.
            $existing = $targets->get($name, 0);
            $excess = $evening ? 0 : max(0, $targets->sum() - 1200);
            if ($existing - $excess < $used->get($recipient->id, 0)) {
                throw ValidationException::withMessages(['name' => __('Resolve the extra weekly hours on other subjects first.')]);
            }
            foreach ($taken as $id => $amount) {
                $donor = $subjects->get($id);
                if (!$donor || $donor->name === $name || $targets->get($donor->name, 0) < $used->get($id)) throw $invalid();
                if ($targets[$donor->name] === $amount) {
                    $values = $donor->schedule_targets ?? [];
                    $values['catalog'][$year]['weekday'] = true;
                    $donor->schedule_targets = $values;
                }
                $this->setClassTarget($donor, $year, 'weekday', $targets[$donor->name] - $amount);
            }
            $this->setClassTarget($recipient, $year, 'weekday', $existing - $excess + $minutes);
            $this->reassignLessons($selected, $recipient);
        });
    }

    public function transferClassHour(string $year, SchoolClass $class, int $lessonId, int $from, int $to, string $start): void
    {
        app(TeacherManagementService::class)->locked(function () use ($year, $class, $lessonId, $from, $to, $start) {
            $lessons = Schedule::forAcademicYear($year)->where('school_class_id', $class->id)
                ->whereIn('day', TeacherManagementService::DAYS)
                ->whereNotNull('subject_id')->lockForUpdate()->get()->reject->isRelaxation();
            $lesson = $lessons->find($lessonId);
            $subjects = $class->subjects()->lockForUpdate()->get()->keyBy('id');
            $minutes = app(ClassResetDraft::class)->minutesBySubject($lessons);
            $targets = $subjects->mapWithKeys(fn ($subject) => [$subject->id =>
                $subject->required_weekly_minutes ?: $minutes->get($subject->id, 0)]);
            if (!$lesson || (int) $lesson->subject_id !== $from || $from === $to
                || !$subjects->has($from) || !$subjects->has($to)
                || $minutes->get($from, 0) < 120 || $targets[$from] < 120 || !$targets[$to]
                || $targets->sum() > 1200 || $minutes->sum() > 1200
                || DB::table('timetable_class_resets')->where('timetable_owner_id', $class->id)->where('academic_year', $year)->exists()) {
                throw ValidationException::withMessages(['slot' => __('Choose a different subject with at least two hours in this class. Reload the schedule if it changed.')]);
            }

            $before = $this->classAllocations($class);
            $ids = $this->replaceLessonHour($lesson, $subjects[$to], $start);
            foreach ([$from => -60, $to => 60] as $id => $delta) {
                $total = $targets[$id] + $delta;
                DB::table('subjects')->where('id', $id)->update([
                    'required_weekly_minutes' => $total,
                    'lesson_minutes' => KhmerLessonDuration::forAllocation($subjects[$id]->name, $total),
                ]);
            }

            $teachers = $lessons->where('subject_id', $to)->pluck('teacher_id')->filter()->unique();
            if ($teachers->count() === 1 && ($teacher = \App\Models\User::find($teachers->first()))) {
                $new = Schedule::whereIn('id', $ids)->where('subject_id', $to)->firstOrFail();
                $rules = app(LessonManagementService::class);
                try {
                    $rules->checkUnassignedTeacher($new, $teacher, $year);
                } catch (ValidationException) {
                    // Leave this hour open for a different qualified teacher.
                    $teacher = null;
                }
                if ($teacher) {
                    $new->teacher_id = $teacher->id;
                    $new->saveQuietly();
                    $rules->startAttendanceForAssignment($new, $teacher);
                }
            }
            $this->saveReplacement($class, $year, $lesson, $ids, $before, $class->weekly_relaxation_minutes);
        });
    }

    private function followClass(string $year, SchoolClass $class, CurriculumProfile $profile, int $lessonId, string $recipient, string $startsAt): void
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
        $relaxation = $class->weekly_relaxation_minutes;
        $targets = $profile->requirements->pluck('weekly_minutes', 'name');
        app(KhmerCurriculumService::class)->configure($class, $profile);
        $subjects = $class->subjects()->whereNotNull('curriculum_requirement_id')->get()->keyBy('name');

        $donors = $lessons->keys()->mapWithKeys(fn (string $name) => [
            $name => min($previous->get($name, $scheduled[$name]) - $targets->get($name, 0), $scheduled[$name]),
        ])->filter(fn (int $minutes) => $minutes >= 60);

        $donor = $donors->keys()->first(fn ($name) => $lessons[$name]->contains('id', $lessonId));
        $lesson = $donor === null ? null : $lessons[$donor]->firstWhere('id', $lessonId);
        if (!$lesson || $duration($lesson) < 60
            || $targets->get($recipient, 0) - max($previous->get($recipient, 0), $scheduled->get($recipient, 0)) < 60) {
            throw ValidationException::withMessages(['lesson' => __('That replacement is no longer available. Reload the class schedule and choose again.')]);
        }

        $replacements = $this->replaceLessonHour($lesson, $subjects[$recipient], $startsAt);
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
        $this->saveReplacement($class, $year, $lesson, $replacements, $before, $relaxation);
    }

    private function saveReplacement(SchoolClass $class, string $year, Schedule $lesson, array $replacements, array $before, ?int $relaxation): void
    {
        DB::table('schedule_follow_changes')->insert([
            'school_class_id' => $class->id, 'academic_year' => $year,
            'snapshot' => json_encode([
                'changed_at' => now()->timestamp,
                'originals' => [$lesson->id], 'replacements' => $replacements,
                'before' => $before, 'after' => $this->classAllocations($class), 'relaxation' => $relaxation,
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    private function classAllocations(SchoolClass $class): array
    {
        return $class->subjects()->orderBy('id')->get(['id', 'name', 'required_weekly_minutes', 'lesson_minutes', 'curriculum_requirement_id'])
            ->keyBy('id')->map(fn (Subject $subject) => $subject->only(['name', 'required_weekly_minutes', 'lesson_minutes', 'curriculum_requirement_id']))->all();
    }

    public function latestUndoStep(string $year, SchoolClass $class): ?string
    {
        return $this->availableUndo($year, $class)['step'] ?? null;
    }

    public function availableUndo(string $year, SchoolClass $class): ?array
    {
        $owner = $class->timetableOwner();
        $change = $this->followChange($year, $owner->id);
        $snapshot = $change ? json_decode($change->snapshot, true, flags: JSON_THROW_ON_ERROR)
            : ($owner->program === 'Khmer' ? $this->legacyFollowSnapshot($year, $owner) : null);
        if (!$snapshot) return null;

        // Older snapshots have no timestamp. Only trust the matching lesson's own edit time.
        $changedAt = $snapshot['changed_at'] ?? null;
        if ($changedAt === null) {
            $lessons = Schedule::withoutGlobalScope('active')->where('school_class_id', $owner->id);
            if (isset($snapshot['assignment'])) {
                $lesson = $lessons->find($snapshot['assignment']);
                if (!$lesson || !hash_equals($snapshot['version'], app(LessonManagementService::class)->version($lesson))) {
                    return null;
                }
                $changedAt = $lesson->updated_at?->timestamp;
            } elseif (isset($snapshot['originals'][0])) {
                $changedAt = $lessons->find($snapshot['originals'][0])?->cancelled_at?->timestamp;
            }
        }
        if (!$changedAt) return null;
        $expiresAt = $changedAt + 24 * 60 * 60;
        if ($expiresAt <= now()->timestamp) return null;

        return ['step' => (string) ($change->id ?? 'legacy'), 'expiresAt' => $expiresAt, 'snapshot' => $snapshot];
    }

    public function restoreFollow(string $year, SchoolClass $class, ?string $expectedStep = null): void
    {
        app(TeacherManagementService::class)->locked(function () use ($year, $class, $expectedStep) {
            $owner = $class->timetableOwner();
            $undo = $this->availableUndo($year, $owner);
            if (!$undo) {
                throw ValidationException::withMessages(['class' => __('Undo is only available for 24 hours after a lesson change.')]);
            }
            $snapshot = $undo['snapshot'];
            $error = fn () => ValidationException::withMessages(['class' => __('The change could not be undone because the class schedule has changed.')]);
            if ($expectedStep !== null && $expectedStep !== $undo['step']) {
                throw $error();
            }
            if (isset($snapshot['class_assignment'])) {
                app(LessonManagementService::class)->undoClassTeacher($owner->id, $year, $snapshot);
                DB::table('schedule_follow_changes')->where('id', $undo['step'])->delete();
                return;
            }
            if (isset($snapshot['assignment'])) {
                $lesson = Schedule::forAcademicYear($year)->where('school_class_id', $owner->id)->find($snapshot['assignment']);
                if (!$lesson || ! hash_equals($snapshot['version'], app(LessonManagementService::class)->version($lesson))) {
                    throw $error();
                }
                $lesson->forceFill([
                    'teacher_id' => null,
                    'teacher_attendance_starts_on' => $snapshot['previous_attendance'],
                ])->saveQuietly();
                DB::table('schedule_follow_changes')->where('id', $undo['step'])->delete();
                return;
            }
            $current = $this->classAllocations($owner);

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
            foreach ($snapshot['after'] as $id => $applied) {
                $previous = $snapshot['before'][$id] ?? array_replace($applied, [
                    'required_weekly_minutes' => 0, 'curriculum_requirement_id' => null,
                ]);
                $changed = array_diff_assoc($previous, $applied);
                $unchangedSinceFollow = array_intersect_assoc($current[$id] ?? [], $applied);
                $restore = array_intersect_key($changed, $unchangedSinceFollow);
                if ($restore) DB::table('subjects')->where('id', $id)->update($restore);
            }
            if ((int) $owner->weekly_relaxation_minutes === 0) {
                $owner->update(['weekly_relaxation_minutes' => $snapshot['relaxation']]);
            }
            if ($undo['step'] !== 'legacy') {
                DB::table('schedule_follow_changes')->where('id', $undo['step'])->delete();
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
            ->whereNull('reset_batch')->with('subject:id,name')->orderByDesc('cancelled_at')->get();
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
            $donorName = KhmerCurriculumService::ALIASES[$original->subject?->name] ?? $original->subject?->name;
            $donorId = isset($after[$original->subject_id]) ? $original->subject_id : collect($after)
                ->search(fn ($subject) => (KhmerCurriculumService::ALIASES[$subject['name']] ?? $subject['name']) === $donorName
                    && $subject['required_weekly_minutes'] > 0);
            if ($donorId === false || !isset($after[$recipient->subject_id])) continue;

            $before = $after;
            // When original hours have already been restored, only the lesson records need changing.
            if ($after[$recipient->subject_id]['required_weekly_minutes'] >= 60) {
                foreach ([$donorId => 60, $recipient->subject_id => -60] as $id => $delta) {
                    $before[$id]['required_weekly_minutes'] += $delta;
                    $before[$id]['lesson_minutes'] = KhmerLessonDuration::forAllocation($before[$id]['name'], $before[$id]['required_weekly_minutes']);
                }
            }

            return [
                'originals' => [$original->id], 'replacements' => $parts->pluck('id')->all(),
                'before' => $before, 'after' => $after, 'relaxation' => $class->weekly_relaxation_minutes,
            ];
        }

        return null;
    }

    private function replaceLessonHour(Schedule $lesson, Subject $recipient, string $startsAt): array
    {
        $end = TeacherManagementService::minute($lesson->ends_at);
        $start = TeacherManagementService::minute($lesson->starts_at);
        $chosen = TeacherManagementService::minute($startsAt);
        $chosenEnd = $chosen + 60;
        if ($chosen < $start || $chosenEnd > $end || ($chosen - $start) % 60 !== 0) {
            throw ValidationException::withMessages(['starts_at' => __('Choose an hour within this lesson.')]);
        }
        $endsAt = sprintf('%02d:%02d', intdiv($chosenEnd, 60), $chosenEnd % 60);
        $entries = [
            $chosen > $start ? $lesson->replicate()->fill(['ends_at' => $startsAt]) : null,
            $lesson->replicate()->fill([
                'subject_id' => $recipient->id, 'teacher_id' => null, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
            ]),
            $chosenEnd < $end ? $lesson->replicate()->fill(['starts_at' => $endsAt]) : null,
        ];
        // The existing room and time are reused. The new subject awaits a qualified teacher.
        Schedule::whereKey($lesson->id)->update(['cancelled_at' => now()]);
        $ids = [];
        foreach (array_filter($entries) as $entry) {
            $ids[] = DB::table('schedules')->insertGetId($entry->getAttributes() + [
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $ids;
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
