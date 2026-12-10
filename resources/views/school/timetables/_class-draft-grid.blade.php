@php
    $draftDays = $classDraftSlots->pluck('day')->unique();
    $weekdays = \App\Services\TeacherManagementService::DAYS;
    $days = $draftDays->intersect($weekdays)->isNotEmpty() ? $weekdays : [];
    $days = [...$days, ...$draftDays->intersect(\App\Services\TeacherManagementService::WEEKEND_DAYS)->values()];
    $times = $classDraftSlots->groupBy('from')->sortKeys();
@endphp
<div class="panel timetable-scroll">
    <table class="shared-timetable weekday-timetable" data-class-draft-grid>
        <caption>{{ __('Draft weekly schedule') }}</caption>
        <thead>
            <tr><th scope="col">{{ __('Time') }}</th>
                @foreach($days as $day)<th scope="col" class="day-{{ strtolower($day) }}">{{ __($day) }}</th>@endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($times as $from => $slots)
                <tr class="timetable-hour-row">
                    <th scope="row">{{ $from }}–{{ $slots->max('to') }}</th>
                    @foreach($days as $day)
                        @php($slot = $slots->firstWhere('day', $day))
                        <td class="timetable-hour-cell day-{{ strtolower($day) }}">
                            @if($slot && ($subject = $classDraftSubjects->get($slot['subject_id'])))
                                <article class="shared-lesson">
                                    <strong>{{ $subject }}</strong>
                                    <p>{{ $slot['from'] }}–{{ $slot['to'] }}</p>
                                    <p>{{ $classDraftTeachers->get($slot['teacher_id']) ?? __('Teacher unassigned') }}</p>
                                </article>
                            @elseif($slot)
                                <span class="text-secondary">{{ $slot['from'] }}–{{ $slot['to'] }}</span>
                            @else
                                <span aria-label="{{ __('No draft slot') }}">&mdash;</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
