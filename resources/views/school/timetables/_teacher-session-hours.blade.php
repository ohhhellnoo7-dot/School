@php
    $session = $assignment['session'];
    $program = $assignment['program'];
    $service = \App\Services\TeacherManagementService::class;
    $isSwap = $swapSlots->isNotEmpty();
    $hours = $assignment['hours'];
    if ($hours === null || (!$isSwap && !$showDays && !$classDays)) {
        $sessionLessons = $teacherLessons->where('session', $session)->where('program', $program);
    }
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
    $timeRows = \App\Support\TeacherSessionPrograms::sessionTimeRows(
        $start, $end, $isSwap ? $teacherLessons->concat($swapSlots) : []
    );
    $clock = fn ($minute) => sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    $busyCells = \App\Support\TeacherSessionPrograms::gridMatches($timeRows, $teacherLessons);
    $targetCells = \App\Support\TeacherSessionPrograms::gridMatches($timeRows, $swapSlots);
    $gridDays = $days;
    if (!$showDays && !$classDays) {
        $gridDays = $service::DAYS;
        foreach ($service::WEEKEND_DAYS as $day) {
            if (($isSwap ? $teacherLessons : $sessionLessons)->contains('day', $day) || $swapSlots->contains('day', $day)) $gridDays[] = $day;
        }
    }
@endphp
<div class="mt-2">
    <table class="table table-sm teacher-session-hours-grid text-center align-middle mb-0" aria-label="{{ __(':session schedule for :teacher', ['session' => $isSwap ? __('Weekly') : $assignment['label'], 'teacher' => $teacher->name]) }}">
        <caption class="small py-1">
            <span class="me-2"><span class="teacher-session-slot teacher-session-slot-busy" aria-hidden="true">●</span> {{ __('Scheduled') }}</span>
            <span><span class="teacher-session-slot teacher-session-slot-open" aria-hidden="true">✓</span> {{ __('Open') }}</span>
        </caption>
        <thead>
            <tr>
                <th scope="col">{{ __('Time') }}</th>
                @foreach($gridDays as $day)
                    <th scope="col"><abbr title="{{ __($day) }}">{{ __(substr($day, 0, 3)) }}</abbr></th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($timeRows as [$minute, $stop])
                @php
                    $from = $clock($minute);
                    $to = $clock($stop);
                @endphp
                <tr>
                    <th scope="row">@if(in_array($program, $splitPrograms))
                        @foreach($slots as $key => $choices)
                            @if(isset($choices[$program]['period']) && $choices[$program]['start'] <= $from && $choices[$program]['end'] > $from)
                                <small class="d-block">{{ $sessionLabel($key) }}</small>
                            @endif
                        @endforeach
                    @endif{{ $from }}–{{ $to }}</th>
                    @foreach($gridDays as $day)
                        @php($busy = isset($busyCells[$minute][$day]))
                        @php($target = $targetCells[$minute][$day] ?? null)
                        @php($matchesLesson = $target || ($assignmentLesson && $assignment['session'] === $classSession && $assignmentLesson->day === $day
                            && $service::overlaps($from, $to, $assignmentLesson->starts_at, $assignmentLesson->ends_at)))
                        @php($availableMatch = $target && !$busy && !isset($swapErrors[$teacher->id][$target->id]))
                        <td><span @class([
                            'teacher-session-slot', 'teacher-session-slot-busy' => $busy, 'teacher-session-slot-open' => ! $busy,
                            'timetable-slot-match' => $matchesLesson,
                            'timetable-slot-pending' => $target ? $availableMatch : ($matchesLesson && !$assignmentLesson->teacher_id),
                        ])
                            title="{{ $busy ? __('Scheduled') : __('Open') }}">
                            <span aria-hidden="true">{{ $busy ? '●' : '✓' }}</span>
                            <span class="visually-hidden">{{ $busy ? __('Scheduled') : __('Open') }}</span>
                            @if($matchesLesson)<span class="visually-hidden">{{ __('Matches the selected lesson time') }}</span>@endif
                        </span></td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
