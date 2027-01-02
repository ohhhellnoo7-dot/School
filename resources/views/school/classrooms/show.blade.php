@extends('school.layout')
@section('title', 'Room '.$classroom->room_number)

@section('content')
@php
    $status = data_get($snapshot, 'status', $classroom->status === 'out_of_service' ? 'out_of_service' : 'available');
    $current = data_get($snapshot, 'current');
    $next = data_get($snapshot, 'next');
    $buildingName = $classroom->buildingRecord?->name ?? (filled($classroom->building) ? 'Building '.$classroom->building : 'Building not assigned');
@endphp
<div class="room-detail-page">
<div class="page-heading room-banner">
    <div><div class="eyebrow">Physical classroom</div><h1>Room <em>{{ $classroom->room_number }}</em> <span class="fs-5 fw-normal text-secondary">&middot; {{ $buildingName }}</span></h1><p>{{ $classroom->name }} · Live status for {{ $moment->format('D, M j, Y · H:i') }}</p></div>
    <div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-secondary" href="{{ route('classrooms.index') }}">Back to availability</a>@if(auth()->user()->role === 'administrator')<a class="btn btn-outline-secondary" href="{{ route('classrooms.edit', $classroom) }}"><i class="bi bi-pencil me-1" aria-hidden="true"></i> Edit room</a><a class="btn btn-primary" href="{{ route('classroom-bookings.create', ['classroom_id' => $classroom->id]) }}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Add booking</a>@endif</div>
</div>

<section class="room-overview" aria-label="Room overview">
    <div class="room-overview-intro">
        <span class="room-overview-kicker"><i class="bi bi-buildings" aria-hidden="true"></i> {{ $buildingName }}</span>
        <div class="room-overview-title"><span class="room-overview-door"><small>ROOM</small><strong>{{ $classroom->room_number }}</strong></span><div><h2>{{ $classroom->name }}</h2><p>Room information, class schedules and attendance.</p></div></div>
        <span class="room-maintenance"><i class="bi bi-info-circle" aria-hidden="true"></i> Maintenance: {{ str_replace('_', ' ', ucfirst($classroom->status)) }}</span>
    </div>
    <dl class="room-overview-facts">
        <div><dt><i class="bi bi-people" aria-hidden="true"></i> Room capacity</dt><dd>{{ $classroom->capacity }} <span>students</span></dd></div>
        <div><dt><i class="bi bi-door-closed" aria-hidden="true"></i> Room number</dt><dd>{{ $classroom->room_number }}</dd></div>
        <div><dt><i class="bi bi-journals" aria-hidden="true"></i> Programs</dt><dd>{{ count($programOptions) }} <span>assigned</span></dd></div>
        <div><dt><i class="bi bi-calendar3" aria-hidden="true"></i> Viewing date</dt><dd class="room-overview-date">{{ $moment->format('M j, Y') }} <span>{{ $moment->format('H:i') }}</span></dd></div>
    </dl>
</section>
<nav class="room-section-nav" aria-label="Room sections">
    <a aria-current="location" href="#room-programs"><i class="bi bi-grid" aria-hidden="true"></i> Overview</a>
    <a href="#room-classes"><i class="bi bi-mortarboard" aria-hidden="true"></i> Classes &amp; attendance</a>
    <a href="#room-lessons"><i class="bi bi-clock" aria-hidden="true"></i> Lessons</a>
    <a href="#weekly-lessons"><i class="bi bi-calendar-week" aria-hidden="true"></i> Reservations</a>
</nav>

