<div class="student-dashboard">
    <header class="sd-welcome">
        @include('school.partials.student-banner')
        <div>
            <p>@include('school.partials.greeting')</p>
            <h1>{{ $student?->name ?? auth()->user()->name }}</h1>
        </div>
        <time datetime="{{ today('Asia/Phnom_Penh')->toDateString() }}" data-school-today>
            <i class="bi bi-calendar3" aria-hidden="true"></i>
            <span>{{ today('Asia/Phnom_Penh')->translatedFormat('l, F j, Y') }}</span>
        </time>
    </header>

    @unless($student)
        <div class="sd-card">{{ __('No student records are linked to your account. Contact your school if you need help.') }}</div>
    @endunless

    <div class="sd-main">
        <section class="sd-card sd-profile" aria-labelledby="student-profile-title">
            <a class="sd-portrait" href="{{ route('dashboard', ['section' => 'record']) }}">
                @include('school.partials.avatar', ['person' => $student ?? auth()->user(), 'size' => 150])
                @if($student?->status === 'active')<span class="sd-active" aria-label="{{ __('Active enrollment') }}"></span>@endif
            </a>
            <h2 id="student-profile-title">{{ $student?->name ?? auth()->user()->name }}</h2>
            <p>{{ __('Student') }}@if($student) · {{ $student->student_number }}@endif</p>
            @if($student?->status === 'active')<span class="sd-enrollment">{{ __('Active') }}</span>@endif
            <ul>
                @foreach([
                    ['envelope', $student?->email ?: auth()->user()->email],
                    ['telephone', $student?->phone],
                    ['person', $student?->gender ? __(ucfirst($student->gender)) : null],
                    ['house-door', $student?->address],
                ] as [$icon, $value])
                    @if($value)<li><i class="bi bi-{{ $icon }}" aria-hidden="true"></i><span>{{ $value }}</span></li>@endif
                @endforeach
                @if($student)
                    @php
                        $programs = $studentSessions->groupBy(fn ($class) => $class->program === 'Japan' ? 'Japanese' : $class->program);
                        $programCount = $programs->keys()->filter()->count();
                    @endphp
                    <li class="sd-program">
                        <i class="bi bi-book" aria-hidden="true"></i>
                        <div>
                            <a class="sd-program-link" href="{{ route('dashboard', ['section' => 'classes']) }}"><strong>{{ trans_choice('{1} :count program|[0,*] :count programs', $programCount) }}</strong><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                            @forelse($programs as $program => $classes)
                                <div class="mt-2">
                                    <span class="fw-semibold">{{ $program !== '' ? __($program) : __('Program not listed') }}</span>
                                    @foreach($classes as $class)
                                        <small class="d-block text-secondary">
                                            {{ $class->grade_section }} · {{ $class->session ? __($class->session) : __('Session not listed') }}
                                            · {{ $studentBuildings[$class->id]->join(', ') ?: __('Building not assigned') }}
                                        </small>
                                    @endforeach
                                </div>
                            @empty
                                <small class="d-block text-secondary">{{ __('No classes enrolled') }}</small>
                            @endforelse
                        </div>
                    </li>
                @endif
            </ul>
            @if($student && ($student->parent || $student->guardian_name))
                <details class="sd-parent">
                    <summary>{{ __('Parent contact') }}</summary>
                    <p>{{ $student->parent?->name ?: $student->guardian_name }}</p>
                    @if($student->parent?->email)<p>{{ $student->parent->email }}</p>@endif
                </details>
            @endif
        </section>

        <div class="sd-academics">
            <div class="sd-metrics">
                @foreach([
                    ['attendance', 'calendar2-check', $attendanceRate === null ? '—' : $attendanceRate.'%', 'Attendance', 'green'],
                    ['assignments', 'clipboard2-check', $assignmentCount, 'Upcoming assignments', 'blue'],
                    ['announcements', 'megaphone', $announcementCount, 'Announcements this week', 'orange'],
                    ['timetable', 'layers', $todayLessonCount, 'Today’s lessons', 'purple'],
                ] as [$target, $icon, $value, $label, $tone])
                    <a class="sd-metric sd-{{ $tone }}" href="{{ $target === 'assignments' ? route('assignments.inbox') : route('dashboard', ['section' => $target]) }}">
                        <i class="bi bi-{{ $icon }} sd-icon" aria-hidden="true"></i>
                        <span><strong @if($target === 'assignments') data-assignment-upcoming @endif>{{ $value }}</strong><small>{{ __($label) }}</small></span>
                    </a>
                @endforeach
            </div>

            <div class="sd-study">
                <section class="sd-card" aria-labelledby="student-lessons-title" data-student-lessons
                    data-date="{{ $lessonDate->toDateString() }}" data-schedule-url="{{ route('dashboard.data') }}"
                    data-loading="{{ __('Loading lessons…') }}" data-error="{{ __('Could not load lessons. Select the date again to retry.') }}">
                    <header class="student-schedule-header">
                        <div class="student-schedule-heading">
                            <h2 id="student-lessons-title"><i class="bi bi-calendar3" aria-hidden="true"></i>{{ __('My Schedule') }}</h2>
                            <time datetime="{{ $lessonDate->toDateString() }}">{{ $lessonDate->translatedFormat('D, M j') }}</time>
                        </div>
                        <div class="student-schedule-controls">
                            @if($lessonGroups->count() > 1)
                                <select aria-label="{{ __('Class') }}" data-study-picker>
                                    @foreach($lessonGroups as $key => $items)
                                        <option value="{{ $key }}">{{ $studentSessions->first(fn($c) => $c->timetableOwnerId() === (int) $key)?->grade_section ?? $items->first()->schoolClass?->grade_section ?? __('Other lessons') }}</option>
                                    @endforeach
                                </select>
                            @elseif($lessonGroups->isNotEmpty())
                                @php
                                    $selectedClassId = $lessonGroups->keys()->first();
                                @endphp
                                <span class="student-schedule-class-label"><i class="bi bi-mortarboard" aria-hidden="true"></i>{{ $studentSessions->first(fn($c) => $c->timetableOwnerId() === (int) $selectedClassId)?->grade_section ?? $lessonGroups->first()->first()->schoolClass?->grade_section ?? __('Other lessons') }}</span>
                            @endif
                            <a class="student-schedule-full-link" href="{{ route('dashboard', ['section'=>'timetable','date'=>$lessonDate->toDateString()]) }}">{{ __('View Full Schedule') }} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                        </div>
                    </header>
                    <nav class="student-schedule-tabs" aria-label="{{ __('Schedule views') }}">
                        <a class="student-schedule-tab {{ $lessonDate->isToday() ? 'is-active' : '' }}" href="{{ route('dashboard') }}" @if($lessonDate->isToday()) aria-current="page" @endif><i class="bi bi-calendar-day" aria-hidden="true"></i>{{ __('Today') }}</a>
                        <a class="student-schedule-tab" href="{{ route('dashboard', ['section'=>'timetable','view'=>'weekly','date'=>$lessonDate->toDateString()]) }}"><i class="bi bi-calendar-week" aria-hidden="true"></i>{{ __('This Week') }}</a>
                        <a class="student-schedule-tab" href="#dashboard-khmer-calendar" aria-label="{{ __('This Month: open the monthly calendar') }}"><i class="bi bi-calendar-month" aria-hidden="true"></i>{{ __('This Month') }}</a>
                    </nav>
                    <p class="sd-empty" data-lesson-status role="status" hidden></p>
                    <div data-lesson-content>
                        @if($lessonGroups->isNotEmpty())
                            @foreach($lessonGroups as $classId => $lessons)
                                @php
                                    $scheduleSessions = $lessons->map(fn ($lesson) => $lesson->dashboardSession())->unique()->values();
                                @endphp
                                <div class="student-schedule-session-summary" data-study-group="{{ $classId }}" @if(!$loop->first) hidden @endif>
                                    @foreach($scheduleSessions as $scheduleSession)
                                        @php
                                            $sessionLabel = str_starts_with($scheduleSession, 'Evening ') ? 'Evening' : $scheduleSession;
                                            $sessionIcon = match ($sessionLabel) {
                                                'Morning' => 'sunrise-fill',
                                                'Afternoon' => 'sun-fill',
                                                default => 'moon-stars-fill',
                                            };
                                        @endphp
                                        <span class="student-schedule-session" data-session-tone="{{ $sessionLabel }}"><i class="bi bi-{{ $sessionIcon }}" aria-hidden="true"></i>{{ __($sessionLabel) }} {{ __('Session') }}</span>
                                    @endforeach
                                </div>
                            @endforeach
                            <div class="student-schedule-table-wrap">
                                <table class="student-schedule-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ __('Time') }}</th>
                                            <th scope="col">{{ __('Subject') }}</th>
                                            <th scope="col">{{ __('Teacher') }}</th>
                                            <th scope="col">{{ __('Room') }}</th>
                                            <th scope="col">{{ __('Status') }}</th>
                                        </tr>
                                    </thead>
                                    @foreach($lessonGroups as $classId => $lessons)
                                        <tbody data-study-group="{{ $classId }}" @if(!$loop->first) hidden @endif>
                                            @foreach($lessons as $lesson)
                                                @php
                                                    $location = $lesson->classroom;
                                                    $subjectName = $lesson->subject?->name ?? __('Study break');
                                                    $subjectIcon = ! $lesson->subject ? 'cup-hot' : (preg_match('/\\b(math|mathematics)\\b/i', $subjectName) === 1 ? 'calculator' : (preg_match('/\\b(ict|it|computer|computing|technology)\\b/i', $subjectName) === 1 ? 'display' : (preg_match('/\\b(science|biology|chemistry|physics)\\b/i', $subjectName) === 1 ? 'flask' : 'book')));
                                                    $roomName = $location?->room_number ?: $lesson->room;
                                                    $buildingName = $location?->buildingRecord?->name ?: ($location?->building ? __('Building :code', ['code' => $location->building]) : null);
                                                @endphp
                                                <tr class="student-schedule-row" data-lesson-start="{{ substr($lesson->starts_at, 0, 5) }}" data-lesson-end="{{ substr($lesson->ends_at, 0, 5) }}">
                                                    <td data-label="{{ __('Time') }}"><span class="student-schedule-time"><i class="bi bi-clock" aria-hidden="true"></i>{{ substr($lesson->starts_at, 0, 5) }}–{{ substr($lesson->ends_at, 0, 5) }}</span></td>
                                                    <td data-label="{{ __('Subject') }}"><span class="student-schedule-subject"><i class="bi bi-{{ $subjectIcon }}" aria-hidden="true"></i><strong>{{ $subjectName }}</strong></span></td>
                                                    <td data-label="{{ __('Teacher') }}">
                                                        @if($lesson->teacher)
                                                            <span class="student-schedule-person"><img src="{{ $lesson->teacher->profile_photo_url }}" alt="" width="26" height="26" loading="lazy"><span>{{ $lesson->teacher->name }}</span></span>
                                                        @else
                                                            <span class="student-schedule-muted">{{ __('Teacher unassigned') }}</span>
                                                        @endif
                                                    </td>
                                                    <td data-label="{{ __('Room') }}"><span class="student-schedule-room"><strong>{{ $roomName ?: '—' }}</strong>@if($buildingName)<small>{{ $buildingName }}</small>@endif</span></td>
                                                    <td data-label="{{ __('Status') }}"><span class="student-schedule-status" data-lesson-label data-current="{{ __('On Going') }}" data-next="{{ __('Upcoming') }}" data-upcoming="{{ __('Upcoming') }}" data-completed="{{ __('Completed') }}" data-status="upcoming">{{ __('Upcoming') }}</span></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>
                        @elseif($lessonDate->isWeekend())
                            <div class="study-weekend">
                                <img src="{{ asset($lessonDate->isSunday() ? 'images/teacher-weekend-sunday.png' : 'images/teacher-weekend.png') }}" alt="" decoding="async">
                                <h3>{{ __("It's the Weekend!") }}</h3>
                                <p>{{ $holiday ? __('School holiday. No class.') : __('No lessons scheduled for this day.') }}</p>
                                <strong><i class="bi bi-calendar2-check" aria-hidden="true"></i> {{ $lessonDate->translatedFormat('l, F j') }}</strong>
                            </div>
                        @else
                            <p class="sd-empty">{{ $holiday ? __('School holiday. No class.') : __('No lessons scheduled for this day.') }}</p>
                        @endif
                    </div>
                </section>
                @include('school.partials.study-side', ['plannerLocale' => app()->getLocale()])
            </div>
        </div>
    </div>

    <div class="sd-footer">
        <section class="sd-card" aria-labelledby="student-announcements-title">
            <header class="sd-heading">
                <h2 id="student-announcements-title"><i class="bi bi-megaphone" aria-hidden="true"></i>{{ __('School Announcements') }}</h2>
                <a class="sd-view" href="{{ route('dashboard', ['section' => 'announcements']) }}">{{ __('View all') }} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            </header>
            @if($announcement)
                <article class="sd-announcement">
                    @php($teacher = $announcement->school_class_id ? $announcement->creator : null)
                    @if($teacher)
                        @include('school.partials.avatar', ['person' => $teacher, 'size' => 48, 'avatarClass' => 'student-avatar sd-announcement-avatar', 'teacherIcon' => true])
                    @else
                        <div class="sd-announcement-art" aria-hidden="true"></div>
                    @endif
                    <div>
                        <h3>{{ $announcement->title }}</h3>
                        @if($teacher)<p class="sd-announcement-author">{{ $teacher->name }}</p>@endif
                        <p>{{ \Illuminate\Support\Str::limit($announcement->body, 145) }}</p>
                    </div>
                    <time>{{ $announcement->school_class_id ? $announcement->created_at?->translatedFormat('M j, Y · H:i') : $announcement->published_at->translatedFormat('M j, Y') }}</time>
                </article>
            @else
                <p class="sd-empty">{{ __('No school news yet.') }}</p>
            @endif
            <div class="sd-announcement-notices d-print-none" data-school-day-off-announcements="{{ route('school.days-off.announcements', ['dashboard' => 1, 'tuition_due' => 1]) }}" aria-live="polite">
                @include('school.partials.school-day-off-announcements', ['showEmpty' => true, 'showTuitionDue' => true])
            </div>
        </section>
        <section class="sd-card" aria-labelledby="student-actions-title">
            <header class="sd-heading"><h2 id="student-actions-title"><i class="bi bi-lightning-fill" aria-hidden="true"></i>{{ __('Quick actions') }}</h2></header>
            <div class="sd-actions">
                @foreach([
                    ['classes', 'book', 'View classes', 'blue'],
                    ['attendance', 'check-circle-fill', 'Check attendance', 'green'],
                    ['coursework', 'bar-chart-fill', 'View results', 'orange'],
                    ['fees', 'credit-card', 'Pay fees', 'purple'],
                ] as [$target, $icon, $label, $tone])
                    <a class="sd-{{ $tone }}" href="{{ route('dashboard', ['section' => $target]) }}"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i>{{ __($label) }}</a>
                @endforeach
            </div>
        </section>
    </div>
    @include('school.partials.study-notice', ['noticeUrl' => route('dashboard', ['section' => 'announcements'])])
</div>
