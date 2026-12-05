@php
    $subjectLabel = static fn ($name) => preg_replace('/^(?:Japanese|Japan|English|Chinese|Khmer)\s+(?=\S)/iu', '', (string) $name);
    $showPendingAlongsideRooms = filled($filters['class_days'] ?? null) && $awaitingSetup->isNotEmpty();
@endphp
<section class="availability-stats" aria-label="Classroom availability summary">
    @foreach([
        ['total', 'Total classrooms', 'building', 'stat-total'],
        ['busy', 'Currently busy', 'person-video3', 'stat-busy'],
        ['available', 'Currently available', 'check-circle', 'stat-available'],
        ['upcoming', 'Upcoming classes', 'clock-history', 'stat-upcoming'],
    ] as [$key, $label, $icon, $tone])
        <article class="availability-stat {{ $tone }}"><span class="availability-stat-icon"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i></span><span><small>{{ $label }}</small><strong>{{ $stats[$key] ?? 0 }}</strong></span></article>
    @endforeach
</section>

<div class="room-grid-heading" id="classroom-view" style="scroll-margin-top: 105px">
    <div>
        <div class="d-flex align-items-center gap-2 flex-wrap">
        <div class="lesson-picker">
            <h2><i class="bi bi-buildings room-section-icon" aria-hidden="true"></i> <button type="button" class="lesson-picker-toggle" data-lesson-toggle aria-expanded="false" aria-controls="lesson-filter-options">Physical classrooms <i class="bi bi-chevron-down" aria-hidden="true"></i></button></h2>
            <div class="lesson-picker-menu" id="lesson-filter-options">
                <div class="lesson-filters" role="group" aria-label="Filter by current lesson">
                    <button type="button" data-lesson-filter="all" aria-pressed="true">All rooms <span data-lesson-count="all"></span></button>
                    <button type="button" data-lesson-filter="studying" aria-pressed="false"><i class="bi bi-book" aria-hidden="true"></i> Studying <span data-lesson-count="studying"></span></button>
                    <button type="button" data-lesson-filter="free" aria-pressed="false"><i class="bi bi-cup-hot" aria-hidden="true"></i> Free period <span data-lesson-count="free"></span></button>
                    <button type="button" data-lesson-filter="incomplete" aria-pressed="false"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Incomplete timetable <span data-lesson-count="incomplete"></span></button>
                    @if(auth()->user()->role === 'administrator')<button type="button" data-lesson-filter="awaiting" aria-pressed="false"><i class="bi bi-hourglass-split" aria-hidden="true"></i> Classes awaiting setup <span data-lesson-count="awaiting">{{ $awaitingSetup->count() }}</span></button>@endif
                </div>
            </div>
        </div>
        <nav class="d-flex flex-wrap gap-2" aria-label="{{ __('Classroom schedule') }}">
            @foreach(['weekday' => __('Weekday'), 'weekend' => __('Weekend')] as $days => $label)
                @php
                    $selectedDays = ($filters['class_days'] ?? null) === $days;
                @endphp
                <a @class(['btn btn-sm', 'btn-primary' => $selectedDays, 'btn-outline-primary' => !$selectedDays])
                    href="{{ route('classrooms.index', array_filter(array_replace($filters, ['class_days' => $days, 'room' => null, 'live' => request()->boolean('live') ? 1 : null]))) }}#classroom-view"
                    data-class-days-filter="{{ $days }}" @if($selectedDays) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </nav>
        @if(auth()->user()->role === 'teacher')
            @include('school.classrooms._teacher-room-switch', ['familyRoomView' => false])
        @endif
        </div>
        <p>{{ $availability->count() }} {{ \Illuminate\Support\Str::plural('room', $availability->count()) }} match the selected date, time, and filters. {{ __('Timetable year :year', ['year' => $academicYear]) }}.<span data-lesson-selection></span></p>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-3">
        @if(auth()->user()->role === 'administrator')
            <form method="post" action="{{ route('classrooms.holiday-closure') }}" class="m-0">
                @csrf
                @method('PUT')
                <input type="hidden" name="enabled" value="{{ $holidayClosuresEnabled ? 0 : 1 }}">
                <button type="submit" class="btn {{ $holidayClosuresEnabled ? 'btn-primary' : 'btn-outline-primary' }} rounded-pill" aria-pressed="{{ $holidayClosuresEnabled ? 'true' : 'false' }}" aria-label="{{ __('Khmer holiday closures') }}">
                    <i class="bi bi-calendar-event me-1" aria-hidden="true"></i>
                    {{ __('Khmer holidays') }}: {{ $holidayClosuresEnabled ? __('On') : __('Off') }}
                </button>
            </form>
        @endif
        <span class="status-legend"><span class="legend-available">{{ __('Available') }}</span><span class="legend-busy">Busy</span><span class="legend-upcoming">Upcoming</span><span class="legend-out">Out of service</span></span>
    </div>