<section id="room-programs" class="panel room-context-panel my-4" aria-label="Program and session">
    <div class="room-context-heading"><div><span class="eyebrow">Explore this room</span><h2 class="h5">Choose program and session</h2></div><span class="room-context-selection"><i class="bi bi-funnel" aria-hidden="true"></i> {{ $selectedProgram }} &middot; {{ $selectedSession }}</span></div>
    <form class="d-flex flex-wrap gap-2 mb-3" method="get" action="{{ route('classrooms.show', $classroom) }}#room-programs" aria-label="{{ __('Classroom schedule') }}">
        @foreach(request()->only('program', 'session', 'date', 'time', 'live', 'academic_year', 'attendance_month', 'attendance_date') as $key => $value)
            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
        @endforeach
        @foreach(['weekday' => __('Weekday'), 'weekend' => __('Weekend')] as $schedule => $label)
            <button type="submit" name="class_days" value="{{ $schedule }}"
                @class(['btn', 'btn-primary' => $classDays === $schedule, 'btn-outline-primary' => $classDays !== $schedule])
                aria-pressed="{{ $classDays === $schedule ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </form>
    <div class="room-context-grid"><div><h3 class="room-filter-label">01 <span>Academic program</span></h3>
    <div class="d-flex flex-wrap gap-2 mb-3" role="group" aria-label="Program">
        @forelse($programOptions as $program)
            @php($programFlag = match($program) { 'Khmer' => 'km', 'Chinese' => 'zh', 'English' => 'en', 'Japan', 'Japanese' => 'jp', 'French' => 'fr', default => null })
            <a class="btn {{ $program === $selectedProgram ? 'btn-primary' : 'btn-outline-primary' }}" aria-current="{{ $program === $selectedProgram ? 'true' : 'false' }}" href="{{ route('classrooms.show', ['classroom' => $classroom] + array_merge(request()->only('date', 'time', 'live', 'academic_year', 'class_days'), ['program' => $program, 'session' => $program === 'Chinese' ? 'Evening' : 'Morning'])) }}">@if($programFlag)<img class="room-program-flag" src="{{ asset('images/flags/'.$programFlag.'.svg') }}" width="32" height="22" alt="" aria-hidden="true">@else<i class="bi bi-book" aria-hidden="true"></i>@endif<span>{{ $program }}</span>@if($program === $selectedProgram)<i class="bi bi-check-circle-fill room-choice-check" aria-hidden="true"></i>@endif</a>
        @empty <p>No programs assigned yet.</p> @endforelse
    </div>
    </div><div><h3 class="room-filter-label">02 <span>Study session</span></h3>
    <div class="d-flex flex-wrap gap-2" role="group" aria-label="Session">
        @foreach($sessionOptions as $option)
            <a class="btn {{ $option === $selectedSession ? 'btn-primary' : 'btn-outline-primary' }}" aria-current="{{ $option === $selectedSession ? 'true' : 'false' }}" href="{{ route('classrooms.show', ['classroom' => $classroom] + array_merge(request()->only('date', 'time', 'live', 'academic_year', 'class_days'), ['program' => $selectedProgram, 'session' => $option])) }}"><i class="bi {{ $option === 'Morning' ? 'bi-sun' : ($option === 'Afternoon' ? 'bi-cloud-sun' : 'bi-moon-stars') }}" aria-hidden="true"></i><span>{{ $option }}</span>@if($option === $selectedSession)<i class="bi bi-check-circle-fill room-choice-check" aria-hidden="true"></i>@endif</a>
        @endforeach
    </div>
    </div></div>
    @if(isset($eveningPeriods[$selectedEveningPeriod]))
        <div class="mt-3" role="group" aria-label="Evening study period">
            <p class="small mb-2">Choose evening study period</p>
            <div class="d-flex flex-wrap gap-2">
                @foreach($eveningPeriods as $number => $period)
                    <a class="btn {{ $selectedEveningPeriod === $number ? 'btn-primary' : 'btn-outline-primary' }}" aria-current="{{ $selectedEveningPeriod === $number ? 'true' : 'false' }}" href="{{ route('classrooms.show', ['classroom' => $classroom] + array_merge(request()->only('date', 'time', 'live', 'academic_year', 'class_days', 'attendance_month', 'attendance_date'), ['program' => $selectedProgram, 'session' => 'Evening', 'evening_period' => $number])) }}">{{ $period['label'] }} <span class="small">({{ $period['starts_at'] }}&ndash;{{ $period['ends_at'] }})</span></a>
                @endforeach
            </div>
        </div>
    @endif
    <p class="small text-secondary mt-3 mb-0">Showing {{ $selectedProgram }} &middot; {{ $selectedSession }} schedules, students and teachers.@if(isset($eveningPeriods[$selectedEveningPeriod])) Showing {{ $eveningPeriods[$selectedEveningPeriod]['label'] }} ({{ $eveningPeriods[$selectedEveningPeriod]['starts_at'] }}&ndash;{{ $eveningPeriods[$selectedEveningPeriod]['ends_at'] }}).@endif</p>
