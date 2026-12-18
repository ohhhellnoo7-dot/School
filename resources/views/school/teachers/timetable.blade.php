@extends('school.layout')
@section('title', $teacher->name.' · '.__('Teacher schedule'))
@section('exam-notifications')
<a class="btn plan-alert" href="{{ route('dashboard', ['section' => 'announcements']) }}" aria-label="{{ __('Announcements') }}"><i class="bi bi-bell-fill"></i></a>
@endsection
@section('content')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/teacher-schedule.css') }}?v={{ filemtime(public_path('css/teacher-schedule.css')) }}">
@endpush
<div id="teacher-plan">
<header class="plan-hero">
    <div class="plan-profile">
        @include('school.partials.avatar', ['person' => $teacher, 'teacherIcon' => true, 'size' => 82])
        <div><h1>{{ $teacher->name }} <i class="bi bi-patch-check-fill" aria-hidden="true"></i></h1>{{ __('Teacher') }} · {{ __($teacher->program ?: 'Khmer') }}</div>
    </div>
    <nav class="d-flex flex-wrap gap-2 d-print-none">
        <a class="btn btn-primary" href="#plan-week"><i class="bi bi-calendar3"></i>{{ __('My Timetable') }}</a>
        <a class="btn btn-outline-secondary" href="#plan-load"><i class="bi bi-layers"></i>{{ __('Teaching Load') }}</a>
        <a class="btn btn-outline-secondary" href="{{ route('teacher-attendance.index') }}"><i class="bi bi-calendar2-check"></i>{{ __('Attendance Schedule') }}</a>
    </nav>
</header>
@if(auth()->user()->role === 'administrator')
<div class="d-flex flex-wrap gap-2 mb-3 d-print-none">
    <a class="btn btn-outline-secondary" href="{{ route('modules.index', 'teachers') }}">{{ __('Back to teachers') }}</a>
<form method="post" action="{{ route('teacher-management.schedules.preview', $teacher) }}">@csrf<button class="btn btn-primary">{{ __($breaks->isEmpty() ? 'Generate Schedule' : 'Regenerate Schedule') }}</button></form>
<a class="btn btn-outline-secondary" href="{{ route('teacher-management.show', $teacher) }}">{{ __('Edit Schedule') }}</a>
</div>
@endif
<section class="plan-box plan-filter d-print-none">
<div class="filter-heading">
    <i class="bi bi-funnel"></i>
    <div><h2>{{ __('Filter Timetable') }}</h2>{{ __('Find and customize your teaching schedule.') }}</div>
