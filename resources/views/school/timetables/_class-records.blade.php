<form @class(['class-record-filters', 'class-record-filters-with-stream' => $showStream]) @if($classResetBatch) data-restore-batch="{{ $classResetBatch }}" @endif
    data-class-program="{{ $selectedClass?->program }}" data-class-days="{{ $filters['class_days'] }}"
    data-class-session="{{ $selectedClass?->session }}"
    data-class-grade="{{ $selectedClass?->timetableGrade() }}"
    data-timetable-owner="{{ $selectedClass?->timetableOwnerId() }}"
    data-period-index="{{ $periodIndex ?? '' }}"
    @if($undoStep !== null) data-can-restore-follow="{{ $undoStep }}" data-undo-remaining="{{ $undoRemainingMs }}" data-undo-deadline="{{ $undoDeadline }}" @endif>
    @php
        $classSearchIndex = $classes->flatMap(function ($class) use ($evenings) {
            $periods = $class->session === 'Evening' ? $evenings->get($class->program, collect())->values() : collect();
            if ($class->program === 'Japan') $periods = $periods->take(1)->values();
            $periodIndexes = $periods->isNotEmpty() ? range(0, $periods->count() - 1) : [null];

            return collect($periodIndexes)->map(function ($periodIndex) use ($class) {
                $label = $periodIndex === null
                    ? $class->label
                    : preg_replace('/\\bEvening\\b(?= |$)/u', 'Evening '.($periodIndex + 1), $class->label);

                return [
                    'id' => $class->id,
                    'label' => $label,
                    'program' => $class->program,
                    'grade' => $class->classGroup?->grade,
                    'stream' => $class->classGroup?->stream,
                    'session' => $periodIndex === null ? $class->session : 'Evening '.($periodIndex + 1),
                ];
            });
        })->values();
    @endphp
    <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
    <script type="application/json" data-class-search-index>@json($classSearchIndex)</script>
    <label>{{ __('Week') }}
        <select name="class_days" class="form-select">
            <option value="weekday" @selected(($filters['class_days'] ?? '') === 'weekday')>{{ __('Weekday') }}</option>
            <option value="weekend" @selected(($filters['class_days'] ?? '') === 'weekend')>{{ __('Weekend') }}</option>
        </select>
    </label>
    @foreach([
        'program' => [__('Program'), __('No programs'), $weekPrograms],
        'grade' => [__('Grade'), __('All grades'), collect(range(1, 12))],
        'session' => [__('Session'), __('All sessions'), $sessionChoices],
    ] as $name => [$label, $placeholder, $choices])
        <label>{{ $label }}
            <select name="{{ $name }}" class="form-select">
                @if($name !== 'program' || $choices->isEmpty())
                    <option value="">{{ $placeholder }}</option>
                @endif
                @foreach($choices as $choice)
                    <option value="{{ $choice }}" @selected(($filters[$name] ?? '') === (string) $choice)>{{ __((string) $choice) }}</option>
                @endforeach
            </select>
        </label>
        @if($name === 'grade' && $showStream)
            <label>{{ __('Stream') }}
                <select name="stream" class="form-select">
                    <option value="">{{ __('All streams') }}</option>
                    @foreach(\App\Models\ClassGroup::STREAMS as $stream => $streamLabel)
                        <option value="{{ $stream }}" @selected(($filters['stream'] ?? '') === $stream)>{{ __($streamLabel) }}</option>
                    @endforeach
                </select>
            </label>
        @endif
    @endforeach
    @php
        $periodsFor = fn ($class) => $class?->session === 'Evening' ? $evenings->get($class->program, collect()) : collect();
        $eveningRows = $periodsFor($selectedClass);
        $displayClass = function ($class, $index) {
            if ($index === null) return $class->label;
            return preg_replace('/\bEvening\b(?= |$)/u', 'Evening '.($index + 1), $class->label);
        };
    @endphp
    <label>{{ __('Classroom') }}
        <select name="classroom" class="form-select">
            <option value="">{{ __('All classrooms') }}</option>
            @foreach($rooms as $room)
                <option value="{{ $room->id }}" @selected((int) ($filters['classroom'] ?? 0) === $room->id)>{{ $room->room_number }}</option>
            @endforeach
        </select>
    </label>
    <label class="class-record-cohort-filter">{{ __('Class and cohort') }}
        <input type="search" class="form-control form-control-sm mt-1" data-class-search
            aria-label="{{ __('Search all classes and cohorts') }}" placeholder="{{ __('Search all classes and cohorts') }}"
            value="{{ $selectedClass ? $displayClass($selectedClass, $periodIndex) : '' }}"
            data-current-label="{{ $selectedClass ? $displayClass($selectedClass, $periodIndex) : '' }}"
            autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false">
        <input type="hidden" name="class" value="{{ $selectedClass?->id }}">
        <div class="class-record-class-search-results" data-class-search-results role="listbox"
            data-empty="{{ __('No matching classes') }}" hidden></div>
    </label>
