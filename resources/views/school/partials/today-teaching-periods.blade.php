@php
    $isSchedulePreview = isset($teachingScheduleDate);
    $scheduleDate = $teachingScheduleDate ?? today();
    $classForPeriod = fn ($period) => $period->schoolClass ?? $period->subject?->schoolClass;
    $sessionForPeriod = function ($period) use ($classForPeriod) {
        $start = substr($period->starts_at, 0, 5);
        return match (true) {
            $start < '12:00' => 'Morning',
            $start >= '17:00' => 'Evening',
            $start >= '16:30' && $classForPeriod($period)?->session === 'Evening' => 'Evening',
            default => 'Afternoon',
        };
    };
    $programsForPeriods = fn ($periods) => $periods->toBase()->map(fn ($period) => $classForPeriod($period)?->program)->filter()->unique()->values();
    $sessionAssignments = collect($assignedSessionPrograms ?? []);
    $displayPeriods = $todayTeachingPeriods->concat($sessionAssignments->pluck('classLessons')->flatten(1))
        ->unique('id')->sortBy('starts_at')->values();
    $weekendWithoutPeriods = $scheduleDate->isWeekend() && $displayPeriods->isEmpty();
    $schedulePrograms = $programsForPeriods($displayPeriods)->merge($sessionAssignments->pluck('program'))->unique();
    $sessionPrograms = $displayPeriods->groupBy($sessionForPeriod)->map($programsForPeriods);
    $pendingSessions = $sessionAssignments->reject(fn ($assignment) => $assignment['classLessons']->isNotEmpty() || $todayTeachingPeriods->contains(
        fn ($period) => $classForPeriod($period)?->program === $assignment['program']
            && $sessionForPeriod($period) === $assignment['session']
            && ($assignment['start'] === null || (substr($period->starts_at, 0, 5) < $assignment['end'] && substr($period->ends_at, 0, 5) > $assignment['start']))
    ));
    $plannerClasses = $displayPeriods->toBase()->map($classForPeriod)->filter()->unique('id');
    $firstSession = $displayPeriods->isNotEmpty() ? $sessionForPeriod($displayPeriods->first()) : null;