</div>

@if($holiday)
    <p class="alert alert-warning" role="status">{{ app(\App\Services\SchoolHolidayClosure::class)->message($holiday) }}</p>
@endif

@if(auth()->user()->role === 'administrator')
<section data-awaiting-panel data-awaiting-count="{{ $awaitingSetup->count() }}"
    @if(session('showAwaitingSetup')) data-reopen @endif
    @if($showPendingAlongsideRooms) data-show-with-rooms @else hidden @endif aria-label="Classes awaiting setup">
    @if($showPendingAlongsideRooms)<h3 class="h5">{{ __('Classes awaiting setup') }}</h3>@endif
    <p>Created classes awaiting a classroom or timetable. Filter by program, grade, or session above. Teachers and lessons can be assigned later.</p>
    <div class="classroom-grid">
    @forelse($awaitingSetup as $pending)
        @php
            $pendingGroup = $pending->classGroup;
            $pendingCohorts = $pendingGroup->schoolClasses->where('session', $pending->session);
            $pendingLessons = $pendingCohorts->flatMap->schedules;
            $hasTeacher = $pendingGroup->teacher_id || $pendingCohorts->whereNotNull('teacher_id')->isNotEmpty() || $pendingLessons->whereNotNull('teacher_id')->isNotEmpty();
        @endphp
        <article class="panel p-4" data-awaiting-class="{{ $pendingGroup->id }}">
            <span class="badge text-bg-warning">Awaiting setup</span>
            <h3 class="h5 mt-3">{{ $pendingGroup->name }}@if($pendingGroup->section && !str_ends_with($pendingGroup->name, $pendingGroup->section)) · {{ $pendingGroup->section }}@endif</h3>
            <p>Grade {{ $pendingGroup->grade }} · {{ $pendingGroup->program }} · {{ $pending->session }}</p>
            <dl>
                <dt>Classroom</dt><dd>{{ $pending->bookings->pluck('classroom.room_number')->concat($pendingLessons->pluck('classroom.room_number'))->filter()->unique()->join(', ') ?: 'Not assigned' }}</dd>
                <dt>Teacher</dt><dd>{{ $hasTeacher ? ($pendingGroup->teacher?->name ?: 'Assigned in timetable') : 'Not assigned' }}</dd>
                <dt>Timetable</dt><dd>{{ $pendingLessons->isEmpty() ? 'Not created yet' : 'Lessons added' }}</dd>
            </dl>
            <a class="btn btn-outline-primary" href="{{ route('class-groups.show', $pendingGroup) }}">Set up class <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            @if($pendingCohort = $pendingCohorts->first())
                @if(($filters['class_days'] ?? $pendingGroup->class_days) === 'weekend')
                    <a class="btn btn-primary mt-2" href="{{ route('classrooms.create', ['class_days' => 'weekend', 'program' => $pendingGroup->program, 'session' => $pending->session, 'school_class_id' => $pendingCohort->id, 'academic_year' => $academicYear]) }}">{{ __('Assign room and lessons') }}</a>
                @else
                    <a class="btn btn-primary mt-2" href="{{ route('timetables.lessons.create', ['school_class_id' => $pendingCohort->id]) }}">Add lesson &amp; teacher</a>
                @endif
            @endif
            @if(!$hasTeacher && $pending->bookings->isEmpty() && $pendingLessons->isEmpty())
                <form class="mt-2" method="post" action="{{ route('classrooms.pending.destroy', $pending) }}"
                    data-confirm="{{ __('Delete the :session session for :class?', ['session' => $pending->session, 'class' => $pendingGroup->display_name]) }}">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-outline-danger" type="submit">{{ __('Delete classroom') }}</button>
                </form>
            @endif
        </article>
    @empty
        <p class="empty-state">No classes are awaiting setup for this program, grade, and session.</p>
    @endforelse
    </div>
