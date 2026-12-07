@extends('school.layout')
@section('title', $classGroup->display_name)

@section('content')
<div class="page-heading">
    <div><div class="eyebrow">{{ $classGroup->program }} program · Grade {{ $classGroup->grade }}</div><h1>{{ $classGroup->display_name }}</h1>@if($classDays)<p>{{ ucfirst($classDays) }} class details</p>@endif</div>
    <div class="d-flex flex-wrap gap-2"><a class="btn btn-outline-secondary" href="{{ route('class-groups.index', request()->only('class_days')) }}">Back to classes</a>@if(auth()->user()->role === 'administrator' && (! $weekend || $classGroup->class_days === 'weekend'))<a class="btn btn-primary" href="{{ route('class-groups.edit', $classGroup) }}"><i class="bi bi-pencil me-1" aria-hidden="true"></i> Edit</a>@endif</div>
</div>

<section class="detail-stat-grid" aria-label="Class group summary">
    <div class="detail-stat"><i class="bi bi-mortarboard" aria-hidden="true"></i><span><small>{{ __('Program') }}</small><strong>{{ $classGroup->program }}</strong></span></div>
    <div class="detail-stat"><i class="bi bi-people" aria-hidden="true"></i><span><small>{{ __('Students') }}</small><strong>{{ $classGroup->students_count }} / {{ $classGroup->capacity }}</strong></span></div>
    @if(! $weekend || $classGroup->class_days === 'weekend')
        <div class="detail-stat"><i class="bi bi-person-workspace" aria-hidden="true"></i><span><small>Class teacher</small><strong>{{ $classGroup->teacher?->name ?? 'Unassigned' }}</strong></span></div>
    @endif
    <div class="detail-stat"><i class="bi bi-activity" aria-hidden="true"></i><span><small>{{ __('Status') }}</small><strong>{{ ucfirst($classGroup->status) }}</strong></span></div>
</section>

@if($classGroup->program === 'Khmer' && $classGroup->status === 'active')
    @if($classGroup->homeroomAssignments())
        @foreach($classGroup->homeroomTeachers() as $homeroomTeacher)
            @php($sessions = $classGroup->homeroomAssignments()[$homeroomTeacher->id])
            <p class="mt-3"><strong>Homeroom teacher</strong> · {{ $homeroomTeacher->name }} · {{ $sessions }} {{ Str::plural('session', $sessions) }}</p>
        @endforeach
    @elseif(auth()->user()->role === 'administrator')
        <div class="alert alert-warning mt-3">
            This class needs a homeroom teacher.
            <a class="alert-link" href="{{ route('modules.index', ['module' => 'users', 'filter' => 'teacher', 'manage_homeroom' => $classGroup->id]) }}">Find homeroom teacher</a>
        </div>
    @endif
@endif

<div class="row g-4">
    @if($weekend)
    <div class="col-12">
        <section class="panel">
            <div class="panel-header"><h2>Weekend lessons</h2></div>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Day</th><th>Session</th><th>Subject</th><th>Time</th><th>Room</th><th>Teacher</th></tr></thead>
                    <tbody>
                        @forelse($weekendLessons as $lesson)
                            <tr><td>{{ $lesson->day }}</td><td>{{ $lesson->schoolClass?->session }}</td><td>{{ $lesson->subject?->name ?? '—' }}</td><td>{{ substr((string) $lesson->starts_at, 0, 5) }}–{{ substr((string) $lesson->ends_at, 0, 5) }}</td><td>{{ $lesson->classroom?->room_number ?? $lesson->room ?? '—' }}</td><td>{{ $lesson->teacher?->name ?? 'Unassigned' }}</td></tr>
                        @empty
                            <tr><td colspan="6"><div class="empty-state py-4">No weekend lessons scheduled.</div></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    @else
    @if(auth()->user()->role === 'administrator')
    <div class="col-12" id="lesson-setup">
        <section class="panel p-4"><h2>Set up subject lessons and teachers</h2><p>Choose a session, then enter a subject, weekday and lesson time. Only qualified teachers from {{ $classGroup->program }} who are available at that time can be selected.</p>
            <div class="d-flex gap-2 flex-wrap">@foreach($classGroup->schoolClasses as $cohort)<a class="btn btn-primary" href="{{ route('timetables.lessons.create', ['school_class_id'=>$cohort->id]) }}">Add {{ $cohort->session }} lesson</a><a class="btn btn-outline-secondary" href="{{ route('timetables.index', ['view'=>'students','class'=>$cohort->id]) }}">View {{ $cohort->session }} schedule</a>@endforeach</div>
        </section>
    </div>
    @endif
    <div class="col-xl-4">
        <section class="panel h-100">
            <div class="panel-header"><div><h2>Study sessions</h2><p>Standard hours for this program</p></div></div>
            <div class="panel-body session-list">
                @foreach($classGroup->sessions as $session)
                    <div><span class="session-symbol"><i class="bi bi-clock" aria-hidden="true"></i></span><span><strong>{{ $session->session }}</strong><small>{{ substr((string) $session->starts_at, 0, 5) }}–{{ substr((string) $session->ends_at, 0, 5) }} · Monday–Friday</small></span></div>
                @endforeach
            </div>
        </section>
    </div>
    @endif
    <div class="{{ $weekend ? 'col-12' : 'col-xl-8' }}">
        <section class="panel h-100">
            <div class="panel-header"><div><h2>Classroom assignments</h2><p>Rooms can change by session and weekday.</p></div>@if(auth()->user()->role === 'administrator')<a class="btn btn-sm btn-primary" href="{{ route('classroom-bookings.create', ['class_group_id' => $classGroup->id]) }}">Assign classroom</a>@endif</div>
            <div class="table-responsive"><table class="table"><thead><tr><th>Day</th><th>{{ __('Session') }}</th><th>{{ __('Room') }}</th><th>{{ __('Time') }}</th><th>{{ __('Teacher') }}</th><th>Action</th></tr></thead><tbody>
                @forelse($classGroup->bookings as $booking)
                    <tr><td>{{ $booking->day_of_week }}</td><td>{{ $booking->classSession?->session }}</td><td><a href="{{ route('classrooms.show', $booking->classroom) }}">{{ $booking->classroom->room_number }}</a></td><td>{{ substr((string) $booking->starts_at, 0, 5) }}–{{ substr((string) $booking->ends_at, 0, 5) }}</td><td>{{ $booking->teacher?->name ?? $classGroup->teacher?->name ?? 'Unassigned' }}</td><td><a class="btn btn-sm btn-outline-secondary" href="{{ route('classrooms.show', $booking->classroom) }}#reservation-{{ $booking->id }}">View Lessons</a>@if(auth()->user()->role === 'administrator')<a class="btn btn-sm btn-light" href="{{ route('classroom-bookings.edit', $booking) }}" aria-label="Edit booking"><i class="bi bi-pencil" aria-hidden="true"></i></a>@else<span class="text-secondary">View only</span>@endif</td></tr>
                @empty<tr><td colspan="6"><div class="empty-state py-4">No classrooms assigned yet.</div></td></tr>@endforelse
            </tbody></table></div>
        </section>
    </div>
</div>
@endsection
