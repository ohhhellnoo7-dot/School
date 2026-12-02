<div class="student-dashboard">
    <header class="student-dashboard-hero">
        <h1>{{ __('Welcome, :name', ['name' => $student?->name ?? auth()->user()->name]) }} <span aria-hidden="true">👋</span></h1>
        <p>{{ __('Learn today, achieve tomorrow.') }}</p>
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
            <ul>
                @foreach([
                    ['envelope', $student?->email ?: auth()->user()->email],
                    ['telephone', $student?->phone],
                    ['person', $student?->gender ? __(ucfirst($student->gender)) : null],
                    ['house-door', $student?->address],
                    ['book', $student?->schoolClass?->name],
                ] as [$icon, $value])
                    @if($value)<li><i class="bi bi-{{ $icon }}" aria-hidden="true"></i><span>{{ $value }}</span></li>@endif
                @endforeach
                <li>
                    <i class="bi bi-people" aria-hidden="true"></i>
                    <span>
                        {{ __('Parent: :name', ['name' => $student?->parent?->name ?: ($student?->guardian_name ?: __('Not listed'))]) }}
                        <small class="d-block text-secondary">{{ $student?->parent?->email ?: __('No parent email on file') }}</small>
                    </span>
                </li>
            </ul>
        </section>

        <div class="sd-academics">
            <div class="sd-metrics">
                @foreach([
                    ['attendance', 'calendar2-check', $attendanceRate === null ? '—' : $attendanceRate.'%', 'Attendance', 'green'],
                    ['coursework', 'clipboard2-check', $assignmentCount, 'Upcoming assignments', 'purple'],
                    ['announcements', 'megaphone', $announcementCount, 'Announcements this week', 'blue'],
                ] as [$target, $icon, $value, $label, $tone])
                    <a class="sd-metric sd-{{ $tone }}" href="{{ route('dashboard', ['section' => $target]) }}">
                        <i class="bi bi-{{ $icon }} sd-icon" aria-hidden="true"></i>
                        <span><strong>{{ $value }}</strong><small>{{ __($label) }}</small></span>
                        <i class="bi bi-chevron-right sd-arrow" aria-hidden="true"></i>
                    </a>
                @endforeach
            </div>

            <div class="sd-study">
                <section class="sd-card" aria-labelledby="student-lessons-title" data-student-lessons
                    data-date="{{ $lessonDate->toDateString() }}" data-schedule-url="{{ route('dashboard.data') }}"
                    data-loading="{{ __('Loading lessons…') }}" data-error="{{ __('Could not load lessons. Select the date again to retry.') }}">
                    <header class="sd-heading">
                        <h2 id="student-lessons-title"><i class="bi bi-calendar3" aria-hidden="true"></i>{{ $lessonDate->isToday() ? __('Today’s lessons') : __('Lessons') }}</h2>
                        <a class="sd-view" href="{{ route('dashboard', ['section' => 'timetable', 'date' => $lessonDate->toDateString()]) }}">{{ __('View all') }} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                    </header>
                    <p class="sd-empty" data-lesson-status role="status" hidden></p>
                    <div data-lesson-content>
                        @forelse($lessonGroups as $program => $sessions)
                            @foreach($sessions as $session => $lessons)
                                @php
                                    $sessionIcon = match ($session) {
                                        'Morning' => 'sunrise',
                                        'Afternoon' => 'sun',
                                        'Evening' => 'moon',
                                        default => null,
                                    };
                                @endphp
                                <section class="sd-lesson-group">
                                    <h3 class="sd-lesson-group-heading">
                                        <span>{{ $program !== '' ? __($program === 'Japan' ? 'Japanese' : $program) : __('Other lessons') }}</span>
                                        <span class="sd-lesson-session">
                                            @if($sessionIcon)
                                                <span class="sd-session-icon sd-session-icon--{{ $sessionIcon }}" aria-hidden="true"></span>
                                            @else
                                                <i class="bi bi-clock" aria-hidden="true"></i>
                                            @endif
                                            {{ $session !== '' ? __($session) : __('Session not listed') }}
                                        </span>
                                    </h3>
                                    <ul class="sd-rows sd-timeline">
                                        @foreach($lessons as $lesson)
                                            <li data-lesson-start="{{ substr($lesson->starts_at, 0, 5) }}" data-lesson-end="{{ substr($lesson->ends_at, 0, 5) }}">
                                                <time>{{ \Illuminate\Support\Carbon::parse($lesson->starts_at)->format('g:i A') }} – {{ \Illuminate\Support\Carbon::parse($lesson->ends_at)->format('g:i A') }}</time>
                                                <span class="sd-icon" aria-hidden="true">
                                                    @if($lesson->subject)
                                                        @include('school.partials.subject-icon', ['name' => $lesson->subject->name])
                                                    @else
                                                        <i class="bi bi-book" aria-hidden="true"></i>
                                                    @endif
                                                </span>
                                                <span><strong>{{ $lesson->subject?->name ?? __('Study break') }}</strong>
                                                    @if($room = $lesson->classroom?->room_number ?? $lesson->room)<small>{{ __('Room :number', ['number' => $room]) }}</small>@endif
                                                    <small class="sd-live-lesson" data-current-lesson hidden>{{ $lesson->subject ? __('Studying now') : __('Break in progress') }}</small>
                                                </span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </section>
                            @endforeach
                        @empty
                            <p class="sd-empty">{{ $holiday ? __('School holiday. No class.') : __('No lessons scheduled for this day.') }}</p>
                        @endforelse
                    </div>
                </section>
                @include('school.partials.khmer-calendar', ['calendarClass' => 'sd-card khmer-calendar-stacked'])
            </div>
        </div>
    </div>

    <div class="sd-footer">
        <section class="sd-card" aria-labelledby="student-announcements-title">
            <header class="sd-heading">
                <h2 id="student-announcements-title"><i class="bi bi-megaphone" aria-hidden="true"></i>{{ __('Announcements') }}</h2>
                <a class="sd-view" href="{{ route('dashboard', ['section' => 'announcements']) }}">{{ __('View all') }} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
            </header>
            @if($announcement)
                <article class="sd-announcement">
                    <div class="sd-announcement-art" aria-hidden="true"></div>
                    <div><h3>{{ $announcement->title }}</h3><p>{{ \Illuminate\Support\Str::limit($announcement->body, 145) }}</p></div>
                    <time>{{ $announcement->published_at->translatedFormat('M j, Y') }}</time>
                </article>
            @else
                <p class="sd-empty">{{ __('No announcements yet.') }}</p>
            @endif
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
    <section class="sd-card" aria-labelledby="student-assignments-title">
        <header class="sd-heading">
            <h2 id="student-assignments-title"><i class="bi bi-file-earmark-text" aria-hidden="true"></i>{{ __('Upcoming assignments') }}</h2>
            <a class="sd-view" href="{{ route('dashboard', ['section' => 'coursework']) }}">{{ __('View all') }} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </header>
        <ul class="sd-rows">
            @forelse($assignments as $assignment)
                @php($days = (int) today()->diffInDays($assignment->due_date))
                <li>
                    <i class="bi bi-journal-text sd-icon" aria-hidden="true"></i>
                    <span><strong>{{ $assignment->title }}</strong><small>{{ $assignment->due_date->translatedFormat('M j, Y') }}</small></span>
                    <span class="sd-due">{{ $days === 0 ? __('Due today') : trans_choice('{1} :count day left|[2,*] :count days left', $days) }}</span>
                </li>
            @empty
                <li class="sd-empty">{{ __('No assignments to show.') }}</li>
            @endforelse
        </ul>
    </section>
</div>