</section>

<div id="room-classes">
@include('school.classrooms._class-levels')
<section class="panel p-4 my-4 room-program-details" aria-labelledby="room-program-details-title">
    <h2 class="h5" id="room-program-details-title">Programs and classes</h2>
    @forelse(collect(data_get($snapshot, 'programDetails', [])) as $programName => $details)
        <article class="room-program-detail">
            <header class="room-program-header">
                <div>
                    <h3 class="h6">{{ $programName }}</h3>
                    <p>{{ $details['students'] }} enrolled students &middot; {{ $classroom->capacity }} seats &middot; {{ $details['sessions']->join(', ') }}</p>
                </div>
                <div class="room-detail-group">
                    <h4>Classes <span>{{ $details['classes']->count() }}</span></h4>
                    <ul>@forelse($details['classes'] as $item)<li>{{ $item }}</li>@empty<li>Not assigned yet</li>@endforelse</ul>
                </div>
            </header>
            <div class="room-detail-group room-teacher-directory">
                <div class="room-teacher-directory-heading">
                    <h4><i class="bi bi-people-fill" aria-hidden="true"></i> Teachers and Subjects <span>({{ $details['teacher_assignments']->count() }})</span></h4>
                    <div class="room-teacher-view" role="group" aria-label="Teacher layout">
                        <label title="Grid view"><input type="radio" name="teacher-layout-{{ $loop->index }}" value="grid" checked aria-label="Grid view"><i class="bi bi-grid" aria-hidden="true"></i></label>
                        <label title="List view"><input type="radio" name="teacher-layout-{{ $loop->index }}" value="list" aria-label="List view"><i class="bi bi-list-ul" aria-hidden="true"></i></label>
                    </div>
                </div>
                <ul class="room-teacher-assignments">
                    @forelse($details['teacher_assignments'] as $assignment)
                        <li>@include('school.classrooms._teacher-students')</li>
                    @empty
                        <li>No teachers assigned yet</li>
                    @endforelse
                </ul>
            </div>
            <div class="room-detail-group room-program-subjects">
                <h4>Subjects <span>{{ $details['subjects']->count() }}</span></h4>
                <ul>@forelse($details['subjects'] as $subject)<li>{{ $subject }}</li>@empty<li>Not assigned yet</li>@endforelse</ul>
            </div>
            @include('school.classrooms._student-roster', ['programStudents' => $roomStudents->filter(fn ($student) => $student->studyClasses->contains('program', $programName))])
        </article>
    @empty
        <p class="text-secondary">No programs assigned yet.</p>
    @endforelse
    @if($classroom->notes)<div class="mt-3"><h3 class="h6">Room notes</h3><p>{{ $classroom->notes }}</p></div>@endif
</section>
@include('school.classrooms._attendance')
</div>