</div>
<label for="schedule-teacher" class="form-label">{{ __('Teacher') }}</label><i class="field-icon bi bi-person"></i><select id="schedule-teacher" class="form-select" onchange="window.location.assign(this.value)">@foreach($scheduleTeachers as $t)<option value="{{ route('teachers.schedule', $t) }}" @selected($t->id === $teacher->id)>{{ $t->name }}</option>@endforeach</select>
<form method="get" class="plan-fields">
<div><label for="schedule-program" class="form-label">{{ __('Program') }}</label><i class="field-icon bi bi-layers"></i><select id="schedule-program" name="program" class="form-select" onchange="this.form.submit()"><option value="">{{ __('All programs') }}</option>@foreach($programs as $program)<option value="{{ $program }}" @selected(request('program') === $program)>{{ __($program) }}</option>@endforeach</select></div>
<div><label for="schedule-grade" class="form-label">{{ __('Grade') }}</label><i class="field-icon bi bi-mortarboard"></i><select id="schedule-grade" name="grade" class="form-select"><option value="">{{ __('All grades') }}</option>@foreach($filterClasses->pluck('name')->unique() as $grade)<option @selected(request('grade') === $grade)>{{ $grade }}</option>@endforeach</select></div>
<div><label for="schedule-class" class="form-label">{{ __('Class') }}</label><i class="field-icon bi bi-people"></i><select id="schedule-class" name="class" class="form-select"><option value="">{{ __('All classes') }}</option>@foreach($filterClasses as $c)<option value="{{ $c->id }}" @selected((int)request('class') === $c->id)>{{ $c->label }}</option>@endforeach</select></div>
<div><label for="schedule-subject" class="form-label">{{ __('Subject') }}</label><i class="field-icon bi bi-book"></i><select id="schedule-subject" name="subject" class="form-select"><option value="">{{ __('All subjects') }}</option>@foreach($filterSubjects as $s)<option value="{{ $s->id }}" @selected((int)request('subject') === $s->id)>{{ $s->name }} · {{ $s->schoolClass?->label }}</option>@endforeach</select></div>
<div><label for="schedule-session" class="form-label">{{ __('Session') }}</label><i class="field-icon bi bi-calendar3"></i><select id="schedule-session" name="session" class="form-select"><option value="">{{ __('All sessions') }}</option>@foreach($scheduleSessions->keys() as $session)<option @selected(request('session') === $session)>{{ __($session) }}</option>@endforeach</select></div>
<div class="plan-actions d-flex flex-wrap gap-2">
    <button class="btn btn-primary"><i class="bi bi-search"></i> {{ __('Search') }}</button>
    <a href="{{ route('teachers.schedule', $teacher) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-clockwise"></i> {{ __('Reset') }}</a>
    <button type="button" class="btn btn-outline-secondary ms-auto" aria-label="{{ __('Print Schedule') }}" onclick="window.print()"><i class="bi bi-printer"></i> {{ __('Print') }}</button>
</div>
</form></section>
<section class="plan-box" id="plan-load" aria-label="{{ __('Teacher workload') }}">
<?php $monday = now()->startOfWeek(1); ?>
<div class="load-heading">
    <h2><i class="bi bi-calendar3"></i>{{ __('Current Availability') }}</h2>
    <span><i class="bi bi-calendar3"></i>{{ $monday->format('M j') }} – {{ $monday->copy()->addDays(6)->format('M j, Y') }}</span>
</div>
<?php $activity = $service->availability($teacher); ?>
<?php
    $assigned = $workload['classes'];
    $workingDays = $periods->where('unavailable', false)->pluck('weekday')->merge($lessons->pluck('day'))->unique();
    $facts = [
        [
            ['person', 'Teacher', $teacher->name],
            ['book', 'Subjects', $workload['subjects']->join(', ')],
            ['calendar3', 'Total Classes', $assigned->count().' '.__('classes')],
            ['clock', 'Teaching Hours', intdiv(round($workload['weekly'] * 60), 60).'h '.sprintf('%02d', round($workload['weekly'] * 60) % 60).'m'],
        ], [
            ['calendar2-week', 'Working Days', collect($service::ALL_DAYS)->intersect($workingDays)->map(fn ($day) => mb_substr(__($day), 0, 3))->join(', ')],
            ['clock', 'Daily Schedule', $workingSessions->map(fn ($hours) => implode('–', $hours))->join("\n")],
            ['layers', 'Program', $assigned->pluck('program')->filter()->unique()->join(', ') ?: $teacher->program],
            ['mortarboard', 'Grades', $assigned->pluck('name')->unique()->join(', ')],
        ],
    ];
?>
<div class="plan-facts">
    <dl>
        @foreach($facts[0] as [$icon, $label, $value])
            <dt><i class="bi bi-{{ $icon }}"></i>{{ __($label) }}</dt>
            <dd>{{ $value ?: __('Not assigned') }}</dd>
        @endforeach
    </dl>
    @foreach($facts[1] as [$icon, $label, $value])
        <article class="plan-metric">
            <i class="bi bi-{{ $icon }}"></i>
            <strong>{{ __($label) }}</strong>
            <span>{{ $value ?: __('Not assigned') }}</span>
        </article>
    @endforeach
