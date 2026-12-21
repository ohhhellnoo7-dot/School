@php
    $detailClass = $view === 'students' ? $classes->firstWhere('id', $selected) : null;
    $detailRooms = $view === 'classrooms'
        ? $rooms->where('id', $selected)
        : $lessons->pluck('classroom')->filter()->unique('id');
    $detailRooms->each(fn ($room) => $room->loadMissing('buildingRecord'));
    $detailBuildings = $detailRooms->map(fn ($room) => $room->buildingRecord?->name ?: $room->building)->filter()->unique();
    $roomsBySession = $view === 'teachers'
        ? $lessons->filter(fn ($lesson) => $lesson->classroom)
            ->groupBy(fn ($lesson) => $eveningLabels[substr($lesson->starts_at, 0, 5)] ?? $lesson->schoolClass?->session
                ?: match (true) {
                    $lesson->starts_at < '12:00' => 'Morning',
                    $lesson->starts_at < '17:00' => 'Afternoon',
                    default => 'Evening',
                })
            ->map(fn ($sessionLessons) => $sessionLessons->pluck('classroom.room_number')->filter()->unique()->join(', '))
        : collect();
@endphp
<dl class="timetable-schedule-details" aria-label="{{ __('Schedule details') }}">
    @if($detailClass)
        @if(auth()->user()->role === 'parent' && $classes->count() > 1)
            <div><dt><label for="parent-timetable-class">{{ __('Class') }}</label></dt><dd>
                <form method="get" action="{{ route('timetables.index') }}" data-parent-cohort>
                    <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                    @if($selectedChild)<input type="hidden" name="child" value="{{ $selectedChild->id }}">@endif
                    <select class="form-select" id="parent-timetable-class" name="class">
                        @foreach($classes as $class)
                            <option value="{{ $class->id }}" @selected($class->id === $selected)>{{ $class->label }}</option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="btn btn-sm btn-outline-primary">{{ __('View schedule') }}</button></noscript>
                </form>
            </dd></div>
        @else
            <div><dt>{{ __('Class') }}</dt><dd>{{ collect([$detailClass->name, $detailClass->section])->filter()->join(' · ') }}</dd></div>
        @endif
        @unless(auth()->user()->role === 'parent')
            @if($selectedStudent ?? null)
                <div><dt>{{ __('Student name') }}</dt><dd>{{ $selectedStudent->name }}</dd></div>
            @endif
            <div><dt>{{ __('Grade') }}</dt><dd>{{ $detailClass->classGroup?->grade ?: __('Not set') }}</dd></div>
        @endunless
        <div><dt>{{ __('Program / Session') }}</dt><dd>{{ __($detailClass->program) }} · {{ $detailClass->session === 'Evening' && !empty($eveningLabels) ? (in_array(request('session'), $eveningLabels) ? __(request('session')) : __('Evening 1 & 2')) : __($detailClass->session) }}</dd></div>
    @elseif($view === 'teachers' && ($detailTeacher = $teachers->firstWhere('id', $selected)))
        <div><dt>{{ __('Teacher') }}</dt><dd>{{ $detailTeacher->name }}</dd></div>
    @endif
    <div>
        <dt>{{ __('Classroom') }}</dt>
        <dd>
            @if($roomsBySession->isNotEmpty())
                @foreach(['Morning', 'Afternoon', 'Evening', 'Evening 1', 'Evening 2'] as $session)
                    @if($roomNumbers = $roomsBySession->get($session))
                        <span class="d-block"><span class="text-secondary">{{ __($session) }}</span> &middot; {{ $roomNumbers }}</span>
                    @endif
                @endforeach
            @else
                {{ $detailRooms->pluck('room_number')->join(', ') ?: __('Not assigned') }}
            @endif
        </dd>
    </div>
    @if($view === 'classrooms')
        @php
            $roomGrades = $lessons->map(fn ($lesson) => $lesson->schoolClass?->timetableGrade())->filter()->unique()->sort();
            $roomWeeks = collect([
                'Weekday' => \App\Services\TeacherManagementService::DAYS,
                'Weekend' => \App\Services\TeacherManagementService::WEEKEND_DAYS,
            ])->filter(fn ($days) => $lessons->whereIn('day', $days)->isNotEmpty())->keys();
            $roomSessions = $lessons->map(fn ($lesson) => $eveningLabels[substr($lesson->starts_at, 0, 5)] ?? $lesson->schoolClass?->session)
                ->filter()->unique()->sortBy(fn ($session) => match ($session) {
                    'Morning' => 0, 'Afternoon' => 1, 'Evening', 'Evening 1' => 2, default => 3,
                });
        @endphp
        <div><dt>{{ __('Grade') }}</dt><dd>{{ $roomGrades->join(', ') ?: __('Not set') }}</dd></div>
        <div><dt>{{ __('Session') }}</dt><dd>{{ $roomSessions->map(fn ($session) => __($session))->join(', ') ?: __('Not set') }}</dd></div>
        <div><dt>{{ __('Week') }}</dt><dd>{{ $roomWeeks->map(fn ($week) => __($week))->join(', ') ?: __('Not set') }}</dd></div>
        @php($roomPrograms = $lessons->pluck('schoolClass.program')->filter()->unique()->sort())
        <div><dt>{{ __('Program') }}</dt><dd>{{ $roomPrograms->map(fn ($program) => __($program))->join(', ') ?: __('Not set') }}</dd></div>
    @endif
    <div><dt>{{ __('Building') }}</dt><dd>{{ $detailBuildings->join(', ') ?: __('Not assigned') }}</dd></div>
    @if($weeklyTeachingMinutes !== null)
        <div>
            <dt>{{ __('Weekly teaching hours') }}</dt>
            <dd>
                @if($weeklyTeachingMinutes % 60)
                    {{ __(':hours h :minutes min', ['hours' => intdiv($weeklyTeachingMinutes, 60), 'minutes' => $weeklyTeachingMinutes % 60]) }}
                @else
                    {{ __(':hours h', ['hours' => intdiv($weeklyTeachingMinutes, 60)]) }}
                @endif
            </dd>
        </div>
    @endif
    @if($parentSchedule ?? null)
        <div>
            <dt>{{ __('This week') }}</dt>
            <dd>{{ $parentSchedule['weekStart']->translatedFormat('M j') }} &ndash; {{ $parentSchedule['weekStart']->addDays(4)->translatedFormat('M j, Y') }}</dd>
        </div>
    @endif
</dl>
