@if(in_array($teacherAttendanceStatus ?? null, ['present', 'absent', 'late', 'excused', 'unmarked'], true))
<span class="room-teacher-attendance is-{{ $teacherAttendanceStatus }}">{{ $teacherAttendanceStatus === 'unmarked' ? __('Not recorded') : __(ucfirst($teacherAttendanceStatus)) }}</span>
@endif