</div>
<details id="plan-hours"><summary>{{ __('Current availability:') }} <span data-live-summary>{{ __($activity['status']) }}</span><i class="bi bi-chevron-down"></i></summary>
<div data-teacher-live data-refresh-error="{{ __('Refresh unavailable') }}" data-endpoint="{{ route('teachers.schedule.status', $teacher) }}"><p><i class="bi bi-calendar3"></i><strong>{{ __('Current availability:') }}</strong> <span data-teacher-status>{{ __($activity['status']) }}</span> · <span data-teacher-time>{{ $activity['time'] }}</span></p><p><i class="bi bi-clock"></i>{{ __('Current:') }} <span data-teacher-current>{{ $activity['current'] }}</span></p><p><i class="bi bi-arrow-right-circle"></i>{{ __('Next:') }} <span data-teacher-next>{{ $activity['next'] }}</span></p></div>
<p>{{ __('Teaching Hours:') }} {{ $workload['weekly'] }} / {{ $workload['limit'] }} · {{ __('Designated Free Periods:') }} <strong>{{ $breaks->count() }} / {{ app(\App\Services\TeacherManagementService::class)->requiredBreaks($teacher) }}</strong> · {{ __($workload['status']) }}</p>
<section class="teacher-working-sessions mb-3" aria-label="{{ __('Working sessions') }}">
    <strong>{{ __('Works in:') }}</strong>
    @forelse($workingSessions as $workingSession => [$workingStart, $workingEnd])
        <span class="teacher-session-badge teacher-session-{{ strtolower($workingSession) }}"><i class="bi bi-{{ ['Morning' => 'sunrise', 'Afternoon' => 'sun', 'Evening' => 'moon-stars'][$workingSession] }}" aria-hidden="true"></i> {{ __($workingSession) }} <span>{{ $workingStart }}&ndash;{{ $workingEnd }}</span></span>
    @empty
        <span class="text-secondary">{{ __('No working sessions assigned yet.') }}</span>
    @endforelse
</section>

<p class="mb-0">{{ __('Assigned Classes:') }} {{ $workload['classes']->map(fn ($c) => $c->label)->join(', ') ?: __('Not assigned') }}</p>
</details></section>

<section class="plan-box" id="plan-week">
<div class="plan-toolbar">
<h2><i class="bi bi-calendar-week"></i>{{ __('Weekly Timetable') }}</h2>

<div data-monday="{{ $monday->toDateString() }}">
<button class="btn btn-outline-secondary d-print-none" data-step="-1" aria-label="{{ __('Previous') }}">‹</button>
<i class="bi bi-calendar3"></i> <span data-range>{{ $monday->format('M j') }} – {{ $monday->copy()->addDays(4)->format('M j, Y') }}</span>
<button class="btn btn-outline-secondary d-print-none" data-step="1" aria-label="{{ __('Next') }}">›</button>
</div>
<div class="btn-group d-print-none">
@foreach(['Week','Day','List'] as $mode)
<button class="btn {{ $mode === 'Week' ? 'btn-primary' : 'btn-outline-secondary' }}" data-mode="{{ $mode }}" aria-pressed="{{ $mode === 'Week' ? 'true' : 'false' }}">{{ __($mode) }}</button>
@endforeach
</div>
</div>
@include('school.teachers.weekly-grid', ['showPlanDates' => true])
</section>
<details class="mt-4"><summary>{{ __('Session lesson details') }}</summary>
@php
    // Teacher breaks are independent of the class relaxation entries.
    $sessions = $scheduleSessions->filter(fn ($hours, $session) => ! request()->filled('session') || request('session') === $session);
    $sessionStyles = [
        'Morning' => ['warning', 'sunrise'],
        'Afternoon' => ['info', 'sun'],
        'Evening' => ['primary', 'moon-stars'],
    ];
