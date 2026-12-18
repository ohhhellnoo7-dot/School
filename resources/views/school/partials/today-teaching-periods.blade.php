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
@endphp
<section class="panel h-100 teacher-schedule-panel" aria-labelledby="today-teaching-periods-title">
    <div class="panel-header">
        <div class="teacher-schedule-heading">
            <span class="teacher-schedule-icon" aria-hidden="true"><i class="bi bi-calendar2-check"></i></span>
            <div>
                <h2 id="today-teaching-periods-title">{{ $isSchedulePreview ? __('Teaching schedule') : __('Today’s teaching schedule') }}</h2>
                <p>{{ $scheduleDate->translatedFormat('l, F j, Y') }}</p>
                @if(!$weekendWithoutPeriods && $schedulePrograms->isNotEmpty())
                    <div class="teacher-schedule-programs" aria-label="{{ __('Teaching programs') }}">
                        @foreach($schedulePrograms as $program)
                            <span class="teacher-schedule-program"><i class="bi bi-book" aria-hidden="true"></i> {{ __(':program program', ['program' => __($program)]) }}</span>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
        <a class="text-link" href="{{ route('teachers.schedule', auth()->id()) }}">{{ __('Full schedule') }} <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></a>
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
        @unless($isSchedulePreview || $todayTeacherExcuse)
        <div class="teaching-schedule-note" aria-live="polite">
            @forelse($featuredPeriods as $featured)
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
            @empty
                <strong>{{ __('No more teaching periods today.') }}</strong>
            @endforelse
        </div>
        @endunless
        <div class="table-responsive" role="region" aria-labelledby="today-teaching-periods-title" tabindex="0">
            <table class="table mb-0">
                <thead><tr>
                    <th scope="col">{{ __('Period') }}</th>
                    <th scope="col">{{ __('Class and subject') }}</th>
                    <th scope="col">{{ __('Classroom and building') }}</th>
                </tr></thead>
                <tbody>
                    @php
                        $previousSession = null;
                    @endphp
                    @foreach($displayPeriods as $period)
                        @php
                            $class = $classForPeriod($period);
                            $room = $period->classroom;
                            $building = $room?->buildingRecord?->name ?: $room?->building;
                            $start = substr($period->starts_at, 0, 5);
                            $session = $sessionForPeriod($period);
                            $isPersonalPeriod = $todayTeachingPeriods->contains('id', $period->id);
                        @endphp
                        @if($session !== $previousSession)
                            <tr class="lesson-band lesson-{{ strtolower($session) }}">
                                <th colspan="3" class="bg-body-tertiary fw-semibold">
                                    <span class="me-1" aria-hidden="true">{{ match ($session) { 'Morning' => '🌅', 'Afternoon' => '☀️', 'Evening' => '🌙' } }}</span>{{ __($session) }}
                                    @foreach($sessionPrograms[$session] as $program)
                                        <span class="teacher-schedule-program ms-1">{{ __($program) }}</span>
                                    @endforeach
                                </th>
                            </tr>
                            @php
                                $previousSession = $session;
                            @endphp
                        @endif
                        <tr @class([
                            'teaching-period-current' => $currentPeriods->contains($period),
                            'teaching-period-next' => $nextPeriod?->id === $period->id,
                        ])>
                            <th scope="row">
                                <span @class(['visually-hidden' => $isPersonalPeriod])>{{ $isPersonalPeriod ? __('Period :number', ['number' => $loop->iteration]) : __('Class timetable') }}</span>
                                <small class="d-block fw-normal text-secondary text-nowrap">{{ $start }}–{{ substr($period->ends_at, 0, 5) }}</small>
                                @if($currentPeriods->contains($period))
                                    <span class="badge text-bg-primary mt-1">{{ __('Now') }}</span>
                                @elseif($nextPeriod?->id === $period->id)
                                    <span class="badge text-bg-light mt-1">{{ __('Next') }}</span>
                                @elseif(!$isSchedulePreview && !$todayTeacherExcuse && $schoolTime >= $withSeconds($period->ends_at))
                                    <span class="badge rounded-pill text-bg-success mt-1"><i class="bi bi-check-circle" aria-hidden="true"></i> {{ __('Finished') }}</span>
                                @endif
                            </th>
                            <td>
                                <strong>{{ $class ? trim($class->name.' '.$class->section) : __('Class not assigned') }}</strong>
                                @if(!$isPersonalPeriod)
                                    <small class="d-block text-secondary">{{ __('Teacher') }}: {{ $period->teacher?->name ?? __('Unassigned') }}</small>
                                @endif
                                @if($class?->program && $sessionPrograms[$session]->count() > 1)
                                    <span class="teacher-schedule-program ms-1">{{ __($class->program) }}</span>
                                @endif
                                @if($period->subject)
                                    <small class="d-flex align-items-center gap-2 text-secondary">
                                        <span class="text-primary">@include('school.partials.subject-icon', ['name' => $period->subject->name])</span>
                                        <span>{{ $scheduleDate->isWeekend() ? __('Subject: :name', ['name' => $period->subject->name]) : $period->subject->name }}</span>
                                    </small>
                                @endif
                                @if($class && !$isSchedulePreview && $isPersonalPeriod)
                                    <a class="text-link" href="{{ route('dashboard', array_merge(request()->only(['date', 'session', 'attendance_scope']), ['class_attendance_date' => today()->toDateString(), 'class_attendance_period' => $period->id])) }}#class-attendance-roster">{{ __('Attendance') }}</a>
                                @endif
                            </td>
                            <td>
                                <strong>{{ $room?->room_number ?: ($period->room ?: __('Room not assigned')) }}</strong>
                                <small class="d-block text-secondary">{{ $building ?: __('Building not assigned') }}</small>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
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