@endphp
<section class="h-100 teacher-schedule-panel" aria-labelledby="today-teaching-periods-title">
    <header class="study-head">
        <a class="study-title" id="today-teaching-periods-title" href="{{ route('teachers.schedule', auth()->id()) }}" title="{{ __('Full schedule') }}">
            <i class="bi bi-calendar3"></i>{{ $isSchedulePreview ? __('Teaching schedule') : __('Today’s Schedule') }}
        </a>
        @if($firstSession)
            <span data-study-session><i class="bi {{ $firstSession === 'Evening' ? 'bi-moon-fill' : 'bi-sun-fill' }}"></i> <b>{{ __($firstSession) }}</b> {{ __('Session') }}</span>
        @endif
        @if($plannerClasses->isNotEmpty())
            <select data-teaching-picker aria-label="{{ __('Class') }}">
                <option value="">{{ __('All classes') }}</option>
                @foreach($plannerClasses as $option)
                    <option value="{{ $option->id }}">{{ trim($option->name.' '.$option->section) }}</option>
                @endforeach
            </select>
        @endif
    </header>
    <div class="{{ $isSchedulePreview ? 'small' : 'visually-hidden' }}">
        {{ __('Today’s teaching schedule') }} · {{ $scheduleDate->translatedFormat('l, F j, Y') }}
        @if(!$weekendWithoutPeriods)
            @foreach($schedulePrograms as $program)
                {{ __(':program program', ['program' => __($program)]) }}
            @endforeach
        @endif
    </div>
    @if($todayTeacherExcuse)
        <div class="teaching-schedule-note" role="status">
            <strong>{{ __('Excused today') }}</strong>
            @if($todayTeacherExcuse->notes)<span>· {{ $todayTeacherExcuse->notes }}</span>@endif
        </div>
    @endif
    @if($weekendWithoutPeriods && !$todayTeacherExcuse)
        @include('school.partials.teaching-weekend', ['sunday' => $scheduleDate->isSunday()])
    @elseif($displayPeriods->isEmpty())
        <p class="empty-state p-3 mb-0">{{ $isSchedulePreview ? __('You have no teaching periods scheduled for this date.') : __('You have no teaching periods scheduled today.') }}</p>
    @else
        @php
            $schoolTime = now()->format('H:i:s');
            $withSeconds = fn ($time) => strlen($time) === 5 ? $time.':00' : $time;
            $currentPeriods = $isSchedulePreview || $todayTeacherExcuse ? collect() : $todayTeachingPeriods->filter(fn ($period) => $withSeconds($period->starts_at) <= $schoolTime && $schoolTime < $withSeconds($period->ends_at));
            $nextPeriod = $isSchedulePreview || $todayTeacherExcuse ? null : $todayTeachingPeriods->first(fn ($period) => $withSeconds($period->starts_at) > $schoolTime);
            $featuredPeriods = $currentPeriods->isNotEmpty() ? $currentPeriods : collect([$nextPeriod])->filter();
        @endphp
        @if($featuredPeriods->isNotEmpty())
        <div class="visually-hidden" aria-live="polite">
            @foreach($featuredPeriods as $featured)
                @php
                    $featuredClass = $featured->schoolClass ?? $featured->subject?->schoolClass;
                    $featuredRoom = $featured->classroom?->room_number ?: $featured->room;
                @endphp
                <div>
                    <strong>{{ $currentPeriods->isNotEmpty() ? __('Teaching now') : __('Up next') }}</strong>
                    <span>· {{ substr($featured->starts_at, 0, 5) }}–{{ substr($featured->ends_at, 0, 5) }}</span>
                    @if($featuredClass)<span>· {{ trim($featuredClass->name.' '.$featuredClass->section) }}</span>@endif
                    @if($featured->subject)<span>· {{ $featured->subject->name }}</span>@endif
                    @if($featuredRoom)<span>· {{ preg_match('/^room\s/i', $featuredRoom) ? $featuredRoom : __('Room :room', ['room' => $featuredRoom]) }}</span>@endif
                </div>
            @endforeach
        </div>
        @endif
        <ul class="study-list">
                    @foreach($displayPeriods as $period)
                        @php
                            $class = $classForPeriod($period);
                            $room = $period->classroom;
                            $building = $room?->buildingRecord?->name ?: $room?->building;
                            $start = substr($period->starts_at, 0, 5);
                            $session = $sessionForPeriod($period);
                            $isPersonalPeriod = $todayTeachingPeriods->contains('id', $period->id);
                        @endphp
                        <li data-teaching-class="{{ $class?->id }}" data-session="{{ __($session) }}" data-evening="{{ (int) ($session === 'Evening') }}" @class([
                            'teaching-period-current' => $currentPeriods->contains($period),
                            'teaching-period-next' => $nextPeriod?->id === $period->id,
                        ])>
                            <time>
                                <span class="visually-hidden"><span aria-hidden="true">{{ match ($session) { 'Morning' => '🌅', 'Afternoon' => '☀️', 'Evening' => '🌙' } }}</span>{{ __($session) }}
                                    {{ $isPersonalPeriod ? __('Period :number', ['number' => $loop->iteration]) : __('Class timetable') }}
                                </span>
                                {{ $start }}–{{ substr($period->ends_at, 0, 5) }}
                            </time>
                            <span class="study-icon" aria-hidden="true"><i class="bi {{ str_contains(strtolower($period->subject?->name ?? ''), 'math') ? 'bi-calculator' : 'bi-book' }}"></i></span>
                            <span>
                                <strong>{{ $class ? trim($class->name.' '.$class->section) : __('Class not assigned') }}</strong>
                                @if(!$isPersonalPeriod)
                                    <small class="d-block text-secondary">{{ __('Teacher') }}: {{ $period->teacher?->name ?? __('Unassigned') }}</small>
                                @endif
                                @if($class?->program && $sessionPrograms[$session]->count() > 1)
                                    <span class="teacher-schedule-program ms-1">{{ __($class->program) }}</span>
                                @endif
                                <small>{{ $period->subject?->name }}</small>
                                @if($currentPeriods->contains($period))
                                    <span class="badge text-bg-primary mt-1">{{ __('Now') }}</span>
                                @elseif($nextPeriod?->id === $period->id)
                                    <span class="badge text-bg-light mt-1">{{ __('Next') }}</span>
                                @elseif(!$isSchedulePreview && !$todayTeacherExcuse && $schoolTime >= $withSeconds($period->ends_at))
                                    <span class="badge rounded-pill text-bg-success mt-1"><i class="bi bi-check-circle" aria-hidden="true"></i> {{ __('Finished') }}</span>
                                @endif
                                @if($class && !$isSchedulePreview && $isPersonalPeriod)
                                    <a class="text-link" href="{{ route('dashboard', array_merge(request()->only(['date', 'session', 'attendance_scope']), ['class_attendance_date' => today()->toDateString(), 'class_attendance_period' => $period->id])) }}#class-attendance-roster">{{ __('Attendance') }}</a>
                                @endif
                            </span>
                            <span class="study-room"><i class="bi bi-geo-alt"></i>
                                <strong>{{ $room?->room_number ?: ($period->room ?: __('Room not assigned')) }}</strong>
                                <small class="d-block text-secondary">{{ $building ?: __('Building not assigned') }}</small>
                            </span>
                        </li>
                    @endforeach
        </ul>
    @endif
    @foreach($weekendWithoutPeriods ? [] : $pendingSessions as $assignment)
        <div class="teacher-schedule-unscheduled">
            <strong><i class="bi bi-clock me-1" aria-hidden="true"></i>{{ $assignment['label'] }}</strong>
            <span class="teacher-schedule-program">{{ __(':program program', ['program' => __($assignment['program'])]) }}</span>
            @if($assignment['start'])
                <span class="text-nowrap">{{ $assignment['start'] }}–{{ $assignment['end'] }}</span>
            @endif
            <span>{{ $assignment['status'] }}</span>
        </div>
    @endforeach
</section>