@endphp
<section class="panel p-3 mb-4">
    <p>{{ __('Teaching:') }} {{ $workload['weekly'] }} / {{ $workload['limit'] }} {{ __('hours') }} · {{ __('Breaks:') }} {{ $workload['breaks'] }} / {{ app(\App\Services\TeacherManagementService::class)->requiredBreaks($teacher) }} {{ __('hours') }} · {{ __($workload['status']) }}</p>
    @if($teacherBreaks->isNotEmpty())<div class="mb-3"><strong>{{ __('Scheduled teacher breaks') }}</strong><ul>@foreach($teacherBreaks as $break)<li>{{ __($break->weekday) }} · {{ substr($break->start_time, 0, 5) }}–{{ substr($break->end_time, 0, 5) }} · {{ __('BREAK TIME') }} · {{ __('1 HOUR') }}</li>@endforeach</ul></div>@endif
    <strong>{{ __('View a session') }}</strong>
    <nav class="d-flex flex-wrap gap-2 mt-2" aria-label="{{ __('Schedule sessions') }}">
        @foreach($sessions as $session => [$start, $end])
            <a class="btn btn-outline-secondary" href="#schedule-{{ strtolower($session) }}">
                <i class="bi bi-{{ $sessionStyles[$session][1] }} me-1" aria-hidden="true"></i>{{ __($session) }}
            </a>
        @endforeach
    </nav>
    <p class="small text-secondary mt-3 mb-0">{{ __('Scheduled subjects:') }} {{ $slots->flatten()->pluck('subject.name')->unique()->join(', ') ?: __('Not assigned') }}</p>
</section>
@foreach($sessions as $session => [$start, $end])
    @php
        [$color, $icon] = $sessionStyles[$session];
        // Use lesson times: legacy classes can contain more than one session.
        $sessionSlots = $slots->map(fn ($daily) => $daily->filter(fn ($slot) =>
            substr($slot->starts_at, 0, 5) >= $start && substr($slot->starts_at, 0, 5) < $end
        )->sortBy('starts_at'));
    @endphp
    <section id="schedule-{{ strtolower($session) }}" class="panel mb-4 border-top border-4 border-{{ $color }}" aria-labelledby="heading-{{ strtolower($session) }}" style="scroll-margin-top: 1rem">
        <div class="panel-header flex-wrap gap-2">
            <h2 id="heading-{{ strtolower($session) }}"><i class="bi bi-{{ $icon }} me-2" aria-hidden="true"></i>{{ __($session) }}</h2>
            <span class="small text-secondary">{{ \Carbon\Carbon::parse($start)->format('g:i A') }} – {{ \Carbon\Carbon::parse($end)->format('g:i A') }} · {{ $sessionSlots->flatten()->count() }} {{ __('lessons / week') }}</span>
        </div>
        <div class="p-3">
            <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 row-cols-xxl-5 g-3">
                @foreach(\App\Support\TeacherTimetable::DAYS as $day)
                    <div class="col">
                        <div class="h-100 border rounded p-3">
                            <h3 class="h6 border-bottom pb-2 mb-3">{{ __($day) }}</h3>
                            @forelse($sessionSlots->get($day, collect()) as $slot)
                                <article class="mb-3">
                                    <div class="small fw-semibold mb-2"><i class="bi bi-clock me-1" aria-hidden="true"></i>{{ \Carbon\Carbon::parse($slot->starts_at)->format('g:i A') }} – {{ \Carbon\Carbon::parse($slot->ends_at)->format('g:i A') }}</div>
                                    <h4 class="h6 mb-1">{{ $slot->subject->name }}</h4>
                                    <a class="small d-block" href="{{ route('classes.timetable', $slot->subject->school_class_id) }}">{{ $slot->subject->schoolClass->label }}</a>
                                    <div class="small text-secondary mt-1"><i class="bi bi-geo-alt me-1" aria-hidden="true"></i>{{ __('Room:') }} {{ $slot->room ?: __('Not assigned') }}</div>
                                </article>
                            @empty
                                <p class="small text-secondary mb-0">{{ __('No :session lessons.', ['session' => __($session)]) }}</p>
                            @endforelse
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>
@endforeach
</details>
</div>
@endsection
@push('scripts')<script src="{{ asset('js/teacher-plan.js') }}" defer></script>@endpush
@push('scripts')<script src="{{ asset('js/teacher-lesson-status.js') }}" defer></script>@endpush