</section>
@endif
<section class="classroom-grid" data-physical-room-grid aria-label="Physical classroom status">
    @forelse($availability as $entry)
        @php
            $room = data_get($entry, 'classroom');
            $status = data_get($entry, 'status', 'available');
            $current = data_get($entry, 'current');
            $next = data_get($entry, 'next');
            $displayBooking = $current ?: $next;
            $group = $displayBooking?->classGroup;
            $session = $displayBooking?->classSession;
            $lesson = data_get($entry, 'currentLesson');
            $lessonState = $status === 'out_of_service' ? 'unavailable' : ($lesson ? ($lesson->isRelaxation() ? 'relaxation' : 'studying') : ($current && data_get($entry, 'activity') === 'Free Period' ? 'free' : 'none'));
            if ($status !== 'out_of_service' && data_get($entry, 'activity') === 'Free Period') $lessonState = 'free';
            if ($status !== 'out_of_service' && data_get($entry, 'activity') === 'Incomplete timetable') $lessonState = 'incomplete';
            if (data_get($entry, 'studyWith') && $status !== 'out_of_service') $lessonState = 'studying';
            $icons = ['available' => 'check-circle-fill', 'busy' => 'record-circle-fill', 'upcoming' => 'clock-fill', 'out_of_service' => 'tools'];
            $programDetails = collect(data_get($entry, 'cardProgramDetails', data_get($entry, 'programDetails', [])));
            $activeProgram = $lesson?->schoolClass?->program ?? $current?->classGroup?->program;
            $activeSession = $lesson?->schoolClass?->session ?? $current?->classSession?->session;
            $selectedProgram = $programDetails->has($activeProgram) ? $activeProgram : ($programDetails->has(request('program')) ? request('program') : ($programDetails->has($group?->program) ? $group->program : $programDetails->keys()->first()));
            $selectedSession = collect(data_get($programDetails->get($selectedProgram), 'sessions', []))->first();
            $activeOverviewProgram = collect(data_get($programDetails->get($activeProgram), 'sessions', []))->contains($activeSession) ? $activeProgram : '';
            $weekendLessons = ($filters['class_days'] ?? null) === 'weekend'
                ? $entry['assignedLessons']->whereNotNull('subject_id') : collect();
        @endphp
        <article class="classroom-card room-status-{{ $status }}" data-room-card="{{ $room->id }}" data-active-program="{{ $activeProgram }}" data-room-context="{{ $activeProgram }}|{{ $activeSession }}" data-lesson-state="{{ $lessonState }}">
            <div class="room-card-visual" aria-hidden="true"><img src="{{ asset('images/classroom-card.webp') }}" alt="" loading="lazy" width="1672" height="941"><span class="room-visual-label"><i class="bi bi-{{ $icons[$status] ?? 'circle-fill' }}"></i> {{ str_replace('_', ' ', ucfirst($status)) }}</span></div>
            <div class="room-card-head">
                <span class="room-icon"><i class="bi bi-door-open" aria-hidden="true"></i></span>
                <span class="room-heading"><small>{{ $room->buildingRecord ? $room->buildingRecord->name.' / ' : '' }}{{ __('Room') }}</small><strong>{{ $room->room_number }}</strong>@if($room->name && $room->name !== $room->room_number)<span>{{ $room->name }}</span>@endif
                </span>
                <span class="room-status"><i class="bi bi-{{ $icons[$status] ?? 'circle-fill' }}" aria-hidden="true"></i> {{ str_replace('_', ' ', ucfirst($status)) }}</span>
            </div>
            @if($weekendLessons->isEmpty())
            <div class="room-card-streams">
                    @foreach($programDetails as $streamProgram => $streamDetails)
                        @foreach($streamDetails['streams'] ?? [] as $stream => $streamLabel)
                            <span class="room-stream-badge room-stream-{{ $stream }}" data-room-stream-program="{{ $streamProgram }}" @if($streamProgram !== $selectedProgram) hidden @endif>{{ $streamLabel }}</span>
                        @endforeach
                    @endforeach
                @if(in_array($lessonState, ['studying', 'free', 'incomplete'], true))
                    <div data-room-program-overview="{{ $activeOverviewProgram }}" @if($selectedProgram !== $activeOverviewProgram) hidden @endif>
                    <span class="lesson-state lesson-state-{{ $lessonState }}">{{ match ($lessonState) { 'studying' => 'Studying now', 'incomplete' => 'Incomplete timetable', default => 'Free period' } }}</span>
                    </div>
                @endif
            </div>
            @endif
            <div class="room-card-body">
                @include('school.classrooms._study-arrangement', ['entry' => $entry])
                @if($weekendLessons->isNotEmpty())
                    <div data-weekend-room-schedule>
                        @foreach($weekendLessons->groupBy(fn ($lesson) => $lesson->school_class_id.'|'.$lesson->teacher_id) as $classLessons)
                                @php
                                    $scheduled = $classLessons->first();
                                    $hoursByDay = collect(\App\Services\TeacherManagementService::WEEKEND_DAYS)->mapWithKeys(fn ($day) => [
                                        __($day) => \App\Services\RoomLessonService::timeRanges($classLessons->where('day', $day)),
                                    ])->filter();
                                @endphp
                                <div class="booking-context">
                                    <small>{{ __('Program classes') }}</small>
                                    <strong>{{ $scheduled->schoolClass?->label }}</strong>
                                    @if($scheduled->schoolClass?->program)
                                        <span class="program-badge program-{{ strtolower($scheduled->schoolClass->program) }}">{{ $scheduled->schoolClass->program }}</span>
                                    @endif
                                </div>
                                <div class="room-current-teacher">
                                    <i class="bi bi-person-badge" aria-hidden="true"></i>
                                    <div>
                                        <strong>{{ $scheduled->teacher?->name ?? __('Teacher unassigned') }}</strong>
                                        @if(in_array(auth()->user()->role, ['administrator', 'teacher'], true) && $moment->isWeekend() && ! $entry['holiday'] && $scheduled->teacher && $classLessons->contains('day', $moment->englishDayOfWeek))
                                            @include('school.classrooms._teacher-attendance-badge', ['teacherAttendanceStatus' => $entry['weekendTeacherStatuses']->get($scheduled->teacher_id, 'unmarked')])
                                        @endif
                                        @foreach($hoursByDay->groupBy(fn ($hours) => $hours, preserveKeys: true) as $hours => $days)
                                            <small class="d-block">{{ $days->keys()->join(' / ') }} · {{ $hours }}</small>
                                        @endforeach
                                    </div>
                                </div>
                        @endforeach
                    </div>
                @else
                <div data-room-program-overview="{{ $activeOverviewProgram }}" @if($selectedProgram !== $activeOverviewProgram) hidden @endif>
                @if(in_array($lessonState, ['studying', 'free', 'incomplete'], true))
                    @if($lessonState === 'free' && data_get($entry, 'currentTeacherAttendance'))<p class="small text-secondary mb-1">Teacher {{ data_get($entry, 'currentTeacherAttendance') }} for the selected date.</p>@endif
                    @if($lessonState === 'incomplete')<p class="text-warning-emphasis small">An academic lesson is missing. This is not a planned student free period.</p>@endif
                @endif
                @if($status === 'out_of_service')
                    <div class="room-empty-message"><strong>Temporarily unavailable</strong><span>{{ $room->notes ?: 'This room is marked out of service.' }}</span></div>
                @elseif($holiday)
                    <div class="room-empty-message"><strong>{{ __('School holiday') }}</strong><span>{{ __('No class') }} &middot; {{ $holiday }}</span></div>
                @elseif($displayBooking)
                    <div class="booking-context"><small>{{ $current ? 'Current class' : 'Next scheduled class' }}</small><strong>{{ $group?->display_name ?? 'Scheduled class' }}</strong><span class="program-badge program-{{ strtolower($group?->program ?? '') }}">{{ $group?->program ?? 'Program not set' }}</span></div>
                    <dl class="room-facts">
                        <div><dt>@include('school.classrooms._session-picker', ['pickerProgram' => $activeOverviewProgram, 'pickerDetails' => $programDetails->get($activeOverviewProgram)])</dt><dd>{{ $session?->session ?? '—' }} · {{ substr((string) $displayBooking->starts_at, 0, 5) }}–{{ substr((string) $displayBooking->ends_at, 0, 5) }}</dd></div>
                    </dl>
                @elseif(data_get($entry, 'currentLesson'))
                    <div class="booking-context"><small>Lesson currently in progress</small><strong>{{ data_get($entry, 'currentLesson.schoolClass.label') }}</strong></div>
                    <dl class="room-facts"><div><dt>@include('school.classrooms._session-picker', ['pickerProgram' => $activeOverviewProgram, 'pickerDetails' => $programDetails->get($activeOverviewProgram)])</dt><dd>{{ $activeSession }}</dd></div></dl>
                @elseif(data_get($entry, 'occupancy') === 'Occupied')
                    <div class="room-empty-message"><strong>Room reserved</strong><span>{{ data_get($entry, 'activity') }}</span></div>
                @else
                    <div class="room-empty-message"><strong>Ready to use</strong><span>No class occupies this room at the selected time.</span></div>
                @endif
                @if($lesson?->subject)<p class="small mb-0"><strong>{{ __('Subject') }}:</strong> {{ $subjectLabel($lesson->subject->name) }}</p>@endif
                </div>
                @foreach($programDetails as $previewProgram => $previewDetails)
                    @if($previewProgram !== $activeOverviewProgram)
                    <div data-room-program-overview="{{ $previewProgram }}" @if($previewProgram !== $selectedProgram) hidden @endif>
                        <span class="lesson-state">{{ $holiday ? __('School holiday. No class') : __('Not active at the selected time') }}</span>
                        <div class="booking-context"><small>Program classes</small><strong>{{ collect($previewDetails['classes'])->join(', ') ?: $previewProgram }}</strong><span class="program-badge program-{{ strtolower($previewProgram) }}">{{ $previewProgram }}</span></div>
                        <dl class="room-facts"><div><dt>@include('school.classrooms._session-picker', ['pickerProgram' => $previewProgram, 'pickerDetails' => $previewDetails])</dt><dd>{{ collect($previewDetails['session_times'])->join(', ') ?: collect($previewDetails['sessions'])->join(', ') }}</dd></div></dl>
                        @php($previewLesson = $previewDetails['display_lesson'])
                        @if($previewLesson && ($previewDetails['display_teacher_attendance'] ?? null))
                            <p class="small mb-1"><span class="lesson-state lesson-state-free">Free period</span> &middot; Teacher {{ $previewDetails['display_teacher_attendance'] }}</p>
                        @endif
                        @if($previewLesson?->subject?->name)
                            <p class="small mb-0"><strong>{{ __('Subject') }}:</strong> {{ $subjectLabel($previewLesson->subject->name) }}<br><span>{{ $previewLesson->day }} · {{ substr($previewLesson->starts_at, 0, 5) }}–{{ substr($previewLesson->ends_at, 0, 5) }}</span></p>
                        @endif
                    </div>
                    @endif
                @endforeach
                @foreach($programDetails as $teacherProgram => $teacherDetails)
                    @php($showCurrentTeacher = $teacherProgram === $activeProgram && $teacherDetails['sessions']->contains($activeSession) && in_array($lessonState, ['studying', 'free'], true) && $lesson?->teacher && ! $lesson->isRelaxation())
                    <div class="room-current-teacher" @if($showCurrentTeacher) data-current-teacher @endif data-room-teacher-panel="{{ $teacherProgram }}" @if($teacherProgram !== $selectedProgram) hidden @endif>
                        <i class="bi bi-person-badge" aria-hidden="true"></i>
                        <div>
                            @if($showCurrentTeacher)
                                <small>{{ substr((string) $lesson->starts_at, 0, 5) }}&ndash;{{ substr((string) $lesson->ends_at, 0, 5) }} · {{ __('Teacher') }}</small><strong>@include('school.classrooms._teacher-attendance-badge', ['teacherAttendanceStatus' => data_get($entry, 'currentTeacherAttendance')]) {{ $lesson->teacher->name }}</strong>
                                @if(in_array(auth()->user()->role, ['administrator', 'teacher'], true) && in_array(data_get($entry, 'currentTeacherAttendance'), ['absent', 'excused'], true) && !data_get($entry, 'lessonConflict') && !data_get($entry, 'studyWith'))
                                <a class="btn btn-outline-secondary btn-sm mt-2" href="{{ route('classrooms.matching-class', ['classroom' => $room, 'date' => $moment->format('Y-m-d'), 'time' => $moment->format('H:i'), 'academic_year' => $academicYear, 'live' => (request()->boolean('live') || (!request()->filled('date') && !request()->filled('time'))) ? 1 : 0]) }}"><i class="bi bi-search me-1" aria-hidden="true"></i>Find matching class</a>
                                @endif

                            @else
                                <small>{{ $teacherDetails['sessions']->join(', ') }} · Teachers and subjects</small>
                                <ul class="room-card-teachers" data-teacher-rotation>
                                    @forelse($teacherDetails['teacher_assignments'] as $assignment)
                                        <li data-teacher-slide @if(!$loop->first) hidden @endif><small>{{ $assignment['subjects']->map($subjectLabel)->unique()->join(', ') ?: 'Booking supervisor' }}</small><strong>@include('school.classrooms._teacher-attendance-badge', ['teacherAttendanceStatus' => $assignment['attendance_status'] ?? null]) {{ $assignment['name'] }}</strong></li>
                                    @empty
                                        <li>{{ __('Teacher unassigned') }}</li>
                                    @endforelse
                                </ul>
                                @if(in_array(auth()->user()->role, ['administrator', 'teacher'], true) && data_get($teacherDetails, 'display_lesson') && ! $teacherDetails['display_lesson']->isRelaxation() && in_array($teacherDetails['display_teacher_attendance'] ?? null, ['absent', 'excused'], true))
                                <a class="btn btn-outline-secondary btn-sm mt-2" href="{{ route('classrooms.matching-class', ['classroom' => $room, 'date' => $moment->format('Y-m-d'), 'time' => max($moment->format('H:i'), substr($teacherDetails['display_lesson']->starts_at, 0, 5)), 'academic_year' => $academicYear, 'live' => 0]) }}"><i class="bi bi-search me-1" aria-hidden="true"></i>Find matching class</a>
                                <small class="d-block mt-1">For {{ substr($teacherDetails['display_lesson']->starts_at, 0, 5) }}&ndash;{{ substr($teacherDetails['display_lesson']->ends_at, 0, 5) }} lesson</small>
                                @endif
                            @endif
                        </div>
                    </div>
                @endforeach
                @endif
            </div>
            @if($weekendLessons->isEmpty())
            <div class="room-program-section">
                <div class="room-program-tabs" role="group" aria-label="Programs in room {{ $room->room_number }}">
                    @forelse($programDetails as $programName => $details)
                        <button type="button" data-room-program="{{ $programName }}" aria-controls="room-{{ $room->id }}-program-{{ $loop->index }}" aria-pressed="{{ $programName === $selectedProgram ? 'true' : 'false' }}">{{ $programName }}</button>
                    @empty No programs assigned yet @endforelse
                </div>
                @foreach($programDetails as $programName => $details)
                    <div id="room-{{ $room->id }}-program-{{ $loop->index }}" data-room-program-panel="{{ $programName }}" data-program-session="{{ collect($details['sessions'])->first() }}" data-enrolled-count="{{ $details['students'] }}" @if($programName !== $selectedProgram) hidden @endif>
                        <div class="room-enrollment-summary">
                            <div><strong>{{ $details['students'] }}</strong><span>enrolled students</span></div>
                            <span class="room-seat-limit">{{ $room->capacity }} seats</span>
                        </div>
                        <div class="room-session-tags" role="group" aria-label="{{ $programName }} study sessions">@foreach($details['available_sessions'] ?? $details['sessions'] as $sessionName)<button type="button" title="Preview {{ $sessionName }} for 2 seconds, then return to the current session" data-room-session="{{ $sessionName }}" data-session-program="{{ $programName }}" aria-pressed="{{ $details['sessions']->contains($sessionName) ? 'true' : 'false' }}"><i class="bi bi-clock" aria-hidden="true"></i> {{ $sessionName }}</button>@endforeach</div>
                    </div>
                @endforeach
            </div>
            @endif
            <div class="room-card-footer"><span>Room details</span><a aria-label="View details for room {{ $room->room_number }}" href="{{ route('classrooms.show', ['classroom' => $room, 'date' => $moment->format('Y-m-d'), 'time' => $moment->format('H:i'), 'academic_year' => $academicYear, 'program' => $selectedProgram, 'session' => $selectedSession, 'class_days' => $filters['class_days'] ?? null, 'live' => request()->boolean('live') || (!request()->filled('date') && !request()->filled('time')) ? 1 : 0]) }}">View <i class="bi bi-arrow-right" aria-hidden="true"></i></a></div>
        </article>
    @empty
        <div class="empty-state classroom-empty">
            <i class="bi bi-door-closed" aria-hidden="true"></i>
            @if(($filters['class_days'] ?? null) === 'weekend')
                {{ __('No rooms have saved weekend lessons or bookings for the selected year and filters.') }}
                @if(auth()->user()->role === 'administrator' && !$showPendingAlongsideRooms)
                    <a class="btn btn-outline-primary mt-2" href="{{ route('classrooms.create', ['class_days' => 'weekend', 'academic_year' => $academicYear]) }}">{{ __('Set up weekend lessons') }}</a>
                @endif
            @else
                {{ __('No physical classrooms match these filters.') }}
            @endif
        </div>
    @endforelse
</section>
<p class="empty-state" data-lesson-empty hidden>No classrooms match this lesson filter at the selected time.</p>
