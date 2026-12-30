@php
    $chosenSlot = $wholeClass && request()->filled('period_id')
        ? collect($slots)->search(fn ($choices) => collect($choices)->contains('period', request()->integer('period_id')))
        : null;
    $splitPrograms = array_keys($slots['evening_2'] ?? []);
    $findingWeekendTeacher = $weekend && $wholeClass && $swapSlots->isNotEmpty() && !$swapSlots->first()->teacher_id;
    $sessionLabel = fn ($slot) => __(str_starts_with($slot, 'evening_') ? 'Evening '.substr($slot, 8) : $slot);
@endphp
@foreach($classAssignments as $group)
    @php $first = $group['slots']->first(); @endphp
    <div class="border rounded-3 p-2 mb-2">
        <div class="small text-secondary">{{ $first->schoolClass->label }} · {{ $wholeClass ? __('All subjects') : $first->subject->name }} @if($chosenSlot) &middot; {{ $sessionLabel($chosenSlot) }} @endif</div>
        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
            <strong>{{ $first->teacher?->name ?? __('Unassigned') }}</strong>
            @if($first->teacher_id && $swapSlots->isEmpty())
                @include('school.timetables._change-class-teacher', ['replacement' => null])
            @endif
        </div>
        <details class="small">
            <summary>{{ __('Schedule times') }}</summary>
            <div>{{ $group['slots']->map(fn ($slot) => __($slot->day).' '.substr($slot->starts_at, 0, 5).'–'.substr($slot->ends_at, 0, 5))->join(' · ') }}</div>
        </details>
    </div>
@endforeach
@if($assignmentLesson)
    <p class="small mb-2">
        <strong>{{ $assignmentLesson->subject->name }}</strong>
        &middot; {{ $assignmentLesson->schoolClass->label }}
        &middot; {{ __($assignmentLesson->day) }}
        &middot; {{ substr($assignmentLesson->starts_at, 0, 5) }}–{{ substr($assignmentLesson->ends_at, 0, 5) }}
    </p>
@endif
@if($showDays)
    <p class="teacher-days-note small fw-semibold mb-2" role="status">
        <i class="bi bi-calendar-week me-1" aria-hidden="true"></i>
        {{ $weekend ? __('Editing weekend sessions (Saturday and Sunday)') : __('Editing weekday sessions (Monday to Friday)') }}
        @if($weekend)
            <button type="button" class="btn btn-sm btn-outline-primary ms-2" data-add-weekend="{{ $addWeekend ? 0 : 1 }}">
                {{ $addWeekend ? __('Back to weekend teachers') : __('Add weekend teacher') }}
            </button>
        @endif
    </p>
    <div class="btn-group w-100 mb-3" role="group" aria-label="{{ __('Class days') }}">
        @foreach(['weekday' => 'Weekday', 'weekend' => 'Weekend'] as $value => $label)
            <button type="button" data-teacher-days="{{ $value }}" aria-pressed="{{ $weekend === ($value === 'weekend') ? 'true' : 'false' }}"
                @class(['btn btn-outline-primary', 'active' => $weekend === ($value === 'weekend')])>
                @if($weekend === ($value === 'weekend'))<i class="bi bi-check-lg" aria-hidden="true"></i>@endif
                {{ __($label) }}
            </button>
        @endforeach
    </div>
@endif
<div data-program-subjects="{{ json_encode($programSubjects) }}" hidden></div>
<div class="row g-2 mb-3">
    <label class="col-md">{{ __('Search teacher') }}<input type="search" class="form-control" data-edit-teacher-search></label>
    <label class="col-md">{{ __('Program') }}
        <select class="form-select" data-edit-teacher-program @disabled($swapSlots->isNotEmpty())>
            <option value="">{{ $swapSlots->isNotEmpty() ? __($swapSlots->first()->schoolClass->program) : __('All programs') }}</option>
            @foreach($programs as $program)<option value="{{ $program }}">{{ __($program) }}</option>@endforeach
        </select>
    </label>
    <label class="col-md">{{ __('Session') }}
        <select class="form-select" data-edit-teacher-session data-split-programs="{{ json_encode($splitPrograms) }}" @disabled($swapSlots->isNotEmpty())>
            <option value="">{{ __('All sessions') }}</option>
            @foreach($splitPrograms && $swapSlots->isEmpty() ? ['Morning', 'Afternoon', 'Evening', 'Evening 1', 'Evening 2'] : ['Morning', 'Afternoon', 'Evening'] as $session)<option value="{{ $session }}" @selected($swapSlots->isNotEmpty() && $session === $classSession)>{{ $swapSlots->isNotEmpty() && $session === 'Evening' && in_array($swapSlots->first()->schoolClass->program, $splitPrograms) ? ($chosenSlot ? $sessionLabel($chosenSlot) : __('Evening 1 & 2')) : __($session) }}</option>@endforeach
        </select>
    </label>
