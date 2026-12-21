<form @class(['class-record-filters', 'class-record-filters-with-stream' => $showStream]) @if($classResetBatch) data-restore-batch="{{ $classResetBatch }}" @endif
    data-class-program="{{ $selectedClass?->program }}" data-class-days="{{ $filters['class_days'] }}"
    data-class-session="{{ $selectedClass?->session }}"
    @if($undoStep !== null) data-can-restore-follow="{{ $undoStep }}" data-undo-remaining="{{ $undoRemainingMs }}" data-undo-deadline="{{ $undoDeadline }}" @endif>
    <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
    <label>{{ __('Week') }}
        <select name="class_days" class="form-select">
            <option value="weekday" @selected(($filters['class_days'] ?? '') === 'weekday')>{{ __('Weekday') }}</option>
            <option value="weekend" @selected(($filters['class_days'] ?? '') === 'weekend')>{{ __('Weekend') }}</option>
        </select>
    </label>
    @foreach([
        'program' => [__('Program'), __('No programs'), $weekPrograms],
        'grade' => [__('Grade'), __('All grades'), $classes->pluck('classGroup.grade')->filter()->unique()->sort(SORT_NATURAL)],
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
        $displayClass = function ($class) use ($periodsFor, $periodIndex) {
            $rows = $periodsFor($class);
            if ($rows->isEmpty()) return $class->label;
            $numbers = $periodIndex === null ? $rows->keys()->map(fn ($i) => $i + 1)->join(' & ') : $periodIndex + 1;
            return preg_replace('/\bEvening\b(?= ? |$)/u', 'Evening '.$numbers, $class->label);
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
    <label>{{ __('Class and cohort') }}
        <select name="class" class="form-select" @disabled($matching->isEmpty())>
            @forelse($matching as $class)
                <option value="{{ $class->id }}" @selected($selectedClass->is($class))>{{ $displayClass($class) }}</option>
            @empty
                <option value="">{{ __('No matching classes') }}</option>
            @endforelse
        </select>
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
        <h3>{{ $displayClass($selectedClass) }}</h3>
        @if($periodIndex !== null)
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
        @if($followOptions->isNotEmpty())
            <details class="timetable-calendar-actions ms-auto" data-follow-hours>
                <summary>{{ __('Follow') }} <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                <div class="timetable-calendar-action-panel">
                    <form data-follow-picker>
                        <label class="form-label w-100">{{ __('Saved grade hours') }}
                            <select class="form-select" name="group" required>
                                @foreach($followOptions as $option)
                                    <option value="{{ $option['group'] }}" data-sections="{{ $option['sections']->toJson() }}">{{ __($option['label']) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="form-label w-100">{{ __('Apply to') }}
                            <select class="form-select" name="section" required
                                data-placeholder="{{ __('Choose a class') }}" data-all="{{ __('All classes in this grade or stream') }}"></select>
                        </label>
                        <button type="submit" class="btn btn-sm btn-primary" hidden>{{ __('Choose lesson') }}</button>
                    </form>
                </div>
            </details>
        @endif
    </div>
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
        }
        $boundaries = collect(range($minuteOf($sessionStart), $minuteOf($sessionEnd), 60))
            ->map($clock)->push($sessionEnd);
        foreach ($records->flatten(1) as $record) {
            $boundaries->push(substr($record->starts_at, 0, 5), substr($record->ends_at, 0, 5));
        }
        foreach ($draftSlots as $slot) {
            $boundaries->push($slot['from'], $slot['to']);
        }
        $boundaries = $boundaries->unique()->sort()->values();
        $columns = $boundaries->flip();
    @endphp
    @php
        $transferSlots = [];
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
    <section class="class-record-hours" aria-label="{{ __('Weekly hours by subject') }}">
        <strong>{{ $draftSlots->isEmpty() ? __('Weekly hours') : __('Draft weekly hours') }} <span>{{ $formatProgress($weeklySubjects->sum('minutes'), $weeklySubjects->sum('target')) }}</span></strong>
        @php($subjectCount = $weeklySubjects->pluck('name')->unique()->count())
        <span>{{ trans_choice('{1} :count subject|[0,*] :count subjects', $subjectCount) }}</span>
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
        @if($weeklySubjects->isEmpty())
            <p class="text-secondary mb-0">{{ __('No subject hours scheduled') }}</p>
        @else
            <ul>
                @foreach($weeklySubjects->sortBy('target') as $subjectId => $subject)
                    <li>
                        @php($availableDonors = $donors->except($subjectId))
                        @if($subject['target'] && array_diff(array_keys($transferSlots), [$subjectId]))
                            <details class="class-record-hour-transfer" name="class-hour-choice">
                                <summary>{{ $subject['name'] }} <strong>{{ $formatProgress($subject['minutes'], $subject['target']) }}</strong>
                                    @include('school.timetables._weekly-teachers')
                                </summary>
                                <form method="post" action="{{ route('timetables.class-transfer', [], false) }}" data-class-transfer
                                    data-error="{{ __('Could not transfer the hour. Reload and try again.') }}"
                                    data-success="{{ __('Hour transferred. Check the new lesson for any unassigned teacher.') }}">
                                    @csrf
                                    <input type="hidden" name="academic_year" value="{{ $filters['academic_year'] }}">
                                    <input type="hidden" name="class" value="{{ $selectedClass->id }}">
                                    <input type="hidden" name="subject" value="{{ $subjectId }}">
                                    <label>{{ __('Take 1 hour from') }}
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
                            </details>
                        @elseif($availableDonors->isNotEmpty())
                            <details class="class-record-hour-transfer" data-transfer-subject="{{ $subjectId }}">
                                <summary>{{ $subject['name'] }} <strong>{{ $formatProgress($subject['minutes'], $subject['target']) }}</strong>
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
                            {{ $subject['name'] }} <strong>{{ $formatProgress($subject['minutes'], $subject['target']) }}</strong>
                            @include('school.timetables._weekly-teachers')
                        @endif
                    </li>
                @endforeach
            </ul>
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
                    @foreach($dayRecords as $record)
                        @php($duration = \App\Services\TeacherManagementService::duration($record->starts_at, $record->ends_at))
                        @php($twoHour = ! $record->isRelaxation() && $duration === 120)
                        <article @class(['class-record-lesson', 'class-record-lesson-two-hour' => $twoHour]) style="grid-area: {{ $columns[substr($record->starts_at, 0, 5)] + 2 }} / {{ $dayColumn }} / {{ $columns[substr($record->ends_at, 0, 5)] + 2 }}"
                            data-record-lesson-id="{{ $record->id }}" data-assignment-teacher="{{ $record->teacher_id }}" data-assignment-subject="{{ $record->subject_id }}">
                            <div class="class-record-lesson-details">
                                @php($subject = $record->isRelaxation() ? __('Relaxation Period') : ($record->subject?->name ?? __('Missing subject')))
                                @php($unassigned = ! $record->isRelaxation() && $record->subject && ! $record->teacher)
                                <div class="class-record-lesson-heading">
                                    @if(! $record->isRelaxation() && $record->subject)
                                        <button type="button" class="class-record-lesson-subject" data-record-lesson-subject="{{ $subject }}"
                                            @if($unassigned) data-open-unassigned-subject="{{ $record->id }}" aria-controls="class-subject-teachers" @endif>{{ $subject }}</button>
                                    @else
                                        <strong>{{ $subject }}</strong>
                                    @endif
                                    @if(! $record->isRelaxation() && ($hours = $weeklySubjects->get($record->subject_id)))
                                        <span class="class-record-lesson-hours" title="{{ __('Scheduled / target weekly hours') }}">{{ $formatProgress($hours['minutes'], $hours['target']) }}</span>
                                    @endif
                                </div>
                                @php($lessonDetails = collect([
                                    $record->teacher ? ($headerTeachers->has($record->teacher_id) ? null : $record->teacher->name) : ($record->isRelaxation() ? null : __('Unassigned')),
                                    $record->classroom?->room_number ?: $record->room,
                                ])->filter()->join(' · '))
                                <small class="text-secondary">
                                    @if($unassigned)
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
