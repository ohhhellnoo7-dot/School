@extends('school.layout')
@section('title', 'Classroom Availability')

@section('content')
<div class="classroom-availability-page">
<x-scholar-hero class="page-heading classroom-heading" aria-labelledby="classroom-availability-title">
    <div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="eyebrow"><span class="live-dot" aria-hidden="true"></span> Live room monitor</div>
            @if(auth()->user()->role === 'administrator')
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('class-groups.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i> {{ __('Back to Class Groups') }}</a>
            @elseif(auth()->user()->role === 'teacher')
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('class-groups.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i> {{ __('Back to Classes') }}</a>
            @endif
        </div>
        <div class="classroom-title-row"><span class="classroom-title-icon"><i class="bi bi-calendar2-week" aria-hidden="true"></i></span><h1 id="classroom-availability-title">Classroom <span>Availability</span></h1></div>
        <p>Monitor classroom usage across all academic programs.</p>
    </div>
    <div class="d-flex flex-wrap gap-2 classroom-heading-actions">
        <div class="program-picker">
            <button class="btn btn-outline-secondary" type="button" data-program-toggle aria-expanded="false" aria-controls="program-options"><i class="bi bi-book me-1" aria-hidden="true"></i> <span data-program-label>{{ $filters['program'] ?? 'Program' }}</span> <i class="bi bi-chevron-down ms-1" aria-hidden="true"></i></button>
            <div class="program-options" id="program-options">
                <button type="button" data-program="">All programs</button>
                @foreach($programs as $program)
                    <div class="program-option-row">
                        <button type="button" data-program="{{ $program }}">{{ $program }}</button>
                        @if(auth()->user()->role === 'administrator')
                            <a href="{{ route('programs.edit', $program) }}" aria-label="Edit {{ $program }} program">Edit</a>
                            <form method="post" action="{{ route('programs.destroy', ['program' => $program]) }}" data-confirm="Delete the {{ $program }} program and its classes, students, student accounts, attendance, fees, grades, subjects, exams, assignments and timetable bookings? Teachers and shared parent accounts will be kept. This cannot be undone.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="program-delete" aria-label="Delete {{ $program }} program" title="Delete {{ $program }} program"><i class="bi bi-trash" aria-hidden="true"></i></button>
                            </form>
                        @endif
                    </div>
                @endforeach
                @if(auth()->user()->role === 'administrator')<a href="{{ route('programs.create') }}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Create new program</a>@endif
            </div>
        </div>
        <div class="building-picker">
            <button class="btn btn-outline-secondary" type="button" data-building-toggle aria-expanded="false" aria-controls="building-options"><i class="bi bi-buildings me-1" aria-hidden="true"></i> <span data-building-label>{{ filled($filters['building'] ?? null) ? $buildings->firstWhere('code', $filters['building'])?->name : 'Building' }}</span> <i class="bi bi-chevron-down ms-1" aria-hidden="true"></i></button>
            <div class="building-options" id="building-options">
                <button type="button" data-building="">
                    <i class="bi bi-buildings me-2" aria-hidden="true"></i>{{ __('All buildings') }}
                    <small>{{ trans_choice('{1} :count room total|[0,*] :count rooms total', $roomCountsByBuilding->sum()) }}</small>
                </button>
                @foreach($buildings as $building)
                <button type="button" data-building="{{ $building->code }}" data-building-name="{{ $building->name }}">
                    <strong><i class="bi bi-building me-2" aria-hidden="true"></i>{{ $building->name }}</strong>
                    <small>{{ trans_choice('{1} :count room|[0,*] :count rooms', $roomCountsByBuilding->get($building->code, 0)) }}</small>
                </button>
                @endforeach
            </div>
        </div>
        <button class="btn btn-outline-secondary" type="button" data-availability-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i> Refresh</button>
        @if(auth()->user()->role === 'administrator')
            <form method="post" action="{{ route('classrooms.auto-assign') }}" data-confirm="Automatically assign suitable rooms to every unassigned class session? Existing bookings will be preserved.">@csrf<button class="btn btn-outline-secondary"><i class="bi bi-magic me-1" aria-hidden="true"></i> Auto-assign</button></form>
            <a class="btn btn-primary" href="{{ route('classrooms.create') }}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Add room</a>
        @endif
    </div>
</x-scholar-hero>

<section class="panel availability-filter-panel">
    <form class="availability-filters" method="get" action="{{ route('classrooms.index') }}" data-availability-filters>
        <input type="hidden" name="class_days" value="{{ $filters['class_days'] ?? '' }}">
        <input type="hidden" name="building" value="{{ $filters['building'] ?? '' }}">
        <input type="hidden" name="program" value="{{ $filters['program'] ?? '' }}">
        <div>
            <label class="form-label" for="availability-grade">{{ __('Grade') }}</label>
            <select class="form-select" id="availability-grade" name="grade"><option value="">{{ __('All grades') }}</option>@for($grade = 1; $grade <= 12; $grade++)<option value="{{ $grade }}" @selected((string) ($filters['grade'] ?? '') === (string) $grade)>Grade {{ $grade }}</option>@endfor</select>
        </div>
        <div>
            <label class="form-label" for="availability-session">{{ __('Session') }}</label>
            <select class="form-select" id="availability-session" name="session"><option value="">{{ __('All sessions') }}</option>@foreach(['Morning', 'Afternoon', 'Evening'] as $session)<option value="{{ $session }}" @selected(($filters['session'] ?? '') === $session)>{{ $session }}</option>@endforeach</select>
        </div>
        <div>
            <label class="form-label" for="availability-status">Room status</label>
            <select class="form-select" id="availability-status" name="status"><option value="">{{ __('All statuses') }}</option>@foreach(['available' => 'Available', 'busy' => 'Busy', 'upcoming' => 'Upcoming', 'out_of_service' => 'Out of service'] as $value => $label)<option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>@endforeach</select>
        </div>
        <div>
            <label class="form-label" for="availability-year">{{ __('Academic year') }}</label>
            <select class="form-select" id="availability-year" name="academic_year">
                <option value="">{{ __('Automatic') }}</option>
                @foreach($academicYears->push($academicYear)->unique()->sortDesc() as $yearOption)
                    <option value="{{ $yearOption }}" @selected(($filters['academic_year'] ?? '') === $yearOption)>{{ $yearOption }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label" for="availability-date">Date</label>
            <input class="form-control" id="availability-date" type="date" name="date" value="{{ $moment->format('Y-m-d') }}">
        </div>
        <div>
            <label class="form-label" for="availability-time">{{ __('Time') }}</label>
            <input class="form-control" id="availability-time" type="time" name="time" value="{{ $moment->format('H:i') }}">
        </div>
        <div class="availability-room-filter" @if(($filters['class_days'] ?? null) === 'weekend') hidden @endif>
            <label class="form-label" for="availability-room">Room name</label>
            <select class="form-select" id="availability-room" name="room" autocomplete="off"><option value="">All rooms</option>@foreach($roomNames as $number => $name)<option value="{{ $number }}" @selected(($filters['room'] ?? '') === (string) $number)>{{ $number }}{{ $name && $name !== $number ? ' · '.$name : '' }}</option>@endforeach</select>
        </div>
        <div class="filter-actions"><a class="btn btn-light" href="{{ route('classrooms.index') }}">{{ __('Reset') }}</a></div>
    </form>
</section>

<div class="availability-live-region" aria-live="polite" aria-atomic="true" data-refresh-status>Showing room status for {{ $moment->format('D, M j, Y · H:i') }}. Refreshes every 30 seconds.</div>

<div data-classroom-dashboard data-endpoint="{{ route('classrooms.data') }}" data-interval="30000" data-follow-now="{{ request()->boolean('live') || (!request()->filled('date') && !request()->filled('time')) ? '1' : '0' }}">
    <div id="availability-results" data-availability-results>
        @include('school.classrooms._availability-results')
    </div>
</div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/classroom-availability.js') }}?v={{ filemtime(public_path('js/classroom-availability.js')) }}"></script>
@endpush