<section id="room-lessons" class="panel p-4 my-4" data-room-live data-class-days="{{ $classDays }}" data-evening-period="{{ $selectedEveningPeriod }}" data-program="{{ $selectedProgram }}" data-session="{{ $selectedSession }}" data-academic-year="{{ request('academic_year', \App\Support\AcademicYear::forDate($moment)) }}" data-endpoint="{{ route('classrooms.lesson-status', $classroom) }}" data-live="{{ (!request()->filled('date') && !request()->filled('time')) || request()->boolean('live') ? '1' : '0' }}" data-date="{{ $moment->format('Y-m-d') }}" data-time="{{ $moment->format('H:i') }}">
<div class="d-flex justify-content-between gap-3"><h2 class="h5">Current and next lesson</h2><a class="btn btn-outline-secondary" href="{{ route('classrooms.show', ['classroom' => $classroom, 'live' => 1, 'class_days' => $classDays, 'evening_period' => $selectedEveningPeriod, 'program' => $selectedProgram, 'session' => $selectedSession, 'academic_year' => request('academic_year')]) }}">Follow current time</a></div>
<p class="small text-secondary" data-room-live-label aria-live="polite">{{ $moment->format('D, M j, Y H:i') }}</p><div data-room-live-content>@include('school.classrooms._lesson-status')</div>
</section>
<section class="panel p-4 mb-4"><h2 class="h5">Daily lessons &middot; {{ $moment->englishDayOfWeek }}</h2>
@forelse($lessons->where('day', $moment->englishDayOfWeek) as $lesson)
<article class="schedule-cell"><strong>{{ substr($lesson->starts_at, 0, 5) }}&ndash;{{ substr($lesson->ends_at, 0, 5) }} &middot; {{ $lesson->isRelaxation() ? 'Scheduled relaxation' : $lesson->subject?->name }}</strong><span>{{ $lesson->schoolClass?->label }}</span><small>{{ $lesson->isRelaxation() ? 'No teacher' : $lesson->teacher?->name }}</small></article>
@empty<p>No lessons scheduled today. Reservations can still occupy the room.</p>@endforelse
</section>
<section class="panel p-4 mb-4"><h2 class="h5">Weekly lesson rotation</h2><div class="table-responsive"><table class="table"><thead><tr>@foreach($days as $day)<th>{{ $day }}</th>@endforeach</tr></thead><tbody><tr>@foreach($days as $day)<td>@forelse($lessons->where('day', $day) as $lesson)<article class="schedule-cell"><strong>{{ $lesson->isRelaxation() ? 'Scheduled relaxation' : $lesson->subject?->name }}</strong><span>{{ $lesson->schoolClass?->label }}</span><small>{{ substr($lesson->starts_at, 0, 5) }}&ndash;{{ substr($lesson->ends_at, 0, 5) }} &middot; {{ $lesson->isRelaxation() ? 'No teacher' : $lesson->teacher?->name }}</small></article>@empty<span>No Class</span>@endforelse</td>@endforeach</tr></tbody></table></div></section>
<section class="panel weekly-room-panel" id="weekly-lessons">
    <div class="panel-header"><div><h2>Room reservations</h2><p>Recurring classroom bookings for the selected days.</p></div><form class="detail-moment-form" method="get"><input type="hidden" name="class_days" value="{{ $classDays }}"><input type="hidden" name="program" value="{{ $selectedProgram }}"><input type="hidden" name="session" value="{{ $selectedSession }}"><input type="hidden" name="evening_period" value="{{ $selectedEveningPeriod }}"><input type="hidden" name="academic_year" value="{{ request('academic_year', \App\Support\AcademicYear::forDate($moment)) }}"><label class="visually-hidden" for="detail-date">Date</label><input class="form-control" id="detail-date" type="date" name="date" value="{{ $moment->format('Y-m-d') }}"><label class="visually-hidden" for="detail-time">{{ __('Time') }}</label><input class="form-control" id="detail-time" type="time" name="time" value="{{ $moment->format('H:i') }}"><button class="btn btn-outline-secondary">Check time</button></form></div>
    <div class="table-responsive"><table class="table weekly-room-table"><thead><tr><th>{{ __('Session') }}</th>@foreach($days as $day)<th>{{ $day }}</th>@endforeach</tr></thead><tbody>
        @foreach($sessions as $session)
            <tr><th><span class="session-row-title">{{ $session }}</span></th>
                @foreach($days as $day)
                    <td>
                        @forelse($weekly[$session][$day] as $booking)
                            <div class="schedule-cell"><strong>{{ $booking->classGroup->display_name }}</strong><span>{{ $booking->classGroup->program }} · {{ substr((string) $booking->starts_at, 0, 5) }}-{{ substr((string) $booking->ends_at, 0, 5) }}</span><small>Session reservation</small>@include('school.classrooms.reservation-lessons')@if(auth()->user()->role === 'administrator')<a href="{{ route('classroom-bookings.edit', $booking) }}" aria-label="Edit {{ $booking->classGroup->display_name }} booking"><i class="bi bi-pencil" aria-hidden="true"></i></a>@endif</div>
                        @empty<span class="open-slot"><i class="bi bi-check-circle" aria-hidden="true"></i> {{ __('Available') }}</span>@endforelse
                    </td>
                @endforeach
            </tr>
        @endforeach
    </tbody></table></div>
