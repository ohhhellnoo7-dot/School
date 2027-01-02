@if(auth()->user()->role === 'student')
    @include('school.partials.student-home')
@else
@php
    $role = auth()->user()->role;
    $isTeacher = $role === 'teacher';
    $isParent = $role === 'parent';
    $childrenLabel = $role === 'parent' && $parentChildNames->count() === 1 ? $parentChildNames->first()."'s" : "My children's";
    $teacherLabel = match ($role) { 'administrator' => 'Total teachers', 'parent' => $childrenLabel.' teachers', default => 'My teachers' };
    $classLabel = match ($role) { 'administrator' => 'Total classes', 'parent' => $childrenLabel.' classes', default => 'My classes' };
    $subjectLabel = match ($role) { 'administrator' => 'Total subjects', 'parent' => $childrenLabel.' subjects', default => 'My subjects' };
    $studentLabel = match ($role) { 'administrator' => 'Total students', 'teacher' => 'Students in my classes', 'parent' => 'My children', default => 'My student profile' };
    $scope = match ($role) { 'administrator', 'teacher' => null, 'parent' => 'These figures cover your linked children and their classes.', default => 'These figures cover your linked student profile and class.' };
    $weeklyQuery = array_filter($monthlyAttendance['filters']);
    if ($isTeacher && $attendanceScope === 'children') {
        $weeklyQuery['attendance_scope'] = 'children';
    }
    $monthlyStatusCounts = collect(\App\Services\MonthlyStudentAttendance::STATUSES)
        ->mapWithKeys(fn ($status) => [$status => $monthlyAttendance['days']->sum("counts.$status")]);
    $monthlyRecordCount = $monthlyStatusCounts->sum();
@endphp

@if($role !== 'administrator' && $studentCount === 0)
<div class="alert alert-info" role="status">No student records are linked to your account{{ $role === 'teacher' ? ' through a class or teaching assignment' : '' }}. Ask the school administrator to link your {{ $role === 'parent' ? 'children' : ($role === 'teacher' ? 'teaching assignments' : 'student profile') }}. These zero counts do not mean the school database is empty.</div>
@endif
@if($isTeacher)
<x-scholar-hero tag="div" class="page-heading dashboard-heading school-hero windy-original">
    <div class="dashboard-welcome">
        <h1>@include('school.partials.greeting') {{ auth()->user()->name }} @include('school.partials.greeting-emoji')</h1>
    </div>
</x-scholar-hero>
<section class="student-attendance-hero teacher-dashboard-hero windy-only" aria-labelledby="teacher-dashboard-heading">
    <div class="student-attendance-breadcrumb">{{ __('School workspace') }} <i class="bi bi-chevron-right" aria-hidden="true"></i> {{ __('Overview') }}</div>
    <div class="student-attendance-heading">
        <i class="bi bi-grid-1x2" aria-hidden="true"></i>
        <div>
            <h1 id="teacher-dashboard-heading">@include('school.partials.greeting') {{ auth()->user()->name }} <span class="teacher-greeting-emoji">@include('school.partials.greeting-emoji')</span></h1>
            <p>{{ __('Manage your teaching schedule and attendance.') }}</p>
        </div>
    </div>
</section>
<nav class="teacher-shortcuts" aria-label="{{ __('Teacher actions') }}">
    <a class="btn" href="{{ route('modules.index', 'assignments') }}"><i class="bi bi-clipboard-check"></i>{{ __('View assignments') }}</a>
    <a class="btn" href="{{ route('teachers.schedule', auth()->id()) }}"><i class="bi bi-calendar-check"></i>{{ __('My teaching schedule') }}</a>
    <a class="btn" href="{{ route('class-groups.index') }}"><i class="bi bi-people"></i>{{ __('My classes') }}</a>
    @include('school.partials.teacher-requests-button', ['buttonClass' => 'teacher-request-link'])
    @include('school.partials.dashboard-student-payment', ['buttonClass' => 'teacher-payment-link'])
    <a class="btn" data-open-announcement aria-haspopup="dialog" href="{{ route('class-announcements.create') }}"><i class="bi bi-megaphone"></i>{{ __('Class announcement') }}</a>
