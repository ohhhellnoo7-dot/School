<section class="panel dashboard-children mb-3" aria-labelledby="dashboard-children-title">
    <header class="panel-header">
        <div class="dashboard-panel-title">
            <span><i class="bi bi-people" aria-hidden="true"></i></span>
            <h2 id="dashboard-children-title">{{ __('My children') }}</h2>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @if(auth()->user()->role === 'parent' && $dashboardChildren->count() > 1)
                <a class="btn btn-primary" href="{{ route('finance.family-payment') }}"><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>{{ __('Student payment') }}</a>
            @endif
            <a class="text-link" href="{{ route('students.index') }}">{{ __('Open family dashboard') }} <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </div>
    </header>
    <ul class="dashboard-child-list">
        @foreach($dashboardChildren as $child)
            @php
                $attendanceStatus = $childAttendanceToday->get($child->id)?->status ?? 'unmarked';
                $attendanceLabel = match ($attendanceStatus) {
                    'present' => __('Present'),
                    'absent' => __('Absent'),
                    'excused' => __('Excused'),
                    'late' => __('Late'),
                    default => __('Not marked'),
                };
            @endphp
            <li>
                <div class="dashboard-child-info">
                    <span class="child-attendance-portrait" data-attendance="{{ $attendanceStatus }}">
                        @include('school.partials.avatar', ['person' => $child])
                    </span>
                    <div>
                        <a href="{{ route('students.family.show', $child) }}"><strong>{{ $child->name }}</strong></a>
                        <small>{{ $child->schoolClass?->label ?? __('No class recorded') }}</small>
                        <small>{{ __('Today’s attendance: :status', ['status' => $attendanceLabel]) }}</small>
                    </div>
                </div>
                <nav aria-label="{{ __('Quick links for :name', ['name' => $child->name]) }}">
                    @if(auth()->user()->role === 'parent' && $child->studyClasses->pluck('session')->intersect(\App\Support\AttendanceSession::OPTIONS)->isNotEmpty())
                        <button class="btn btn-sm btn-outline-primary" type="button" data-open-excuse="{{ $child->id }}" aria-haspopup="dialog" aria-controls="family-excuse-dialog"><i class="bi bi-calendar-check me-1" aria-hidden="true"></i>{{ __('Request permission') }}</button>
                    @endif
                    @if(auth()->user()->role === 'parent' && $dashboardChildren->count() === 1 && $child->status === 'active')
                        <a class="btn btn-sm btn-primary" href="{{ route('finance.family-payment', ['student' => $child->id]) }}"><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>{{ __('Student payment') }}</a>
                    @endif
                    @foreach(['attendance' => 'Attendance', 'timetable' => 'Timetable', 'results' => 'Results', 'fees' => 'Fees'] as $tab => $label)
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('students.family.show', [$child, 'tab' => $tab]) }}">{{ __($label) }}</a>
                    @endforeach
                </nav>
            </li>
        @endforeach
    </ul>
</section>
