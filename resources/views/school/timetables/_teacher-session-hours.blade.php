@php
    $session = $assignment['session'];
    $program = $assignment['program'];
    $service = \App\Services\TeacherManagementService::class;
    $sessionLessons = $teacherLessons->where('session', $session)->where('program', $program);
    $hours = $assignment['hours'];
    if ($hours === null) {
        $defaults = config("classrooms.program_session_hours.$program.$session", config("classrooms.sessions.$session", [
            'starts_at' => $sessionLessons->min('starts_at'),
            'ends_at' => $sessionLessons->max('ends_at'),
        ]));
        $hours = [
            'start' => min($defaults['starts_at'], $sessionLessons->min('starts_at') ?? $defaults['starts_at']),
            'end' => max($defaults['ends_at'], $sessionLessons->max('ends_at') ?? $defaults['ends_at']),
        ];
    }
    $start = $service::minute($hours['start']);
    $end = $service::minute($hours['end']);
    $clock = fn ($minute) => sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    $lessonsByDay = $teacherLessons->groupBy('day');
    $days = $service::DAYS;
    foreach ($service::WEEKEND_DAYS as $day) {
        if ($sessionLessons->where('day', $day)->isNotEmpty()) $days[] = $day;
    }
@endphp
<div class="table-responsive mt-2">
    <table class="table table-sm text-center align-middle mb-0" aria-label="{{ __(':session schedule for :teacher', ['session' => $assignment['label'], 'teacher' => $teacher->name]) }}">
        <thead>
            <tr>
                <th scope="col">{{ __('Time') }}</th>
                @foreach($days as $day)
                    <th scope="col"><abbr title="{{ __($day) }}">{{ __(substr($day, 0, 3)) }}</abbr></th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @for($minute = $start; $minute < $end; $minute += 60)
                @php
                    $from = $clock($minute);
                    $to = $clock(min($minute + 60, $end));
                @endphp
                <tr>
                    <th scope="row" class="text-nowrap">{{ $from }}–{{ $to }}</th>
                    @foreach($days as $day)
                        @php($busy = $lessonsByDay->get($day, collect())->contains(fn ($lesson) => $service::overlaps($from, $to, $lesson->starts_at, $lesson->ends_at)))
                        <td><span @class(['teacher-session-slot', 'teacher-session-slot-busy' => $busy, 'teacher-session-slot-open' => ! $busy])>{{ $busy ? __('Scheduled') : __('Open') }}</span></td>
                    @endforeach
                </tr>
            @endfor
        </tbody>
    </table>
</div>