</form>
@if($selectedClass)
    <dialog class="class-teacher-actions" aria-labelledby="teacher-actions-title" data-teacher-actions>
        <div class="d-flex justify-content-between align-items-center gap-3">
            <h3 class="h5 mb-0" id="teacher-actions-title"></h3>
            <button type="button" class="btn-close" data-close-actions aria-label="{{ __('Close') }}"></button>
        </div>
        <p class="small mb-2" data-stop-scope>{{ __($filters['class_days'] === 'weekend' ? 'Weekend' : 'Weekday') }} · {{ $selectedClass->label }} · {{ $filters['academic_year'] }}</p>
        <button type="button" class="btn btn-primary w-100" data-swap-current>
            <i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>{{ __('Swap teacher') }} · <span data-action-session>{{ __($selectedClass->session) }}</span>
        </button>
        <hr>
        <form method="post" data-stop-sessions data-stop-label="{{ __('Stop teaching') }}" data-stop-confirm="{{ __('Stop teaching these lessons? The time slots will stay open.') }}">
            @csrf
            <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
            <input type="hidden" name="current_teacher">
            <input type="hidden" name="operation" value="stop_sessions">
            <input type="hidden" name="class_days" value="{{ $filters['class_days'] }}">
            <fieldset hidden>
                <legend class="fs-6">{{ __('Sessions to stop') }}</legend>
                <div class="d-flex gap-3 mb-2" data-stop-options></div>
            </fieldset>
            <button type="submit" class="btn btn-outline-danger w-100" data-single="{{ __('Stop teaching this subject') }}"
                data-one="{{ __('Stop one session') }}" data-both="{{ __('Stop both sessions') }}">{{ __('Stop teaching this subject') }}</button>
            <p class="small text-danger mb-0" role="alert"></p>
        </form>
    </dialog>
    <div hidden data-record-teacher-subjects="{{ $weeklySubjects->pluck('name')->concat($replacementOptions['recipients'] ?? [])->unique()->values()->toJson() }}"></div>
    <div class="class-record-cohort">
        @if($selectedClass->program === 'Khmer')
            <h3>{{ $displayClass($selectedClass, $periodIndex) }}</h3>
        @endif
        @php
            $cohortGrade = $selectedClass->timetableGrade();
        @endphp
        @if($selectedClass->program !== 'Japan' && (!$cohortGrade || !preg_match('/\bGrade\s+0*'.$cohortGrade.'\b/i', $selectedClass->name)))
            <span class="badge bg-primary-subtle text-primary-emphasis">{{ $cohortGrade ? __('Grade :grade', ['grade' => $cohortGrade]) : __('Grade not set') }}</span>
        @endif
        @if($periodIndex !== null && $classResetBatch)
            <small>{{ __('Weekly totals include all sessions. Teacher actions apply to the selected session.') }}</small>
        @endif
        @if($classResetBatch)
            <span class="class-record-homeroom">
                <i class="bi bi-person-badge" aria-hidden="true"></i>
                {{ __('Homeroom teacher') }} <strong>{{ __('Unassigned') }}</strong>
            </span>
        @endif
        @foreach($homeroomTeachers as $homeroomTeacher)
            @continue($headerTeachers->has($homeroomTeacher->id))
            <div class="class-record-homeroom">
                <i class="bi bi-person-badge" aria-hidden="true"></i>
                {{ __('Homeroom teacher') }}
                @if($selectedClass->classGroup->program === 'Khmer' && $selectedClass->classGroup->status === 'active')
                    <details class="timetable-calendar-actions class-record-homeroom-actions">
                        <summary><strong>{{ $homeroomTeacher->name }}</strong></summary>
                        <div class="timetable-calendar-action-panel">
                            <button type="button" class="btn btn-sm btn-outline-primary" data-homeroom-swap-options="{{ route('homeroom-teachers.class-swap-options', [$selectedClass->classGroup, $homeroomTeacher], false) }}">{{ __('Swap') }}</button>
                            <div data-homeroom-swap-content></div>
                            <p class="small text-danger mb-0" data-homeroom-swap-error role="alert"></p>
                        </div>
                    </details>
                @else
                    <strong>{{ $homeroomTeacher->name }}</strong>
                @endif
                @if($subjects = $homeroomSubjects->get($homeroomTeacher->id)?->join(', '))
                    <span>&middot; {{ $subjects }}</span>
                @endif
            </div>
        @endforeach
        @if(!$classResetBatch && $selectedClass->program === 'Khmer')
            <div class="class-record-cohort-actions">
                @if($scheduleCopyTargets->isNotEmpty())
                    <button type="button" class="btn btn-sm btn-outline-primary" data-open-schedule-copy aria-haspopup="dialog">
                        <i class="bi bi-copy" aria-hidden="true"></i> {{ __('Copy schedule') }}
                    </button>
                @endif
                <button type="button" class="class-record-bin" data-lesson-bin aria-label="{{ __('Drop a lesson here to remove it and reduce weekly scheduled hours.') }}"><i class="bi bi-trash3" aria-hidden="true"></i><span>{{ __('Bin') }}</span></button>
            </div>
        @endif
    </div>
    @if($scheduleCopyTargets->isNotEmpty())
        <dialog class="class-schedule-copy" aria-labelledby="schedule-copy-title" data-schedule-copy-dialog>
            <form method="post" action="{{ route('timetables.class-records.copy-schedule', [], false) }}" data-schedule-copy-form>
                @csrf
                <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
                <input type="hidden" name="class_days" value="{{ $filters['class_days'] }}">
                <input type="hidden" name="source_class_id" value="{{ $selectedClass->timetableOwnerId() }}">
                @if($scheduleCopyPeriodId)
                    <input type="hidden" name="period_id" value="{{ $scheduleCopyPeriodId }}">
                @endif
                <div class="d-flex justify-content-between align-items-center gap-3">
                    <h3 class="h5 mb-0" id="schedule-copy-title">{{ __('Copy schedule to classes') }}</h3>
                    <button type="button" class="btn-close" data-close-schedule-copy aria-label="{{ __('Close') }}"></button>
                </div>
                <p class="small text-secondary mt-2 mb-2">
                    {{ __('Copy :class to classes in the same program and session.', ['class' => $displayClass($selectedClass, $periodIndex)]) }}
                    {{ __('Their other sessions will stay unchanged.') }}
                </p>
                <p class="small text-danger mb-2">{{ __('This replaces the selected classes’ lessons and weekly subject hours for this session.') }}</p>
                <label class="class-schedule-copy-all">
                    <input type="checkbox" data-copy-all-classes>
                    <span>{{ __('Select all classes') }} ({{ $scheduleCopyTargets->count() }})</span>
                </label>
                <div class="class-schedule-copy-list">
                    @foreach($scheduleCopyTargets->groupBy(fn ($class) => $class->timetableGrade()) as $grade => $gradeClasses)
                        <fieldset>
                            <legend>{{ __('Grade :grade', ['grade' => $grade]) }}</legend>
                            @foreach($gradeClasses as $targetClass)
                                <label>
                                    <input type="checkbox" name="target_classes[]" value="{{ $targetClass->timetableOwnerId() }}" data-copy-class>
                                    <span>{{ $displayClass($targetClass, $periodIndex) }}</span>
                                </label>
                            @endforeach
                        </fieldset>
                    @endforeach
                </div>
                <p class="small text-danger mb-2" role="alert" data-schedule-copy-feedback></p>
                <div class="d-flex justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-secondary" data-close-schedule-copy>{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-primary" data-submit-schedule-copy>{{ __('Apply schedule') }}</button>
                </div>
            </form>
        </dialog>
    @endif
    @php
        $formatMinutes = fn ($minutes) => $minutes % 60
            ? ($minutes < 60 ? __(':minutes min', ['minutes' => $minutes]) : __(':hours h :minutes min', ['hours' => intdiv($minutes, 60), 'minutes' => $minutes % 60]))
            : __(':hours h', ['hours' => intdiv($minutes, 60)]);
        $formatProgress = fn ($minutes, $target) => $minutes % 60 || $target % 60
            ? $formatMinutes($minutes).' / '.$formatMinutes($target)
            : __(':scheduled/:target h', ['scheduled' => intdiv($minutes, 60), 'target' => intdiv($target, 60)]);
        $transferMinutes = \App\Services\ClassResetDraft::TRANSFER_MINUTES;
        $donors = $draftSlots->isEmpty() ? collect() : $weeklySubjects->filter(fn ($subject, $id) =>
            $subject['target'] >= $transferMinutes && (
                $subject['target'] - $subject['minutes'] >= $transferMinutes
                || ($subject['minutes'] <= $subject['target'] && $draftSlots->where('subject_id', $id)->contains('minutes', $transferMinutes))
            ));
        [$sessionStart, $sessionEnd] = $selectedClass->sessionHours();
        $clock = fn ($minute) => sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
        $minuteOf = \App\Services\TeacherManagementService::minute(...);
        if ($periodIndex !== null) {
            $period = $eveningRows[$periodIndex];
            $sessionStart = substr($period->starts_at, 0, 5);
            $sessionEnd = substr($period->ends_at, 0, 5);
            $draftSlots = $draftSlots->filter(fn ($slot) => $slot['from'] < $sessionEnd && $slot['to'] > $sessionStart);
            $binRecords = $binRecords->filter(fn ($lesson) => substr($lesson->starts_at, 0, 5) < $sessionEnd && substr($lesson->ends_at, 0, 5) > $sessionStart);
        }
        $boundaries = collect(range($minuteOf($sessionStart), $minuteOf($sessionEnd), 60))
            ->map($clock)->push($sessionEnd);
        $eveningSchedule = $selectedClass->session === 'Evening' && $selectedClass->program !== 'Khmer' && !$classResetBatch;
        $eveningPlacement = $eveningSchedule && $emptySlots->isNotEmpty();
        $placementSlots = $selectedClass->program === 'Khmer' ? $classVacancies : $emptySlots;
        $emptyMinutes = $emptySlots->sum(fn ($slot) => \App\Services\TeacherManagementService::duration($slot->starts_at, $slot->ends_at));
        foreach ($records->flatten(1)->concat($placementSlots) as $record) {
            $boundaries->push(substr($record->starts_at, 0, 5), substr($record->ends_at, 0, 5));
        }
        foreach ($binRecords as $binned) {
            $boundaries->push(substr($binned->starts_at, 0, 5), substr($binned->ends_at, 0, 5));
        }
        foreach ($draftSlots as $slot) {
            $boundaries->push($slot['from'], $slot['to']);
        }
        $boundaries = $boundaries->unique()->sort()->values();
        $columns = $boundaries->flip();
    @endphp
    @php
        $transferSlots = [];
        $removalChoices = !$classResetBatch && $selectedClass->program && $selectedClass->program !== 'Khmer'
            ? $weeklySubjects->where('target', '>', 0) : collect();
        $allocationLessons = !$classResetBatch && $selectedClass->program !== 'Khmer'
            && $filters['class_days'] === 'weekday'
            ? $records->flatten(1)->filter(fn ($lesson) => $lesson->subject && !$lesson->isRelaxation()
                && $lesson->academic_year === $filters['academic_year'] && $lesson->classroom_id)
                ->sortBy(fn ($lesson) => array_search($lesson->day, $days).' '.$lesson->starts_at)
            : collect();
        if (!$classResetBatch && $weeklySubjects->sum('target') <= 1200 && $weeklySubjects->sum('minutes') <= 1200) {
            foreach ($records->flatten(1) as $entry) {
                $source = $weeklySubjects->get($entry->subject_id);
                if (!$source || $entry->isRelaxation() || min($source['minutes'], $source['target']) < 120) continue;
                for ($m = $minuteOf($entry->starts_at); $m + 60 <= $minuteOf($entry->ends_at); $m += 60) {
                    $transferSlots[$entry->subject_id][$entry->id.'-'.$entry->subject_id.'-'.$clock($m)] =
                        __($entry->day).' '.$clock($m).'–'.$clock($m + 60);
                }
            }
        }
    @endphp
    @php($subjectHighlightEnabled = true)
    @php($visibleWeeklySubjectNames = $periodMinutes !== null
        ? $periodMinutes->keys()->map(fn ($subjectId) => $weeklySubjects->get($subjectId)['name'] ?? null)
        : $weeklySubjects->filter(fn ($subject) => $subject['minutes'] > 0)->pluck('name'))
    <section class="class-record-hours" aria-label="{{ __('Weekly hours by subject') }}"
        data-weekly-subjects="{{ $visibleWeeklySubjectNames->filter()->values()->toJson() }}"
        @if($eveningPlacement && !in_array($selectedClass->program, ['Japan', 'English'], true)) data-hour-drop="{{ $selectedClass->program }}" @endif>
        @if($selectedClass->program === 'Khmer')
        @if($periodMinutes !== null)
            @php($displayMinutes = $periodMinutes->sum())
            <strong>{{ __('Weekly hours') }} <span data-week-minutes="{{ $displayMinutes }}" @if($eveningSchedule) data-target="300" @endif>{{ $eveningSchedule ? $formatProgress($displayMinutes, 300) : $formatMinutes($displayMinutes) }}</span></strong>
            @php($subjectCount = $eveningSchedule ? $weeklySubjects->where('minutes', '>', 0)->count() : $periodMinutes->count())
        @else
            @php($weeklyCapacity = $selectedClass?->session === 'Evening' ? 300 : 1200)
            <strong>{{ $draftSlots->isEmpty() ? __('Weekly hours') : __('Draft weekly hours') }} <span data-week-minutes="{{ $weeklySubjects->sum('minutes') }}" data-target="{{ $weeklyCapacity }}">{{ $formatProgress($weeklySubjects->sum('minutes'), $weeklyCapacity) }}</span></strong>
            @php($subjectCount = $weeklySubjects->where('minutes', '>', 0)->pluck('name')->unique()->count())
        @endif
        <span>{{ trans_choice('{1} :count subject|[0,*] :count subjects', $subjectCount) }}</span>
        @endif
        @if($selectedClass->program !== 'Khmer')
            <strong>{{ $displayClass($selectedClass, $periodIndex) }}</strong>
            @php($classSubjects = $weeklySubjects->filter(fn ($subject) => $subject['minutes'] > 0)->sortBy('target'))
            @if($classSubjects->isNotEmpty())
                <div class="class-record-subjects" aria-label="{{ __('Subjects and weekly hours') }}">
                    @foreach($classSubjects as $subjectId => $subject)
                        <button type="button" class="class-record-subject-highlight" data-highlight-subject="{{ $subjectId }}" aria-pressed="false"
                            title="{{ $subject['name'] }} · {{ $formatProgress($subject['minutes'], $subject['target']) }}">
                            {{ $subject['name'] }} <strong>{{ $formatProgress($subject['minutes'], $subject['target']) }}</strong>
                        </button>
                    @endforeach
                </div>
            @endif
        @endif
        @if(!$classResetBatch && $selectedClass->program && $selectedClass->program !== 'Khmer')
            <div class="class-record-cohort-actions class-record-hours-actions">
                @if($scheduleCopyTargets->isNotEmpty())
                    <button type="button" class="btn btn-sm btn-outline-primary" data-open-schedule-copy aria-haspopup="dialog">
                        <i class="bi bi-copy" aria-hidden="true"></i> {{ __('Copy schedule') }}
                    </button>
                @endif
                <button type="button" class="class-record-bin" data-lesson-bin aria-label="{{ __('Drop a lesson here to remove it and reduce weekly scheduled hours.') }}"><i class="bi bi-trash3" aria-hidden="true"></i><span>{{ __('Bin') }}</span></button>
            </div>
        @endif
        @if($headerActions->isNotEmpty())
            <div class="class-record-lead class-record-hour-teacher d-flex flex-wrap gap-2">
                @foreach($headerActions as $action)
                    <span>
                        {{ $action['label'] }}
                        @if($action['teachers']->isEmpty())
                            <button type="button" class="btn btn-sm btn-outline-primary" data-find-session-teacher
                                data-lesson-ids="{{ $action['lesson_ids']->toJson() }}"
                                data-swap-days="{{ $filters['class_days'] }}" data-period="{{ $action['period'] }}"
                                data-all-label="{{ __('All subjects') }}" aria-controls="class-subject-teachers">
                                <i class="bi bi-person-plus" aria-hidden="true"></i> {{ __('Find teacher') }}
                            </button>
                            @if($weekendPicker)
                                {{-- Laravel renders the nested Blade view before this template runs. --}}
                                <template data-weekend-picker>{!! $weekendPicker !!}</template>
                            @endif
                        @elseif($action['teachers']->count() === 1)
                            <button type="button" class="weekly-teacher" data-swap-class="{{ $action['teachers']->keys()->first() }}"
                                data-swap-days="{{ $filters['class_days'] }}" data-all-label="{{ __('All subjects') }}" aria-haspopup="dialog"
                                data-period="{{ $action['period'] }}" data-session-label="{{ $action['label'] }}"
                                data-version="{{ $action['version'] }}" data-subject="{{ $action['subject'] }}"
                                data-highlight-teacher-subjects="{{ collect($teacherSubjectIdsById->get($action['teachers']->keys()->first(), [$action['subject']]))->values()->toJson() }}"
                                data-stop-url="{{ route('timetables.teacher-sessions.change-class', $action['subject'], false) }}"
                                title="{{ __('Swap or stop teaching') }}">{{ $action['teachers']->first() }}</button>
                        @else
                            <strong>{{ $action['teachers']->join(', ') }}</strong>
                        @endif
                    </span>
                @endforeach
            </div>
        @else
            <span>&middot; {{ trans_choice('{1} :count teacher|[0,*] :count teachers', $weeklyTeacherCount) }}</span>
        @endif
        @if($selectedClass->program === 'Khmer')
        @if($periodMinutes?->isNotEmpty() && !$eveningSchedule)
            @php($period = $evenings[$selectedClass->program][$periodIndex])
            @php($periodLessons = $allocationLessons->filter(fn ($lesson) => $minuteOf($lesson->starts_at) >= $minuteOf($period->starts_at) && $minuteOf($lesson->ends_at) <= $minuteOf($period->ends_at)))
            <ul>
                @foreach($periodMinutes->sort() as $id => $minutes)
                    <li>
                        @if($eveningSchedule && $periodMinutes->count() > 1 && $periodLessons->isNotEmpty())
                            @include('school.timetables._evening-transfer')
                        @else
                            {{ $weeklySubjects[$id]['name'] }} <strong>{{ $formatMinutes($minutes) }}</strong>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if($weeklySubjects->isEmpty())
            <p class="text-secondary mb-0">{{ __('No subject hours scheduled') }}</p>
        @else
            <ul>
                @foreach($weeklySubjects->sortBy('target') as $subjectId => $subject)
                    @continue($subject['minutes'] <= 0)
                    @php($subjectHours = $formatProgress($subject['minutes'], $subject['target']))
                    <li>
                        @php($availableDonors = $donors->except($subjectId))
                        @php($needsTransfer = $subject['minutes'] > 0)
                        @php($canRemove = $removalChoices->has($subjectId) && (!$needsTransfer || (!$eveningSchedule && $removalChoices->count() > 1)))
                        @php($canTake = (!$eveningSchedule || $needsTransfer) && $subject['target'] && array_diff(array_keys($transferSlots), [$subjectId]))
                        @if($eveningPlacement && !in_array($selectedClass->program, ['Chinese', 'Japan'], true))
                            <button type="button" class="btn btn-sm btn-primary" draggable="true" aria-pressed="false"
                                data-evening-subject="{{ $subjectId }}" @if($subjectHighlightEnabled) data-highlight-subject="{{ $subjectId }}" @endif
                                data-url="{{ route('timetables.class-records.fill', [], false) }}"
                                data-name="{{ $subject['name'] }}" data-minutes="{{ $subject['minutes'] }}" data-target="{{ $subject['target'] }}"
                                data-saving="{{ __('Saving…') }}"
                                title="{{ __('Drag to an empty day, or select this subject and then an empty day.') }}"
                                data-success="{{ __('Lesson scheduled.') }}">
                                {{ $subject['name'] }}
                                <strong>{{ $subjectHours }}</strong>
                            </button>
                            @if($canRemove && $selectedClass->program === 'Khmer')
                                <form class="d-inline" data-remove-class-subject action="{{ route('timetables.class-records.remove-subject', [], false) }}"
                                    data-subject="{{ $subjectId }}" data-minutes="{{ $subject['target'] }}"
                                    data-success="{{ __('Subject removed from this class.') }}">
                                    <button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Remove :subject', ['subject' => $subject['name']]) }}</button>
                                    <span class="text-danger" role="alert"></span>
                                </form>
                            @endif
                        @elseif($emptySlots->isNotEmpty() && $subject['canFill'] && !$canRemove && $selectedClass->program === 'Khmer')
                            <button type="button" class="class-record-subject-highlight" data-highlight-subject="{{ $subjectId }}" aria-pressed="false">{{ $subject['name'] }}</button>
                            <button type="button" class="btn btn-sm btn-primary" data-fill-stopped="{{ $subjectId }}"
                                data-url="{{ route('timetables.class-records.fill', [], false) }}"
                                data-slots="{{ $emptySlots->pluck('id')->toJson() }}"
                                data-success="{{ __('Empty periods filled.') }}"
                                title="{{ __('Fill all :count empty periods', ['count' => $emptySlots->count()]) }}@if($subject['minutes'] + $emptyMinutes > $subject['target']) · {{ __('New weekly target') }} {{ $formatMinutes($subject['minutes'] + $emptyMinutes) }}@endif">
                                {{ __('Fill') }} {{ $subject['name'] }}
                            </button>
                        @elseif($selectedClass->program === 'Khmer' && ($canTake || $canRemove))
                            <details class="class-record-hour-transfer" name="class-hour-choice">
                                <summary><button type="button" class="class-record-subject-highlight" data-highlight-subject="{{ $subjectId }}" aria-pressed="false">{{ $subject['name'] }}</button> <strong>{{ $subjectHours }}</strong>
                                    @include('school.timetables._weekly-teachers')
                                </summary>
                                @if($emptySlots->isNotEmpty() && $subject['canFill'])
                                    <button type="button" class="btn btn-sm btn-primary" data-fill-stopped="{{ $subjectId }}"
                                        data-url="{{ route('timetables.class-records.fill', [], false) }}"
                                        data-slots="{{ $emptySlots->pluck('id')->toJson() }}" data-success="{{ __('Empty periods filled.') }}">
                                        {{ __('Fill all :count empty periods', ['count' => $emptySlots->count()]) }}
                                    </button>
                                @elseif($canTake)
                                    <form method="post" action="{{ route('timetables.class-transfer', [], false) }}" data-class-transfer
                                        data-error="{{ __('Could not transfer the hour. Reload and try again.') }}"
                                        data-success="{{ __('Hour transferred. Check the new lesson for any unassigned teacher.') }}">
                                        @csrf
                                        <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
                                        <input type="hidden" name="class" value="{{ $selectedClass->id }}">
                                        <input type="hidden" name="subject" value="{{ $subjectId }}">
                                        <label>{{ __('Add more hours · take 1 hour from') }}
                                            <select class="form-select form-select-sm" name="slot" required>
                                                <option value="">{{ __('Choose subject, day and time') }}</option>
                                                @foreach($transferSlots as $id => $slots)
                                                    @continue($id == $subjectId)
                                                    @php($source = $weeklySubjects[$id])
                                                    <optgroup label="{{ $source['name'] }} · {{ $formatMinutes($source['target']) }} → {{ $formatMinutes($source['target'] - 60) }}">
                                                        @foreach($slots as $value => $label)
                                                            <option value="{{ $value }}">{{ $source['name'] }} · {{ $label }}</option>
                                                        @endforeach
                                                    </optgroup>
                                                @endforeach
                                            </select>
                                        </label>
                                        <button type="submit" class="btn btn-sm btn-primary">{{ __('Add 1 hour') }} · {{ $subject['name'] }} → {{ $formatMinutes($subject['target'] + 60) }}</button>
                                    </form>
                                @endif
                                @if($canRemove)
                                    <form data-remove-class-subject action="{{ route('timetables.class-records.remove-subject', [], false) }}"
                                        data-subject="{{ $subjectId }}" data-minutes="{{ $subject['target'] }}"
                                        data-unassigned="{{ __('Subject removed and hours transferred. Lessons needing a teacher: :count. Open Subject teachers to assign them.') }}"
                                        data-success="{{ $needsTransfer ? __('Subject removed and hours transferred.') : __('Subject removed from this class.') }}">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Remove this subject and leave its periods empty') }}</button>
                                        @if($needsTransfer)
                                            <small class="w-100">{{ __('Cancels this subject’s lessons and leaves those periods empty.') }}</small>
                                        @endif
                                        <span class="text-danger" role="alert"></span>
                                    </form>
                                @endif
                            </details>
                        @elseif($selectedClass->program === 'Khmer' && $availableDonors->isNotEmpty())
                            <details class="class-record-hour-transfer" data-transfer-subject="{{ $subjectId }}">
                                <summary><button type="button" class="class-record-subject-highlight" data-highlight-subject="{{ $subjectId }}" aria-pressed="false">{{ $subject['name'] }}</button> <strong>{{ $subjectHours }}</strong>
                                    @include('school.timetables._weekly-teachers')
                                </summary>
                                <form data-draft-transfer action="{{ route('timetables.reset-class.transfer', $classResetBatch, false) }}">
                                    <label>{{ __('Take 1 hour from') }}
                                        <select class="form-select" name="donor" required>
                                            <option value="">{{ __('Choose subject') }}</option>
                                            @foreach($availableDonors as $donorId => $donor)
                                                <option value="{{ $donorId }}">{{ $donor['name'] }} · {{ $formatMinutes($donor['target']) }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('Add 1 hour') }}</button>
                                </form>
                            </details>
                        @else
                            @if($subjectHighlightEnabled)
                                <button type="button" class="class-record-subject-highlight" data-highlight-subject="{{ $subjectId }}" aria-pressed="false">{{ $subject['name'] }}</button>
                            @else
                                {{ $subject['name'] }}
                            @endif
                            <strong>{{ $subjectHours }}</strong>
                            @include('school.timetables._weekly-teachers')
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if($eveningPlacement && $selectedClass->program !== 'Japan')
            @php($freeHours = max(0, intdiv($emptyMinutes - max(0, $weeklySubjects->sum('target') - $weeklySubjects->sum('minutes')), 60)))
            <form hidden class="catalog-hour-form" data-evening-hours action="{{ route('timetables.class-records.catalog', [], false) }}"
                data-success="{{ __('Weekly hours added. Drag the subject to an empty day.') }}"
                data-full="{{ __('No unallocated hours remain. Drag a subject from Weekly hours to an empty day.') }}">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <strong data-recipient></strong>
                    <label>{{ __('Hours to assign') }}
                        <input type="number" class="form-control form-control-sm d-inline-block" style="width: 5rem" name="hours" min="1" max="{{ $freeHours }}" value="1" required>
                    </label>
                    <small>{{ __('Available') }} {{ $freeHours }} h</small>
                    <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" data-cancel-hours>{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-sm btn-primary">{{ __('Apply hours') }}</button>
                </div>
                <div role="alert" class="text-danger"></div>
            </form>
        @endif
        @if($allocationLessons->isNotEmpty() && !in_array($selectedClass->program, ['Japan', 'English', 'Chinese'], true))
            <form hidden class="catalog-hour-form" data-allocate-hours action="{{ route('timetables.class-records.allocate', [], false) }}"
                data-excess="{{ $eveningSchedule ? 0 : max(0, $weeklySubjects->sum('target') - 1200) }}"
                data-unfilled="{{ $weeklySubjects->mapWithKeys(fn ($item) => [$item['name'] => $item['target'] - $item['minutes']])->toJson() }}"
                data-success="{{ __('Weekly hours updated.') }}" data-limit="{{ __('Choose a subject with unscheduled hours to bring the plan back to 20 hours.') }}">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <strong data-recipient></strong>
                    <label>{{ __('Hours to assign') }}
                        <input type="number" name="hours" min="1" max="20" step="1" value="1" required
                            class="form-control form-control-sm d-inline-block" style="width: 5rem">
                        <small>{{ __('Available') }} <span data-available-hours></span> h</small>
                    </label>
                    <span class="ms-auto">{{ __('Weekly total') }} <strong>{{ ($periodMinutes?->sum() ?? min(1200, $weeklySubjects->sum('target'))) / 60 }} h</strong></span>
                </div>
                <fieldset>
                    <legend class="fs-6 mb-1">{{ __('Choose lessons to replace') }}</legend>
                    <div class="catalog-hour-choices">
                        @foreach($allocationLessons as $lesson)
                            <label>
                                <input type="checkbox" value="{{ $lesson->id }}" data-name="{{ $lesson->subject->name }}"
                                    data-version="{{ app(\App\Services\LessonManagementService::class)->version($lesson) }}"
                                    data-duration="{{ $minuteOf($lesson->ends_at) - $minuteOf($lesson->starts_at) }}">
                                <span>{{ __($lesson->day) }} {{ substr($lesson->starts_at, 0, 5) }}–{{ substr($lesson->ends_at, 0, 5) }} · {{ $lesson->subject->name }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="d-flex align-items-center gap-2">
                    <span data-chosen aria-live="polite"></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" data-cancel-hours>{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-sm btn-primary" disabled>{{ __('Apply hours') }}</button>
                </div>
                <div role="alert" class="text-danger"></div>
            </form>
        @endif
        @endif
    </section>
    <div class="class-record-week" style="--class-record-days: {{ count($days) }}"
        @if($draftSlots->isNotEmpty()) data-draft-url="{{ route('timetables.reset-class.draft', $classResetBatch, false) }}" @endif>
        <strong class="class-record-week-heading" style="grid-area: 1 / 1">{{ __('Time') }}</strong>
        @foreach($boundaries->slice(0, -1) as $index => $from)
            @php($number = $eveningRows->search(fn ($row) => substr($row->starts_at, 0, 5) <= $from && substr($row->ends_at, 0, 5) > $from))
            <strong class="class-record-week-time" style="grid-area: {{ $index + 2 }} / 1">@if($number !== false)<small>{{ __('Evening '.($number + 1)) }}</small>@endif{{ $from }}–{{ $boundaries[$index + 1] }}</strong>
        @endforeach
        @foreach($days as $index => $day)
            @php($dayRecords = $records->get($day, collect()))
            @php($dayColumn = $index + 2)
            <section class="class-record-day" aria-labelledby="class-record-{{ $day }}">
                <h4 id="class-record-{{ $day }}" class="class-record-week-heading" style="grid-area: 1 / {{ $dayColumn }}">{{ __($day) }}</h4>
                @foreach($placementSlots->where('day', $day)->reject(fn ($vacancy) => $binRecords->contains(fn ($binned) => $binned->day === $day && substr($binned->starts_at, 0, 5) === substr($vacancy->starts_at, 0, 5) && substr($binned->ends_at, 0, 5) === substr($vacancy->ends_at, 0, 5))) as $vacancy)
                    @if($eveningPlacement)
                        <button type="button" class="class-record-vacancy" data-evening-slot="{{ $vacancy->id }}" data-catalog-slot="{{ $vacancy->id }}" data-swap-vacancy="{{ $vacancy->id }}" data-day="{{ $day }}" data-subject-swap="{{ route('timetables.class-records.swap', [], false) }}"
                            data-duration="{{ $minuteOf($vacancy->ends_at) - $minuteOf($vacancy->starts_at) }}" data-room="{{ $vacancy->room }}"
                            aria-label="{{ __($day) }} {{ substr($vacancy->starts_at, 0, 5) }} · {{ __('No subject') }}"
                            style="grid-area: {{ $columns[substr($vacancy->starts_at, 0, 5)] + 2 }} / {{ $dayColumn }} / {{ $columns[substr($vacancy->ends_at, 0, 5)] + 2 }}">
                            {{ __('No subject') }}
                        </button>
                    @else
                    <div class="class-record-vacancy" data-catalog-slot="{{ $vacancy->id }}" data-swap-vacancy="{{ $vacancy->id }}" data-day="{{ $day }}" data-subject-swap="{{ route('timetables.class-records.swap', [], false) }}"
                        data-duration="{{ $minuteOf($vacancy->ends_at) - $minuteOf($vacancy->starts_at) }}" data-room="{{ $vacancy->room }}"
                        aria-label="{{ __($day) }} {{ substr($vacancy->starts_at, 0, 5) }} · {{ __('No subject') }}"
                        style="grid-area: {{ $columns[substr($vacancy->starts_at, 0, 5)] + 2 }} / {{ $dayColumn }} / {{ $columns[substr($vacancy->ends_at, 0, 5)] + 2 }}">
                        {{ __('No subject') }}
                    </div>
                    @endif
                @endforeach
                @foreach($binRecords->where('day', $day) as $binned)
                    <div class="class-record-vacancy" data-binned-vacancy="{{ $binned->id }}"
                        data-catalog-slot="{{ $binned->id }}"
                        @if(!$classResetBatch && $selectedClass->program && $selectedClass->program !== 'Khmer')
                            data-swap-vacancy="{{ $binned->id }}" data-day="{{ $day }}" data-subject-swap="{{ route('timetables.class-records.swap', [], false) }}"
                        @endif
                        data-duration="{{ $minuteOf($binned->ends_at) - $minuteOf($binned->starts_at) }}" data-room="{{ $binned->room }}"
                        style="grid-area: {{ $columns[substr($binned->starts_at, 0, 5)] + 2 }} / {{ $dayColumn }} / {{ $columns[substr($binned->ends_at, 0, 5)] + 2 }}">
                        {{ __('No subject') }}
                    </div>
                @endforeach
                    @foreach($draftSlots->where('day', $day) as $slot)
                        @php($choice = $weeklySubjects->get($slot['subject_id']))
                        <div class="class-record-draft-slot" style="grid-area: {{ $columns[$slot['from']] + 2 }} / {{ $dayColumn }} / {{ $columns[$slot['to']] + 2 }}"
                            data-draft-slot="{{ $slot['key'] }}" data-draft-subject-id="{{ $slot['subject_id'] }}" data-teacher-subject="{{ $choice['name'] ?? '' }}" data-teachers-url="{{ route('timetables.reset-class.teachers', ['batch' => $classResetBatch, 'slot' => $slot['key']], false) }}">
                        <details>
                            <summary>
                                <time>{{ $slot['from'] }}–{{ $slot['to'] }}</time>
                            </summary>
                            <select class="form-select" data-draft-subject aria-label="{{ __('Subject for :day :time', ['day' => __($day), 'time' => $slot['from']]) }}">
                                <option value="">{{ $choice ? __('Clear subject') : __('Choose subject') }}</option>
                                @foreach($weeklySubjects as $subjectId => $subject)
                                    @continue($subjectId !== $slot['subject_id'] && $subject['target'] - $subject['minutes'] < $slot['minutes'])
                                    <option value="{{ $subjectId }}" @selected($subjectId === $slot['subject_id'])>{{ $subject['name'] }} · {{ $formatProgress($subject['minutes'], $subject['target']) }}</option>
                                @endforeach
                            </select>
                        </details>
                        @if($choice)
                            <button type="button" class="class-draft-teacher-trigger" data-pick-draft-teacher aria-haspopup="dialog">
                                <strong>{{ $choice['name'] }} · {{ $formatProgress($choice['minutes'], $choice['target']) }}</strong>
                                <span>{{ $draftTeacherNames->get($slot['teacher_id']) ?? __('Choose teacher') }}</span>
                            </button>
                        @endif
                        </div>
                    @endforeach
                    @foreach($boundaries->slice(0, -1) as $slotIndex => $slotFrom)
                        @php($slotTo = $boundaries[$slotIndex + 1])
                        @php($slotHasLesson = $dayRecords->contains(fn ($entry) => substr($entry->starts_at, 0, 5) < $slotTo && substr($entry->ends_at, 0, 5) > $slotFrom))
                        @php($slotHasVacancy = $placementSlots->where('day', $day)->contains(fn ($entry) => substr($entry->starts_at, 0, 5) < $slotTo && substr($entry->ends_at, 0, 5) > $slotFrom))
                        @php($slotWasBinned = $binRecords->where('day', $day)->contains(fn ($entry) => substr($entry->starts_at, 0, 5) < $slotTo && substr($entry->ends_at, 0, 5) > $slotFrom))
                        @php($slotIsDraft = $draftSlots->where('day', $day)->contains(fn ($entry) => $entry['from'] < $slotTo && $entry['to'] > $slotFrom))
                        @if(!$slotHasLesson && !$slotHasVacancy && !$slotWasBinned && !$slotIsDraft)
                            <div class="class-record-vacancy" @if(!$classResetBatch && $selectedClass->program)
                                data-catalog-new-slot data-day="{{ $day }}" data-starts-at="{{ $slotFrom }}" data-ends-at="{{ $slotTo }}"
                                data-catalog-url="{{ route('timetables.class-records.catalog', [], false) }}" @endif
                                style="grid-area: {{ $slotIndex + 2 }} / {{ $dayColumn }} / {{ $slotIndex + 3 }}">{{ __('No subject') }}</div>
                        @endif
                    @endforeach
                    @foreach($dayRecords as $record)
                        @php($duration = \App\Services\TeacherManagementService::duration($record->starts_at, $record->ends_at))
                        @php($twoHour = ! $record->isRelaxation() && $duration === 120)
                        <article @class(['class-record-lesson', 'class-record-lesson-two-hour' => $twoHour]) style="grid-area: {{ $columns[substr($record->starts_at, 0, 5)] + 2 }} / {{ $dayColumn }} / {{ $columns[substr($record->ends_at, 0, 5)] + 2 }}"
                            @if(!$classResetBatch && $selectedClass->program && $record->subject && !$record->isRelaxation())
                                draggable="true" data-bin-url="{{ route('timetables.class-records.bin', [], false) }}"
                                @if($selectedClass->program !== 'Khmer') data-subject-swap="{{ route('timetables.class-records.swap', [], false) }}" @endif
                                data-day="{{ $day }}" data-duration="{{ $duration }}" data-success="{{ __('Subjects swapped.') }}"
                                data-saving="{{ __('Saving…') }}" title="{{ __('Drag this subject to the Bin to open this time slot.') }}"
                            @endif
                            data-room="{{ $record->classroom?->room_number ?: $record->room }}"
                            data-record-lesson-id="{{ $record->id }}" data-assignment-teacher="{{ $record->teacher_id }}" data-assignment-subject="{{ $record->subject_id }}">
                            <div class="class-record-lesson-details">
                                @php($subject = $record->isRelaxation() ? __('Relaxation Period') : ($record->subject?->name ?? __('Missing subject')))
                                @php($unassigned = ! $record->isRelaxation() && $record->subject && ! $record->teacher)
                                <div class="class-record-lesson-heading">
                                    @if(! $record->isRelaxation() && $record->subject)
                                        <button type="button" class="class-record-lesson-subject" data-record-lesson-subject="{{ $subject }}"
                                            data-highlight-subject="{{ $record->subject_id }}" aria-pressed="false"
                                            @if($unassigned) data-open-unassigned-subject="{{ $record->id }}" aria-controls="class-subject-teachers" @endif>{{ $subject }}</button>
                                    @else
                                        <strong>{{ $subject }}</strong>
                                    @endif
                                    @if(!$record->isRelaxation() && $periodMinutes?->has($record->subject_id))
                                        <span class="class-record-lesson-hours" title="{{ __('Weekly hours in this session') }}">{{ $formatMinutes($periodMinutes[$record->subject_id]) }}</span>
                                    @elseif(! $record->isRelaxation() && ($hours = $weeklySubjects->get($record->subject_id)))
                                        <span class="class-record-lesson-hours" title="{{ __('Scheduled / target weekly hours') }}">{{ $formatProgress($hours['minutes'], $hours['target']) }}</span>
                                    @endif
                                </div>
                                @php($lessonDetails = collect([
                                    $record->teacher ? ($headerTeachers->has($record->teacher_id) ? null : $record->teacher->name) : ($record->isRelaxation() ? null : __('Unassigned')),
                                    $record->classroom?->room_number ?: $record->room,
                                ])->filter()->join(' · '))
                                <small class="text-secondary">
                                    @if($record->teacher && $record->subject_id)
                                        @php($lessonTeacherSubjectIds = $teacherSubjectIdsById->get($record->teacher_id, [(string) $record->subject_id]))
                                        <button type="button" class="class-record-subject-highlight"
                                            data-highlight-teacher-subjects="{{ collect($lessonTeacherSubjectIds)->values()->toJson() }}"
                                            aria-pressed="false">{{ $record->teacher->name }}</button>
                                        @if($record->classroom?->room_number || $record->room)
                                            &middot; {{ $record->classroom?->room_number ?: $record->room }}
                                        @endif
                                    @elseif($unassigned)
                                        <button type="button" class="class-record-lesson-subject" data-record-lesson-subject="{{ $subject }}"
                                            data-open-unassigned-subject="{{ $record->id }}" aria-controls="class-subject-teachers">{{ $lessonDetails }}</button>
                                    @else
                                        {{ $lessonDetails }}
                                    @endif
                                </small>
                                @if($replacementOptions && $replacementOptions['donors']->contains($record->subject_id)
                                    && $duration >= 60)
                                    <form method="post" action="{{ route('timetables.schedule-settings.follow', [], false) }}"
                                        class="d-flex flex-wrap align-items-center gap-1 mt-1" data-follow-form
                                        data-error="{{ __('Could not replace this lesson. Try again.') }}"
                                        data-success="{{ __('The selected lesson was replaced.') }}">
                                        @csrf
                                        <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
                                        <input type="hidden" name="group" value="{{ $replacementOptions['group'] }}">
                                        <input type="hidden" name="section" value="{{ $selectedClass->section ?: '*' }}">
                                        <input type="hidden" name="lesson" value="{{ $record->id }}">
                                        @php($start = \App\Services\TeacherManagementService::minute($record->starts_at))
                                        @php($lastStart = \App\Services\TeacherManagementService::minute($record->ends_at) - 60)
                                        @if($lastStart > $start)
                                            <select name="starts_at" class="form-select form-select-sm w-auto" aria-label="{{ __('Hour to replace') }}" required>
                                                <option value="">{{ __('Choose hour') }}</option>
                                                @for($minute = $start; $minute <= $lastStart; $minute += 60)
                                                    @php($from = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60))
                                                    @php($to = sprintf('%02d:%02d', intdiv($minute + 60, 60), $minute % 60))
                                                    <option value="{{ $from }}">{{ $from }}–{{ $to }}</option>
                                                @endfor
                                            </select>
                                        @else
                                            <input type="hidden" name="starts_at" value="{{ substr($record->starts_at, 0, 5) }}">
                                        @endif
                                        @if($replacementOptions['recipients']->count() === 1)
                                            <input type="hidden" name="recipient" value="{{ $replacementOptions['recipients']->first() }}">
                                            <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('Replace with :subject', ['subject' => $replacementOptions['recipients']->first()]) }}</button>
                                        @else
                                            <select name="recipient" class="form-select form-select-sm w-auto" aria-label="{{ __('Replacement subject') }}" required>
                                                @foreach($replacementOptions['recipients'] as $recipient)
                                                    <option value="{{ $recipient }}">{{ $recipient }}</option>
                                                @endforeach
                                            </select>
                                            <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('Replace') }}</button>
                                        @endif
                                    </form>
                                @endif
                                <button type="button" class="class-record-bin-lesson" data-bin-lesson="{{ $record->id }}" aria-label="{{ __('Remove this lesson and leave the time empty') }}" title="{{ __('Remove this lesson') }}"><i class="bi bi-trash3" aria-hidden="true"></i></button>
                            </div>
                            @if($twoHour)
                                <div class="class-record-lesson-details class-record-lesson-continuation">
                                    @if($record->subject)
                                        <button type="button" class="class-record-lesson-subject" data-record-lesson-subject="{{ $subject }}"
                                            @if($unassigned) data-open-unassigned-subject="{{ $record->id }}" aria-controls="class-subject-teachers" @endif>{{ $subject }}</button>
                                    @else
                                        <strong>{{ $subject }}</strong>
                                    @endif
                                    <small class="text-secondary">{{ $lessonDetails }}</small>
                                </div>
                            @endif
                        </article>
                    @endforeach
            </section>
        @endforeach
    </div>
@else
    <p class="text-secondary mb-0">{{ __('No classes match these filters.') }}</p>
@endif