</section>

<section class="panel booking-list-panel">
    <div class="panel-header"><div><h2>All recurring bookings</h2><p>{{ $classroom->bookings->count() }} scheduled {{ \Illuminate\Support\Str::plural('entry', $classroom->bookings->count()) }}</p></div></div>
    <div class="table-responsive"><table class="table"><thead><tr><th>Day</th><th>{{ __('Class') }}</th><th>{{ __('Program') }}</th><th>{{ __('Session') }}</th><th>{{ __('Time') }}</th><th>{{ __('Teacher') }}</th>@if(auth()->user()->role === 'administrator')<th>{{ __('Actions') }}</th>@endif</tr></thead><tbody>
        @forelse($classroom->bookings as $booking)
            <tr><td>{{ $booking->day_of_week }}</td><td><a href="{{ route('class-groups.show', $booking->classGroup) }}">{{ $booking->classGroup->display_name }}</a></td><td><span class="program-badge program-{{ strtolower($booking->classGroup->program) }}">{{ $booking->classGroup->program }}</span></td><td>{{ $booking->classSession?->session }}</td><td>{{ substr((string) $booking->starts_at, 0, 5) }}-{{ substr((string) $booking->ends_at, 0, 5) }}</td><td>See lesson rotation</td>@if(auth()->user()->role === 'administrator')<td><div class="table-actions"><a class="btn btn-sm btn-light" href="{{ route('classroom-bookings.edit', $booking) }}" aria-label="Edit booking"><i class="bi bi-pencil" aria-hidden="true"></i></a><form method="post" action="{{ route('classroom-bookings.destroy', $booking) }}" data-confirm="Remove this classroom booking?">@csrf @method('DELETE')<button class="btn btn-sm btn-light text-danger" aria-label="Remove booking"><i class="bi bi-trash" aria-hidden="true"></i></button></form></div></td>@endif</tr>
        @empty<tr><td colspan="7"><div class="empty-state py-4">No classroom bookings have been added.</div></td></tr>@endforelse
    </tbody></table></div>
</section>

@include('school.classrooms._khmer-curriculum')

@if(auth()->user()->role === 'administrator')
<dialog id="room-teacher-switch" class="panel p-4 border" aria-labelledby="room-teacher-switch-title" data-csrf="{{ csrf_token() }}">
    <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
        <h2 id="room-teacher-switch-title" class="h5">Switch teacher</h2>
        <form method="dialog"><button class="btn btn-sm btn-outline-secondary">Close</button></form>
    </div>
    <label for="room-teacher-subject" class="form-label">Class and subject</label>
    <select id="room-teacher-subject" class="form-select"></select>
    <p class="small mt-2" role="status"></p>
    <ul class="list-group"></ul>
</dialog>
<div class="danger-zone"><div><strong>Delete physical classroom</strong><span>Rooms with timetable bookings are protected.</span></div><form method="post" action="{{ route('classrooms.destroy', $classroom) }}" data-confirm="Delete this physical classroom?">@csrf @method('DELETE')<button class="btn btn-outline-danger">Delete room</button></form></div>
@endif
</div>
@endsection

@if(auth()->user()->role === 'administrator')
    @push('scripts')<script src="{{ asset('js/room-teacher-switch.js') }}?v={{ filemtime(public_path('js/room-teacher-switch.js')) }}" defer></script>@endpush
@endif

@push('scripts')<script src="{{ asset('js/room-lesson-status.js') }}" defer></script><script>function showReservationLessons(){ document.querySelectorAll('.room-section-nav a').forEach(function(link){ if(link.hash === (location.hash || '#room-programs')) link.setAttribute('aria-current', 'location'); else link.removeAttribute('aria-current'); }); const target = document.getElementById(location.hash.slice(1)); if(target && target.matches('details.reservation-lessons')) target.open = true; } showReservationLessons(); addEventListener('hashchange', showReservationLessons);</script>@endpush
