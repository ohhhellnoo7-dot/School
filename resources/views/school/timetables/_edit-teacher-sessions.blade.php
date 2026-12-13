@php
    $sessionLabel = fn ($slot) => __(str_starts_with($slot, 'evening_') ? 'Evening '.substr($slot, 8) : $slot);
@endphp
@foreach($classAssignments as $group)
    @php $first = $group['slots']->first(); @endphp
    <div class="border rounded-3 p-2 mb-2">
        <div class="small text-secondary">{{ $first->schoolClass->label }} · {{ $first->subject->name }}</div>
        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
            <strong>{{ $first->teacher?->name ?? __('Unassigned') }}</strong>
            @if($first->teacher_id && $swapSlots->isEmpty())
                @include('school.timetables._change-class-teacher', ['replacement' => null])
            @endif
        </div>
        <div class="small">{{ $group['slots']->map(fn ($slot) => __($slot->day).' '.substr($slot->starts_at, 0, 5).'–'.substr($slot->ends_at, 0, 5))->join(' · ') }}</div>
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
<div class="row g-2 mb-3">
    <label class="col-md">{{ __('Search teacher') }}<input type="search" class="form-control" data-edit-teacher-search></label>
    <label class="col-md">{{ __('Program') }}
        <select class="form-select" data-edit-teacher-program @disabled($swapSlots->isNotEmpty())>
            <option value="">{{ $swapSlots->isNotEmpty() ? __($swapSlots->first()->schoolClass->program) : __('All programs') }}</option>
            @foreach($programs as $program)<option value="{{ $program }}">{{ __($program) }}</option>@endforeach
        </select>
    </label>
    <label class="col-md">{{ __('Session') }}
        <select class="form-select" data-edit-teacher-session @disabled($swapSlots->isNotEmpty())>
            <option value="">{{ __('All sessions') }}</option>
            @foreach(['Morning', 'Afternoon', 'Evening'] as $session)<option value="{{ $session }}" @selected($swapSlots->isNotEmpty() && $session === $classSession)>{{ __($session) }}</option>@endforeach
        </select>
    </label>
</div>
<p data-edit-teacher-empty role="status" hidden>{{ __('No teachers match your filters.') }}</p>
<ul class="list-group">
    @foreach($teachers as $teacher)
        @php
            $teacherLessons = $scheduledSessions->get($teacher->id, collect());
            $configured = collect($teacher->teacher_session_programs ?? [])->map(fn ($entry, $slot) => [
                'session' => str_starts_with($slot, 'evening_') ? 'Evening' : $slot,
                'label' => $sessionLabel($slot), 'program' => $entry['program'], 'slot' => $slot,
                'hours' => $slots[$slot][$entry['program']] ?? null,
            ])->values();
            $scheduled = $teacherLessons
                ->reject(fn ($entry) => $configured->contains(fn ($assignment) => $assignment['session'] === $entry->session && $assignment['program'] === $entry->program))
                ->unique(fn ($entry) => [$entry->session, $entry->program])
                ->map(fn ($entry) => ['session' => $entry->session, 'label' => __($entry->session), 'program' => $entry->program, 'hours' => null]);
            $assignments = $configured->concat($scheduled)->values();
            if ($swapSlots->isNotEmpty()) {
                $swapClass = $swapSlots->first()->schoolClass;
                $assignments = $assignments->where('session', $classSession)->where('program', $swapClass->program)->values();
                if ($assignments->isEmpty() && !isset($swapErrors[$teacher->id])) {
                    $assignments->push(['session' => $classSession, 'label' => __($classSession), 'program' => $swapClass->program, 'hours' => null]);
                }
            }
            $availableSlots = array_diff_key($slots, $teacher->teacher_session_programs ?? []);
            $teacherSubjects = $primaryQualifications->get($teacher->id, collect())->pluck('subject_name');
        @endphp
        @continue($swapSlots->isNotEmpty() && $assignments->isEmpty())
        <li class="list-group-item py-3" data-edit-teacher="{{ $teacher->id }}" data-name="{{ $teacher->name }}"
            data-programs="{{ json_encode($teacher->teachingPrograms()) }}" data-assignments="{{ $assignments->toJson() }}">
            <div class="d-flex align-items-center gap-2">
                @include('school.partials.avatar', ['person' => $teacher, 'size' => 40, 'teacherIcon' => true])
                <div>
                    <a class="fw-semibold" href="{{ route('teacher-management.show', $teacher) }}">{{ $teacher->name }}</a>
                    @if($teacher->program)<div class="small text-secondary">{{ __($teacher->program) }}</div>@endif
                    @if($teacher->program === 'Khmer' && $teacherSubjects->isNotEmpty())
                        <div class="small text-secondary" data-teacher-qualifications>{{ $teacherSubjects->join(' · ') }}</div>
                    @endif
                </div>
            </div>
            @if($swapSlots->isNotEmpty())
                @php $group = $classAssignments->first(); $first = $swapSlots->first(); @endphp
                @foreach($assignments as $assignment)
                    @include('school.timetables._teacher-session-hours')
                @endforeach
                @if(isset($swapErrors[$teacher->id]))
                    <p class="small text-danger mb-0">{{ __(reset($swapErrors[$teacher->id])) }}</p>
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
            <details class="mt-2" data-teacher-editor="primary">
                <summary>{{ $teacher->program ? __('Change primary program') : __('Set primary program') }}</summary>
                @include('school.timetables._teacher-program-editor', ['slot' => null, 'currentProgram' => $teacher->program, 'programOptions' => $schoolPrograms])
            </details>
            <div class="d-flex flex-wrap gap-2 mt-2">
                @forelse($assignments as $assignment)
                    <details class="teacher-session-hours" @if(isset($assignment['slot'])) data-teacher-editor="{{ $assignment['slot'] }}" @endif
                        @if($assignment['session'] === $classSession) open @endif>
                        <summary class="badge text-bg-light">{{ $assignment['label'] }} · {{ __($assignment['program']) }} <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                        @include('school.timetables._teacher-session-hours', ['assignment' => $assignment, 'teacherLessons' => $teacherLessons])
                        @if(isset($assignment['slot']))
                            @include('school.timetables._teacher-program-editor', [
                                'slot' => $assignment['slot'], 'currentProgram' => $assignment['program'],
                                'programOptions' => array_keys($slots[$assignment['slot']] ?? []),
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
                        <button type="submit" class="btn btn-primary" disabled>{{ __('Save session') }}</button>
                        <p class="w-100 mb-0 small text-danger" data-session-error role="alert"></p>
                    </form>
                </details>
            @endif
            @endif
        </li>
    @endforeach
</ul>