</div>
@if($findingWeekendTeacher)
    <p class="small mb-2" role="status">
        <span data-scheduled-match-count hidden>{{ __('Search results') }} <strong></strong> · </span>
        {{ __('Available for all weekend lessons') }}
        <strong data-available-teacher-count>{{ $teachers->count() }}</strong>
    </p>
@endif
<p data-edit-teacher-empty role="status" hidden>{{ $wholeClass && !$swapSlots->first()?->teacher_id ? __('No matching teachers are available for every lesson in this session.') : __('No teachers match your filters.') }}</p>
<ul class="list-group">
    @foreach($scheduledMatches as $teacher)
        @php
            $teacherLessons = $scheduledSessions->get($teacher->id);
            $program = $swapSlots->first()->schoolClass->program;
            $matchingLessons = $teacherLessons->where('session', $classSession)->where('program', $program);
        @endphp
        <li class="list-group-item py-3" data-scheduled-match="{{ $teacher->id }}" data-name="{{ $teacher->name }}">
            <div class="d-flex align-items-center gap-2">
                @include('school.partials.avatar', ['person' => $teacher, 'size' => 40, 'teacherIcon' => true])
                <div>
                    <strong>{{ $teacher->name }}</strong>
                    <div>{{ __($classSession) }} · {{ __($program) }}</div>
                </div>
            </div>
            <p class="small my-2">{{ __('Already teaching') }} ·
                {{ $matchingLessons->map(fn ($lesson) => $lesson->class_name.($lesson->room ? ' · '.__('Room :number', ['number' => $lesson->room]) : ''))->unique()->join(', ') }}
            </p>
            @include('school.timetables._teacher-session-hours', ['assignment' => ['session' => $classSession, 'program' => $program, 'hours' => null]])
            @foreach($exchangeOptions->get($teacher->id, collect()) as $exchange)
                @if($exchange['class']->session === $classSession)
                    @include('school.timetables._exchange-teacher', ['first' => $swapSlots->first(), 'group' => $classAssignments->first()])
                @endif
            @endforeach
        </li>
    @endforeach
    @foreach($teachers as $teacher)
        @php
            $exchanges = $exchangeOptions->get($teacher->id, collect());
            $subjectExchanges = $subjectExchangeOptions->get($teacher->id, collect());
            $teacherLessons = $scheduledSessions->get($teacher->id, collect());
            $sessions = $weekend ? ($teacher->weekend_teaching['sessions'] ?? []) : ($teacher->teacher_session_programs ?? []);
            $primary = $weekend ? ($teacher->weekend_teaching['program'] ?? null) : $teacher->program;
            // The assignment rules use the regular program when no weekend profile exists.
            if ($findingWeekendTeacher && !$teacher->weekend_teaching) {
                $primary = $teacher->program;
            }
            $configured = collect($sessions)->map(fn ($entry, $slot) => [
                'session' => str_starts_with($slot, 'evening_') ? 'Evening' : $slot,
                'label' => $slot === 'evening_1' && !in_array($entry['program'], $splitPrograms) ? __('Evening') : $sessionLabel($slot), 'program' => $entry['program'], 'slot' => $slot,
                'subjects' => $entry['program'] === 'Khmer' ? ($entry['subjects'] ?? array_filter([$entry['subject'] ?? null])) : [], 'hours' => $slots[$slot][$entry['program']] ?? null,
            ])->values();
            $scheduled = $teacherLessons
                ->map(function ($entry) use ($slots, $splitPrograms, $sessionLabel) {
                    $slot = $entry->session;
                    if ($slot === 'Evening' && in_array($entry->program, $splitPrograms)) {
                        foreach ($slots as $key => $choices) {
                            $hours = $choices[$entry->program] ?? null;
                            if ($hours && $hours['period'] && $hours['start'] <= substr($entry->starts_at, 0, 5)
                                && $hours['end'] > substr($entry->starts_at, 0, 5)) {
                                $slot = $key;
                                break;
                            }
                        }
                    }
                    return ['session' => $entry->session, 'label' => $sessionLabel($slot), 'program' => $entry->program,
                        'filter' => $slot, 'hours' => $slots[$slot][$entry->program] ?? null];
                })
                ->reject(fn ($entry) => $configured->contains(fn ($assignment) => $assignment['label'] === $entry['label'] && $assignment['program'] === $entry['program']))
                ->unique(fn ($entry) => [$entry['label'], $entry['program']]);
            $assignments = $configured->concat($scheduled)->sortBy(fn ($entry) => match ($entry['slot'] ?? $entry['filter']) {
                'Morning' => 0,
                'Afternoon' => 1,
                'Evening', 'evening_1' => 2,
                'evening_2' => 3,
                default => 4,
            })->values();
            if (!$findingWeekendTeacher && !$showDays && $classDays && $assignments->isEmpty() && !$primary) continue;
            if ($swapSlots->isNotEmpty()) {
                $swapClass = $swapSlots->first()->schoolClass;
                $assignments = $assignments->where('session', $classSession)->where('program', $swapClass->program)->values();
                if ($assignments->isEmpty() && ($exchanges->isNotEmpty() || $subjectExchanges->isNotEmpty() || !isset($swapErrors[$teacher->id]))) {
                    $assignments->push(['session' => $classSession, 'label' => __($classSession), 'program' => $swapClass->program, 'hours' => null]);
                }
            }
            $availableSlots = array_diff_key($slots, $sessions);
            $teacherSubjects = $primaryQualifications->get($teacher->id, collect())->pluck('subject_name');
            $displayTeacherSubjects = $teacherSubjects;
            if ($swapSlots->isNotEmpty() && $swapSlots->first()->schoolClass->program === 'Khmer') {
                $selectedSubjectName = $swapSlots->first()->subject?->name;
                $displayTeacherSubjects = $teacherSubjects->filter(fn ($name) => $name === $selectedSubjectName)->values();
            }
            $primaryKhmerSubjects = $primary === 'Khmer' ? $teacherSubjects->values()->all() : [];
            $firstKhmerSlot = array_key_first(array_filter($sessions, fn ($entry) => ($entry['program'] ?? null) === 'Khmer'));
            $firstKhmerSubjects = $firstKhmerSlot !== null
                ? array_values(array_filter($sessions[$firstKhmerSlot]['subjects'] ?? array_filter([$sessions[$firstKhmerSlot]['subject'] ?? null])))
                : [];
            if ($firstKhmerSubjects) {
                $khmerSubjectSourceSlot = $firstKhmerSlot;
                $defaultKhmerSubjects = $firstKhmerSubjects;
            } elseif ($primaryKhmerSubjects) {
                $khmerSubjectSourceSlot = '__primary__';
                $defaultKhmerSubjects = $primaryKhmerSubjects;
            } else {
                $khmerSubjectSourceSlot = null;
                $defaultKhmerSubjects = [];
            }
        @endphp
        {{-- A qualified teacher can take this class directly without having an existing lesson to exchange. --}}
        <li class="list-group-item py-3" data-edit-teacher="{{ $teacher->id }}" data-name="{{ $teacher->name }}"
            data-programs="{{ json_encode(array_values(array_filter([$primary, ...array_column($sessions, 'program')]))) }}" data-assignments="{{ $assignments->toJson() }}">
            <div class="d-flex align-items-center gap-2">
                @include('school.partials.avatar', ['person' => $teacher, 'size' => 40, 'teacherIcon' => true])
                <div>
                    <a class="fw-semibold" href="{{ route('teacher-management.show', $teacher) }}">{{ $teacher->name }}</a>
                    @if($selectedSubject)
                        <div class="small text-secondary">{{ $selectedSubject }}</div>
                    @elseif($primary)
                        <div class="small text-secondary">{{ __($primary) }} {{ $primary !== 'Khmer' ? __('All subjects') : '' }}</div>
                    @endif
                    @if($showDays && $weekend && $teacherLessons->isNotEmpty())
                        <div class="small text-secondary">{{ __('Weekend classes') }} · {{ $teacherLessons->pluck('class_name')->filter()->unique()->join(', ') }}</div>
                    @elseif($weekend && !$teacher->weekend_teaching && $teacherLessons->isEmpty())
                        <div class="small text-secondary">{{ __('No weekend assignments yet') }}</div>
                    @endif
                    @if(!$selectedSubject && $primary === 'Khmer' && $displayTeacherSubjects->isNotEmpty())
                        <div class="small text-secondary" data-teacher-qualifications>{{ $displayTeacherSubjects->join(' · ') }}</div>
                    @endif
                </div>
            </div>
            @if($swapSlots->isNotEmpty())
                @php $group = $classAssignments->first(); $first = $swapSlots->first(); @endphp
                @include('school.timetables._teacher-session-hours', ['assignment' => $assignments->first()])
                @foreach($exchanges as $exchange)
                    @include('school.timetables._exchange-teacher')
                @endforeach
                @foreach($subjectExchanges as $exchange)
                    @include('school.timetables._exchange-subject-teacher')
                @endforeach
                @if(isset($swapErrors[$teacher->id]))
                    @if($exchanges->isEmpty() && $subjectExchanges->isEmpty())
                        <p class="small text-danger mb-0">{{ __(reset($swapErrors[$teacher->id])) }}</p>
                    @endif
                @else
                    @include('school.timetables._change-class-teacher', ['replacement' => $teacher])
                @endif
            @else
            @foreach($classAssignments as $group)
                @php $first = $group['slots']->first(); @endphp
                @if($first->teacher_id != $teacher->id && ($first->teacher_id || $group['slots']->count() > 1))
                    @include('school.timetables._change-class-teacher', ['replacement' => $teacher])
                @endif
            @endforeach
            @if($assignmentVersion)
                @if(isset($assignmentErrors[$teacher->id]))
                    <p class="small text-secondary mt-2 mb-0">{{ __($assignmentErrors[$teacher->id]) }}</p>
                @else
                    <form class="mt-2" method="post" data-assign-lesson-teacher
                        action="{{ route('timetables.teacher-sessions.assign-lesson', $assignmentLesson->id, false) }}">
                        <input type="hidden" name="teacher_id" value="{{ $teacher->id }}">
                        <input type="hidden" name="version" value="{{ $assignmentVersion }}">
                        <button type="submit" class="btn btn-sm btn-primary">{{ __('Assign to this lesson') }}</button>
                        <p class="small text-danger mb-0" data-session-error role="alert"></p>
                    </form>
                @endif
            @elseif($assignmentLesson && (int) $assignmentLesson->teacher_id === $teacher->id)
                <p class="small mt-2 mb-0" role="status">{{ __('Assigned to this lesson') }}</p>
            @endif
            <div class="d-flex flex-wrap gap-2 mt-2">
                @forelse($assignments as $assignment)
                    <details class="teacher-session-hours" @if(isset($assignment['slot'])) data-teacher-editor="{{ $assignment['slot'] }}" @endif
                        @if($assignment['session'] === $classSession) open @endif>
                        <summary class="badge text-bg-light">{{ $assignment['label'] }} · {{ __($assignment['program']) }} {{ collect($assignment['subjects'] ?? [])->join(', ') }} <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                        @include('school.timetables._teacher-session-hours', ['assignment' => $assignment, 'teacherLessons' => $teacherLessons])
                        @if(isset($assignment['slot']))
                            @include('school.timetables._teacher-program-editor', [
                                'slot' => $assignment['slot'], 'currentProgram' => $assignment['program'],
                                'programOptions' => array_keys($slots[$assignment['slot']] ?? []),
                                'defaultKhmerSubjects' => $defaultKhmerSubjects,
                                'subjectSourceSlot' => $khmerSubjectSourceSlot,
                                'subjectsLocked' => $khmerSubjectSourceSlot === '__primary__'
                                    || ($khmerSubjectSourceSlot && $assignment['slot'] !== $khmerSubjectSourceSlot),
                            ])
                        @endif
                    </details>
                @empty
                    <span class="small text-secondary">{{ __('No sessions assigned') }}</span>
                @endforelse
            </div>
            @if($availableSlots)
                <details class="mt-2" data-teacher-editor="add">
                    <summary>{{ __('Add program to a session') }}</summary>
                    <form class="d-flex flex-wrap align-items-end gap-2 mt-2" action="{{ route('timetables.teacher-sessions.store', $teacher, false) }}" method="post"
                        data-add-teacher-session data-program-options="{{ json_encode(array_map(fn ($choices) => array_map(fn ($program) => ['value' => $program, 'label' => __($program)], array_keys($choices)), $availableSlots)) }}">
                        <label>{{ __('Session') }}
                            <select class="form-select" name="slot" required>
                                <option value="">{{ __('Select session') }}</option>
                                @foreach($availableSlots as $slot => $choices)<option value="{{ $slot }}">{{ $sessionLabel($slot) }}</option>@endforeach
                            </select>
                        </label>
                        <label hidden>{{ __('Program') }}
                            <select class="form-select" name="program" data-placeholder="{{ __('Select program') }}" required disabled></select>
                        </label>
                        <input type="hidden" name="class_days" value="{{ $weekend ? 'weekend' : 'weekday' }}">
                        @include('school.timetables._session-subject', [
                            'selectedProgram' => null, 'selectedSubjects' => $defaultKhmerSubjects,
                            'subjectSourceSlot' => $khmerSubjectSourceSlot,
                        ])
                        <button type="submit" class="btn btn-primary" disabled>{{ __('Save session') }}</button>
                        <p class="w-100 mb-0 small text-danger" data-session-error role="alert"></p>
                    </form>
                </details>
            @endif
            @endif
        </li>
    @endforeach
</ul>