</nav>
@else
<x-scholar-hero tag="div" class="page-heading dashboard-heading school-hero">
    <div class="dashboard-welcome"><h1><span class="windy-original">@include('school.partials.greeting') {{ auth()->user()->name }} @include('school.partials.greeting-emoji')</span><span class="windy-only">@include('school.partials.greeting') {{ auth()->user()->name }} @include('school.partials.greeting-emoji')</span></h1>
            @if($isParent)
                <p>{{ __('See attendance, classes, results, and fees for your linked children.') }}</p>
            @else
                <p><span class="windy-original">Here's what's happening at Greenfield Academy today.</span><span class="windy-only">Here's what's happening at your school today.</span></p>
            @endif
    </div>
    @if($role === 'administrator')
        @php
            $today = today();
            $attendanceDayDates = $reportDate->isWeekend()
                ? ['Weekday' => $today->isWeekend() ? $today->copy()->previous(\Illuminate\Support\Carbon::FRIDAY) : $today, 'Weekend' => $reportDate]
                : ['Weekday' => $reportDate, 'Weekend' => $today->isWeekend() ? $today : $today->copy()->previous(\Illuminate\Support\Carbon::SUNDAY)];
            $reportQuery = array_filter(['date' => $reportDate->toDateString(), 'session' => $attendanceSession]);
        @endphp
        <div class="dashboard-attendance-actions d-flex flex-wrap align-items-center gap-2">
        <details class="attendance-actions" @if(request('attendance_menu') === 'teachers') open @endif>
            <summary class="btn btn-primary"><i class="bi bi-check2-all me-2" aria-hidden="true"></i>Teacher attendance <i class="bi bi-chevron-down ms-2" aria-hidden="true"></i></summary>
            <div class="attendance-action-menu">
                @include('school.partials.attendance-day-switch', ['menu' => 'teachers', 'menuLabel' => __('Teacher attendance')])
                <div class="attendance-menu-heading"><strong>{{ __('Teacher attendance') }}</strong><span>{{ $reportDate->format('M d, Y') }} &middot; {{ $teacherAttendanceTotal }} teachers</span></div>
                <p class="attendance-recorded">{{ $teacherRecordedCount }} recorded &middot; {{ max(0, $teacherAttendanceTotal - $teacherRecordedCount) }} unmarked</p>
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('teacher-attendance.index', ['scheduled_by_date' => 1] + $reportQuery) }}">{{ __('View teacher records') }}</a>
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('employee-salaries.attendance', ['date' => $reportDate->toDateString()]) }}">{{ __('Employee attendance') }}</a>
                </div>
                @if($reportDate->isToday())
                <form method="post" action="{{ route('dashboard.teacher-attendance.bulk', 'all-present') }}">
                    @csrf
                    <label for="teacher-bulk-session" class="form-label">Session to mark present</label>
                    <select id="teacher-bulk-session" name="session" class="form-select mb-2">
                        <option value="">All sessions</option>
                        @foreach(\App\Support\AttendanceSession::OPTIONS as $sessionOption)
                        <option value="{{ $sessionOption }}" @selected($attendanceSession === $sessionOption)>{{ $sessionOption }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-2" aria-hidden="true"></i>Mark all present today</button>
                </form>
                <small class="attendance-action-note">{{ __('Marks active teachers present and confirms scheduled start and end times for the selected sessions. Actual scans are preserved.') }}</small>
                <form method="post" action="{{ route('dashboard.teacher-attendance.bulk', 'scan-in') }}" class="mt-3">
                    @csrf
                    <label for="teacher-scan-session" class="form-label">Scan in / out session</label>
                    <select id="teacher-scan-session" name="session" class="form-select mb-2">
                        <option value="">All eligible sessions</option>
                        @foreach(\App\Support\AttendanceSession::OPTIONS as $sessionOption)
                        <option value="{{ $sessionOption }}" @selected($attendanceSession === $sessionOption)>{{ $sessionOption }}</option>
                        @endforeach
                    </select>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary flex-fill">Record scan in</button>
                        <button type="submit" formaction="{{ route('dashboard.teacher-attendance.bulk', 'scan-out') }}" class="btn btn-outline-primary flex-fill">Record scan out</button>
                    </div>
                    <small class="attendance-action-note">Administrator entry for active teachers: scan in records the current time during a scheduled session. Scan out records the current time after a checked-in session ends. Existing times are kept. These entries do not verify location.</small>
                </form>
                <form method="post" action="{{ route('dashboard.teacher-attendance.bulk', 'random') }}" class="attendance-random-form">
                    @csrf
                    <input type="hidden" name="session" value="{{ $attendanceSession }}">
                    <button type="submit" class="btn attendance-random-button w-100"><i class="bi bi-shuffle me-2" aria-hidden="true"></i>Random attendance</button>
                    <div class="attendance-ratio"><span>70% present</span><span>15% late</span><span>10% absent</span><span>5% excused</span></div>
                </form>
                <small class="attendance-action-note"><a href="{{ route('students.index') }}#student-excuses">{{ __('View student excuses') }}</a> <span class="student-excuse-badge" data-excuse-count title="{{ __('Unread student excuses today') }}" hidden></span></small>
                <small class="attendance-action-note">Mark all present preserves teachers' scan results and marks teachers who have not scanned as present. Random attendance replaces today's statuses for {{ $attendanceSession ? $attendanceSession.' active teachers' : 'all active teachers' }}. Random totals are rounded to whole teachers.</small>
                @endif
            </div>
        </details>
        <details class="attendance-actions" @if(request('attendance_menu') === 'students') open @endif>
            <summary class="btn btn-primary"><i class="bi bi-check2-all me-2" aria-hidden="true"></i>Student attendance <i class="bi bi-chevron-down ms-2" aria-hidden="true"></i></summary>
            <div class="attendance-action-menu">
                @include('school.partials.attendance-day-switch', ['menu' => 'students', 'menuLabel' => __('Student attendance')])
                <div class="attendance-menu-heading"><strong>{{ __('Student attendance') }}</strong><span>{{ $reportDate->format('M d, Y') }} &middot; {{ $attendanceStudentCount }} students</span></div>
                <p class="attendance-recorded">{{ $attendanceCount }} recorded &middot; {{ max(0, $attendanceStudentCount - $attendanceCount) }} unmarked</p>
                <a class="btn btn-outline-primary btn-sm mb-2" href="{{ route('attendance.people', ['kind' => 'students', 'status' => 'present'] + $reportQuery) }}">{{ __('View student records') }}</a>
                @if($reportDate->isToday())
                <form method="post" action="{{ route('dashboard.attendance.all-present') }}">
                    @csrf
                    <label for="student-bulk-session" class="form-label">Session to mark present</label>
                    <select id="student-bulk-session" name="session" class="form-select mb-2">
                        <option value="">All sessions</option>
                        @foreach(\App\Support\AttendanceSession::OPTIONS as $sessionOption)
                        <option value="{{ $sessionOption }}" @selected($attendanceSession === $sessionOption)>{{ $sessionOption }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-primary w-100"><i class="bi bi-check2-all me-2" aria-hidden="true"></i>Mark all present today</button>
                </form>
                <small class="attendance-action-note">Marks students enrolled in the selected session. Existing present and late records are preserved.</small>
                <form method="post" action="{{ route('dashboard.attendance.random') }}" class="attendance-random-form">
                    @csrf
                    <input type="hidden" name="session" value="{{ $attendanceSession }}">
                    <button type="submit" class="btn attendance-random-button w-100"><i class="bi bi-shuffle me-2" aria-hidden="true"></i>Random attendance</button>
                    <div class="attendance-ratio"><span>70% present</span><span>15% late</span><span>10% absent</span><span>5% excused</span></div>
                </form>
                <small class="attendance-action-note">Mark all present preserves existing present and late records. Random attendance replaces today's statuses for {{ $attendanceSession ? $attendanceSession.' students' : 'all students' }}. Random totals are rounded to whole students.</small>
                @endif
            </div>
        </details>
        </div>
    @endif
</x-scholar-hero>
@endif

@if(!$isParent || $studentCount > 0)
<div class="row g-3 dashboard-metrics">
    @foreach([
        [$studentLabel, $studentCount, 'people', '🎓'],
        [$teacherLabel, $teacherCount, 'person-workspace', '👨‍🏫'],
        [$classLabel, $classCount, 'building', '🏫'],
        ['My children', $staffChildCount, 'family', "\u{1F46A}"],
        ...($isTeacher ? [['My programs', count($teacherPrograms), 'programs', '🌐']] : []),
        ...($isTeacher ? [['My sessions', count($teacherSessions), 'sessions', "\u{1F4C5}"]] : []),
        [$subjectLabel, $subjectCount, 'book', '📚'],
    ] as [$label, $value, $icon, $illustration])
    @continue(($isTeacher && $icon === 'person-workspace') || (!$isTeacher && $icon === 'family' && !$staffChildCount))
    @if($isTeacher)
        <div class="teacher-number number-{{ $icon }}">
            <span class="overview-art" aria-hidden="true"></span>
            @if(in_array($icon, ['sessions', 'book'], true))
            @php($groups = $icon === 'sessions' ? $teacherSessions : $subjectsByProgram)
            <div class="teacher-summary">
                <span>{{ __($label) }}</span>
                <div data-summary-cycle>
                    @forelse($groups as $groupKey => $groupData)
                        @php($group = $icon === 'book' ? $groupData['label'] : $groupKey)
                        @php($program = $icon === 'book' ? $groupData['program'] : null)
                        @php($items = $icon === 'book' ? $groupData['subjects'] : $groupData)
                        @php($summaryItems = $icon === 'book'
                            ? collect($items)->map(fn ($item) => trim(preg_replace('/[\p{Z}\s]+/u', ' ', preg_replace('/\s*[,\/]\s*/u', '/', preg_replace('/[\x{200B}\x{FEFF}]/u', '', trim(__($item)))))))
                                ->map(fn ($item) => $program === 'English' ? trim(preg_replace('/^English\s+/i', '', $item)) : $item)
                                ->map(fn ($item) => $program === 'English' && in_array(mb_strtolower($item), ['listening', 'reading'], true) ? 'Listening/Reading' : $item)
                                ->filter()->unique(fn ($item) => mb_strtolower($item))->values()->all()
                            : $items)
                        @php($items = $summaryItems)
                        <div class="summary-slide" aria-hidden="{{ $loop->first ? 'false' : 'true' }}">
                            <b>{{ __($group) }} · {{ count($items) }}</b>
                            <div>{{ $items ? implode(', ', array_map(fn ($item) => __($item), $items)) : __('No sessions assigned yet.') }}</div>
                        </div>
                    @empty
                        <div>{{ $icon === 'sessions' ? __('No sessions assigned yet.') : __('No subjects scheduled yet.') }}</div>
                    @endforelse
                </div>
            </div>
            @else
            <div>
                @if($icon === 'family' && $staffChildCount)
                    <a class="stretched-link" href="{{ route('students.index', ['my_children' => 1]) }}">{{ __($label) }}</a>
                @else
                    <span>{{ __($label) }}</span>
                @endif
                <strong>{{ number_format($value) }}</strong>
                @if($icon === 'programs' && $teacherPrograms)
                    <small>{{ implode(', ', array_map(fn ($program) => __($program), $teacherPrograms)) }}</small>
                @endif
            </div>
            @endif
        </div>
        @continue
    @endif
    <div class="{{ $staffChildCount ? 'col-6 col-md-4 col-xl' : 'col-6 col-md-3' }}"><div class="dashboard-metric">
        @if(isset($programBreakdowns[$icon]))
            <div class="stat-breakdown">
                <button type="button" class="dashboard-metric-icon stat-breakdown-trigger" aria-label="{{ __($label) }} by program" aria-describedby="breakdown-{{ $icon }}"><span aria-hidden="true">{{ $illustration }}</span></button>
                <div class="stat-breakdown-menu" id="breakdown-{{ $icon }}">
                    <div class="breakdown-heading"><span class="breakdown-eyebrow">PROGRAM BREAKDOWN</span><strong>{{ __($label) }} by program</strong><span class="breakdown-subtitle">Current school data</span></div>
                    <dl class="mb-0">
                        @foreach($programBreakdowns[$icon] as $program => $count)
                            @php($share = array_sum($programBreakdowns[$icon]) ? round($count / array_sum($programBreakdowns[$icon]) * 100) : 0)
                            <div class="breakdown-program breakdown-program-{{ strtolower($program) }}">
                                <dt><span class="breakdown-dot" aria-hidden="true"></span>{{ __($program) }}</dt>
                                <dd>{{ number_format($count) }}</dd>
                                <div class="breakdown-track" aria-hidden="true"><span style="width: {{ $share }}%"></span></div>
                            </div>
                        @endforeach
                    </dl>
                    @if(in_array($icon, ['building', 'book']))
                        <p class="small text-secondary border-top pt-2 mt-2 mb-0">{{ $icon === 'building' ? 'Unique grades and sections per program.' : 'Unique subject names per program.' }} Shared {{ $icon === 'building' ? 'classes' : 'subjects' }} count in each program.</p>
                    @endif
                </div>
            </div>
        @else
            <span class="dashboard-metric-icon"><span aria-hidden="true">{{ $illustration }}</span></span>
        @endif
    <div class="dashboard-metric-copy"><span>{{ __($label) }}</span><strong>{{ number_format($value) }}</strong></div></div></div>
    @endforeach
</div>
@if($scope)
<p class="dashboard-scope">{{ $scope }}</p>
@endif
@endif
@if($isTeacher)
    <div class="dashboard-feature-row teacher-dashboard-features sd-study">
        <div class="teaching-holiday-slot" data-calendar-holiday-slot
             data-weekend-lessons="{{ json_encode($weekendLessons) }}" data-teaching-year="{{ today()->year }}"
             data-teaching-label="{{ __('Teaching scheduled') }}">
            <div class="h-100" data-calendar-holiday-default data-date="{{ today()->toDateString() }}">
                @if($teachingDayOff)
                    <section class="panel p-4 h-100" aria-labelledby="teaching-day-off-title">
                        <h2 id="teaching-day-off-title" class="h4">{{ $teachingDayOff }}</h2>
                        <p class="mb-0">{{ __('No classes or attendance are required today.') }}</p>
                    </section>
                @elseif($teachingHoliday)
                    <section @class(['panel teaching-holiday h-100', 'teaching-holiday--water-festival' => $teachingHoliday === 'water_festival']) aria-labelledby="teaching-holiday-title">
                        <div class="teaching-holiday-copy">
                            <span class="teaching-holiday-label"><i @class(['bi', 'bi-water' => $teachingHoliday === 'water_festival', 'bi-flag-fill' => $teachingHoliday !== 'water_festival']) aria-hidden="true"></i> {{ __('Public holiday') }}</span>
                            <h2 id="teaching-holiday-title">{{ __('khmer-calendar.holidays.'.$teachingHoliday) }}</h2>
                            <time datetime="{{ today()->toDateString() }}">@if($teachingHoliday === 'water_festival')<i class="bi bi-calendar-event" aria-hidden="true"></i>@endif{{ today()->translatedFormat('l, F j, Y') }}</time>
                            <p>{{ __('Today’s teaching schedule is paused for the holiday.') }}</p>
                            <a class="btn btn-light" href="{{ route('teachers.schedule', auth()->id()) }}"><i class="bi bi-calendar-week me-2" aria-hidden="true"></i>{{ __('Full schedule') }}</a>
                        </div>
                        <div @class(['teaching-holiday-art', 'teaching-holiday-art-pair' => count($teachingHolidayArtwork) > 1])>
                            @foreach($teachingHolidayArtwork as $artwork)
                                <img src="{{ asset('images/holidays/chibi/'.$artwork.'.jpg') }}" alt="" width="800" height="800" decoding="async">
                            @endforeach
                        </div>
                        @if($teachingHoliday === 'water_festival')
                            <div class="teaching-holiday-ornaments" aria-hidden="true">
                                <i class="bi bi-stars"></i>
                                <i class="bi bi-water"></i>
                            </div>
                        @endif
                    </section>
                @else
                    @include('school.partials.today-teaching-periods')
                @endif
            </div>
            <template data-calendar-holiday-template data-artwork-base="{{ asset('images/holidays/chibi') }}">
                <section class="panel teaching-holiday h-100" aria-labelledby="calendar-holiday-preview-title">
                    <div class="teaching-holiday-copy">
                        <span class="teaching-holiday-label"><i class="bi bi-flag-fill" aria-hidden="true"></i> {{ __('Public holiday') }}</span>
                        <h2 id="calendar-holiday-preview-title"></h2>
                        <time></time>
                    </div>
                    <div class="teaching-holiday-art"></div>
                </section>
            </template>
            <template data-calendar-schedule-template data-schedule-url="{{ route('dashboard.teaching-schedule') }}" data-schedule-loading="{{ __('Loading teaching schedule…') }}" data-schedule-error="{{ __('The teaching schedule could not load.') }}">
                <section class="panel h-100 teacher-schedule-panel" aria-labelledby="calendar-schedule-preview-title">
                    <div class="panel-header">
                        <div class="teacher-schedule-heading">
                            <span class="teacher-schedule-icon" aria-hidden="true"><i class="bi bi-calendar2-check"></i></span>
                            <div>
                                <h2 id="calendar-schedule-preview-title">{{ __('Teaching schedule') }}</h2>
                                <p><time></time></p>
                            </div>
                        </div>
                        <a class="text-link" href="{{ route('teachers.schedule', auth()->id()) }}">{{ __('Full schedule') }} <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></a>
                    </div>
                </section>
            </template>
        </div>
        @include('school.partials.study-side', ['plannerLocale' => 'km'])
    </div>
@endif
@if($role === 'teacher')
    @include('school.partials.teaching-attendance')
@endif
@if($isParent && $dashboardChildren->isNotEmpty())
    @include('school.partials.dashboard-children')
@endif
@if($role === 'administrator')
<div class="mini-stats">
    <div class="mini-stat"><i class="bi bi-calendar2-check"></i><div><small>Present students</small><strong>{{ $presentCount }} <span class="fw-normal text-secondary" style="font-size:10px">/ {{ $attendanceCount }} recorded</span></strong></div></div>
    <div class="mini-stat"><i class="bi bi-cash-stack"></i><div><small>Fees collected · USD</small><strong>${{ number_format($collected, 2) }}</strong></div></div>
    <div class="mini-stat"><i class="bi bi-hourglass-split"></i><div><small>Pending payments · USD</small><strong>${{ number_format($pending, 2) }}</strong></div></div>
    <div class="mini-stat"><i class="bi bi-person-dash"></i><div><small>Absent students</small><strong>{{ $absentCount }}</strong></div></div>
</div>
@endif
@if(!$isParent || $studentCount > 0)
@unless($isParent)
<section class="attendance-toolbar" aria-label="Daily attendance report filters">
    @php($dailyQuery = array_filter(['attendance_class' => $attendanceClass?->id]) + $weeklyQuery)
    <div class="attendance-toolbar-title">
        <span class="attendance-toolbar-icon"><i class="bi bi-calendar2-week" aria-hidden="true"></i></span>
        <div><h2>Daily attendance</h2><p>{{ $reportDate->format('l, F j, Y') }} <span class="attendance-date-badge">{{ $reportDate->isToday() ? 'Today' : ($reportDate->isYesterday() ? 'Yesterday' : 'History') }}</span></p></div>
    </div>
    <form method="get" action="{{ route('dashboard') }}" class="attendance-filters">
        @foreach($dailyQuery as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
        <div class="attendance-shortcuts" aria-label="Quick report dates">
            <a class="{{ $reportDate->isYesterday() ? 'is-selected' : '' }}" href="{{ route('dashboard', ['date' => today()->subDay()->toDateString(), 'session' => $attendanceSession] + $dailyQuery) }}" @if($reportDate->isYesterday()) aria-current="date" @endif>Yesterday</a>
            <a class="{{ $reportDate->isToday() ? 'is-selected' : '' }}" href="{{ route('dashboard', array_filter(['session' => $attendanceSession]) + $dailyQuery) }}" @if($reportDate->isToday()) aria-current="date" @endif>Today</a>
        </div>
        <div class="attendance-session-field">
            <label for="attendance-report-session">Session</label>
            <select id="attendance-report-session" name="session" class="form-select">
                <option value="">All sessions</option>
                @foreach(\App\Support\AttendanceSession::OPTIONS as $sessionOption)
                <option value="{{ $sessionOption }}" @selected($attendanceSession === $sessionOption)>{{ $sessionOption }}</option>
                @endforeach
            </select>
        </div>
        <div class="attendance-date-field">
            <label for="attendance-report-date">Choose a date</label>
            <input type="date" id="attendance-report-date" name="date" value="{{ $reportDate->toDateString() }}" required>
        </div>
        <button type="submit" class="btn btn-primary attendance-view-button">View report <i class="bi bi-arrow-right ms-2" aria-hidden="true"></i></button>
    </form>
</section>
@endunless
<div class="row g-3 dashboard-feature-row">
    @if($role === 'administrator')
    <div class="col-12">@include('school.partials.dashboard-revenue')</div>
    <div class="w-100"></div>
    <div class="col-lg-8">
        @include('school.attendance._workspace', [
            'insights' => $dashboardAttendance['insights'],
            'counts' => $teacherAttendanceCounts,
            'total' => $teacherAttendanceTotal,
            'date' => $reportDate->toDateString(),
            'filters' => ['session' => $attendanceSession],
            'attendanceTitle' => 'Teacher attendance report',
            'attendanceChartId' => 'teacherAttendanceChart',
            'attendanceActionUrl' => route('teacher-attendance.index', ['scheduled_by_date' => 1] + $reportQuery).'#teacher-attendance-records',
            'attendanceScope' => $reportDate->isWeekend()
                ? __('Counts teachers scheduled to work on the selected weekend date.')
                : ($attendanceSession ?: 'All sessions').' across all programs for the selected report date.',
        ])
    </div>
    @endif
    @if($isParent)
        <div class="col-12 col-lg-6">@include('school.partials.dashboard-payment-coverage')</div>
        <div class="col-12 col-lg-6">
            @include('school.partials.khmer-calendar', ['calendarLocale' => 'km', 'calendarClass' => 'panel h-100 khmer-calendar-stacked p-3'])
        </div>
        <div class="col-12">@include('school.partials.family-announcements')</div>
    @else
    <div class="{{ $isTeacher ? 'col-12 col-lg-6' : 'col-lg-4' }}">
        <section id="student-attendance-report" class="attendance-report-card" aria-labelledby="attendance-report-heading" data-report-date="{{ $reportDate->toDateString() }}">
            <div class="attendance-report-illustration" aria-hidden="true">
                <img src="{{ asset('images/excuse-calendar.webp') }}" alt="" width="512" height="512" decoding="async">
            </div>
            <div class="attendance-report-body">
                <header class="attendance-report-header">
                    <span class="attendance-report-emblem" aria-hidden="true"><i class="bi bi-people-fill"></i></span>
                    <div class="attendance-report-heading">
                        <h2 id="attendance-report-heading">{{ __('Student attendance report') }}</h2>
                        <p><i class="bi bi-calendar-check" aria-hidden="true"></i>
                            <time datetime="{{ $reportDate->toDateString() }}">{{ $reportDate->translatedFormat('l, M d, Y') }}</time>
                            <span aria-hidden="true">&middot;</span> <span data-report-session>{{ __($attendanceSession ?: 'All sessions') }}</span>
                        </p>
                    </div>
                    <div class="attendance-report-actions">
                        <button type="button" class="btn btn-outline-primary" data-attendance-report-filter aria-label="{{ __('Focus attendance filters') }}" title="{{ __('Focus attendance filters') }}"><i class="bi bi-funnel" aria-hidden="true"></i></button>
                        <button type="button" class="btn btn-outline-primary" data-attendance-report-download aria-label="{{ __('Download attendance summary') }}" title="{{ __('Download attendance summary') }}"><i class="bi bi-download" aria-hidden="true"></i></button>
                    </div>
                </header>
            @if($attendanceClasses->isNotEmpty())
                <form method="get" action="{{ route('dashboard') }}" class="attendance-report-filter" data-dashboard-fragment="student-attendance-report">
                    @foreach(array_filter(['date' => request('date'), 'session' => $attendanceSession]) + $weeklyQuery as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <label for="attendance-report-class" class="form-label">{{ __('Class') }}</label>
                    <div class="attendance-report-select">
                        <i class="bi bi-layers" aria-hidden="true"></i>
                        <select id="attendance-report-class" name="attendance_class" class="form-select">
                            <option value="">{{ __('All classes') }}</option>
                            @foreach($attendanceClasses as $class)
                                <option value="{{ $class->id }}" @selected($attendanceClass?->id === $class->id)>{{ $class->label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <noscript><button type="submit" class="btn btn-outline-primary">{{ __('View report') }}</button></noscript>
                    <span class="small text-secondary" role="status" data-fragment-status
                        data-loading="{{ __('Loading attendance…') }}"
                        data-error="{{ __('Could not load attendance. Change the class selection to try again.') }}"></span>
                </form>
            @endif
            <div class="attendance-report-overview" role="group" aria-label="{{ __('Student attendance summary') }}">
            <div class="attendance-report-ring">
                <div class="donut-label">
                    <i class="bi bi-people-fill" aria-hidden="true"></i>
                    <strong>{{ $attendanceCount ? round($presentCount / $attendanceCount * 100) : 0 }}%</strong>
                    <span>{{ __('Present') }}</span>
                </div>
                <canvas id="attendanceChart" role="img" aria-label="Attendance by status for {{ $reportDate->format('M d, Y') }}"></canvas>
            </div>
            <div class="attendance-report-breakdown">
                @foreach(['present' => ['Present', 'check-lg'], 'absent' => ['Absent', 'x-lg'], 'late' => ['Late', 'clock'], 'excused' => ['Excused', 'shield-check']] as $status => [$label, $icon])
                    @php($count = $charts['attendance'][$loop->index])
                    @php($share = $attendanceCount ? round($count / $attendanceCount * 100) : 0)
                    <a class="attendance-report-row" data-status="{{ $status }}" href="{{ route('attendance.people', array_filter(['kind' => 'students', 'status' => $status, 'date' => $reportDate->toDateString(), 'session' => $attendanceSession, 'attendance_class' => $attendanceClass?->id])) }}">
                            <span class="attendance-report-status"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i><span>{{ __($label) }}</span></span>
                            <strong>{{ $count }}</strong>
                            <small>{{ $share }}%</small>
                            <span class="attendance-report-track" aria-hidden="true"><span style="width: {{ $share }}%"></span></span>
                    </a>
                @endforeach
            </div>
            </div>
                <p class="attendance-report-notice">
                    <i class="bi bi-info-lg" aria-hidden="true"></i>
                    {{ $attendanceCount
                        ? trans_choice(':count attendance record|:count attendance records', $attendanceCount)
                        : (app(\App\Services\SchoolHolidayClosure::class)->holiday($reportDate)
                            ? __('School holiday. No attendance required.') : __('No attendance recorded for this date.')) }}
                </p>
            </div>
        </section>
    </div>
    @endif
@unless($isTeacher)
</div>
@endunless
@endif
@if(auth()->user()->role === 'administrator')
<div class="row g-3 dashboard-feature-row">
    <div class="col-lg-8">@include('school.partials.monthly-attendance-trend')</div>
    <div class="col-lg-4"><section class="panel h-100"><div class="panel-header"><div class="dashboard-panel-title"><span aria-hidden="true">&#128101;</span><div><h2>Students by gender</h2><p>Different perspectives. Shared possibilities.</p></div></div></div>@php($genderTotal = collect($charts['gender'])->sum())
        <div class="dashboard-gender">
            <div class="chart-wrap small">
                <div class="donut-label"><strong>{{ number_format($genderTotal) }}</strong><span>Students</span></div>
                <canvas id="genderChart" role="img" aria-label="Student distribution by gender"></canvas>
            </div>
            <dl class="dashboard-gender-legend">
                @foreach([1 => [__('Male'), 'bi-gender-male'], 0 => [__('Female'), 'bi-gender-female'], 2 => [__('Other'), null]] as $index => [$label, $icon])
                    <div class="dashboard-gender-{{ $index }}">
                        <dt>
                            <span class="dashboard-gender-marker" aria-hidden="true">
                                @if($icon)<i class="bi {{ $icon }}"></i>@endif
                            </span>
                            {{ $label }}
                        </dt>
                        <dd>{{ number_format($charts['gender'][$index]) }}</dd>
                        <dd>{{ number_format($genderTotal ? $charts['gender'][$index] / $genderTotal * 100 : 0, 1) }}%</dd>
                    </div>
                @endforeach
            </dl>
        </div>
        <section class="dashboard-monthly-breakdown" aria-labelledby="monthly-breakdown-title">
            <header>
                <div>
                    <h3 id="monthly-breakdown-title">{{ __('Monthly attendance breakdown') }}</h3>
                    <p>{{ $monthlyAttendance['monthStart']->translatedFormat('F Y') }}</p>
                </div>
                <span class="dashboard-monthly-records">{{ trans_choice(':count record|:count records', $monthlyRecordCount, ['count' => number_format($monthlyRecordCount)]) }}</span>
            </header>
            @if($monthlyRecordCount)
                <dl>
                    @foreach($monthlyStatusCounts as $status => $count)
                        @php($share = round(100 * $count / $monthlyRecordCount, 1))
                        <div class="dashboard-monthly-status" data-status="{{ $status }}">
                            <dt>{{ __(ucfirst($status)) }}</dt>
                            <dd><strong>{{ number_format($count) }}</strong><span>{{ number_format($share, 1) }}%</span></dd>
                            <dd class="dashboard-monthly-status-track" aria-hidden="true">
                                <span style="width: {{ $share }}%"></span>
                            </dd>
                        </div>
                    @endforeach
                </dl>
            @else
                <p class="dashboard-monthly-empty">{{ __('No attendance records for the selected filters.') }}</p>
            @endif
        </section>
    </section></div>
</div>
@endif
@unless($isParent)
@unless($isTeacher)
<div class="row g-3 dashboard-feature-row">
    <div class="col-lg-8"><section class="panel h-100"><div class="panel-header"><div class="dashboard-panel-title"><span aria-hidden="true">&#128203;</span><div><h2>Recent registrations</h2><p>The newest faces in our community</p></div></div><a class="text-link" href="{{ route('students.index') }}">View all students <i class="bi bi-arrow-right ms-1"></i></a></div><div class="table-responsive"><table class="table"><thead><tr><th>Student name</th><th>{{ __('Student ID') }}</th><th>{{ __('Class') }}</th><th>Enrolled</th><th>{{ __('Status') }}</th></tr></thead><tbody>@forelse($recent as $student)<tr><td><a href="{{ route('students.show', $student) }}">@include('school.partials.avatar', ['person' => $student])<strong>{{ $student->name }}</strong></a></td><td>{{ $student->student_number }}</td><td>{{ $student->schoolClass->name }} · {{ $student->schoolClass->section }}</td><td>{{ $student->enrollment_date->format('M d, Y') }}</td><td><span class="status-badge {{ $student->status }}">{{ __(ucfirst($student->status)) }}</span></td></tr>@empty<tr><td colspan="5" class="empty-state">No student records yet. {{ auth()->user()->role === 'administrator' ? 'Enroll your first student to get started.' : 'Ask the school office to link your account.' }}</td></tr>@endforelse</tbody></table></div>
    @if(auth()->user()->role === 'administrator')<div class="p-3 border-top"><a href="{{ route('students.create') }}" class="text-link"><i class="bi bi-plus-lg me-1"></i> Enroll a new student</a></div>@endif
    @include('school.partials.khmer-calendar')
    </section></div>
    @endunless
    @if($isTeacher)
        <div class="col-12 col-lg-6 student-attendance-updates-column">
            <section class="panel" id="student-attendance-updates" aria-labelledby="student-attendance-updates-title">
                <div class="panel-header">
                    <div class="dashboard-panel-title">
                        <span aria-hidden="true"><i class="bi bi-calendar2-check"></i></span>
                        <div>
                            <h2 id="student-attendance-updates-title">{{ __('Student attendance updates') }}</h2>
                            <p>{{ $attendanceWeekStart->translatedFormat('M j') }} &ndash; {{ $attendanceWeekStart->copy()->addDays(4)->translatedFormat('M j, Y') }}</p>
                        </div>
                    </div>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('attendance.student-history', ['attendance_scope' => $attendanceScope]) }}">{{ __('Attendance history') }}</a>
                </div>
                <div class="panel-body pt-0">
                    @include('school.attendance._message-scope', ['scopeRoute' => 'dashboard'])
                    @include('school.attendance._student-messages', ['records' => $attendanceMessages, 'live' => true])
                </div>
            </section>
        </div>
    @else
    <div class="col-lg-4">@include('school.partials.dashboard-announcements')</div>
    @endif
</div>

@endunless

@if($isTeacher)
    @include('school.partials.study-notice', [
        'announcement' => $announcements->first(),
        'noticeUrl' => route('modules.index', 'announcements'),
    ])
@endif

@endif
