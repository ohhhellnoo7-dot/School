<nav class="attendance-shortcuts mb-2" aria-label="{{ __('Attendance days') }} · {{ $menuLabel }}">
    @foreach($attendanceDayDates as $label => $day)
        <a href="{{ route('dashboard', array_filter([
            'date' => $day->isToday() ? null : $day->toDateString(),
            'session' => $attendanceSession,
            'attendance_menu' => $menu,
        ]) + $weeklyQuery) }}"
            @if($day->isSameDay($reportDate)) class="is-selected" aria-current="true" @endif>{{ __($label) }}</a>
    @endforeach
</nav>
