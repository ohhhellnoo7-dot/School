@php
    $weekendDays = \App\Services\TeacherManagementService::WEEKEND_DAYS;
    $weekendSessions = $weekendLessons->sortBy('starts_at')->groupBy(fn ($lesson) => match (true) {
        $lesson->starts_at < '12:00' => 'Morning',
        $lesson->starts_at < '17:00' => 'Afternoon',
        default => 'Evening',
    });
@endphp
<section @class(['mt-3' => !$weekendCohort]) aria-labelledby="weekend-lessons-heading">
    <h2 id="weekend-lessons-heading" @class(['h5 px-3', 'visually-hidden' => $weekendCohort])>{{ __('Weekend lessons') }}</h2>
    @if(($view ?? null) === 'teachers' && $weekendLessons->isNotEmpty())
        <p class="small px-3">
            {{ $weekendLessons->first()->teacher?->name }} · {{ $academicYear }}
            @foreach($weekendLessons->groupBy('school_class_id') as $classLessons)
                <span class="d-block">{{ $classLessons->first()->schoolClass?->label }} · {{ trans_choice('{1} :count lesson|[2,*] :count lessons', $classLessons->count()) }}</span>
            @endforeach
        </p>
    @endif
    <div class="panel timetable-scroll" role="region" aria-labelledby="weekend-lessons-heading" tabindex="0">
        <table class="shared-timetable weekend-timetable" aria-labelledby="weekend-lessons-heading">
            <thead>
                <tr>
                    <th scope="col"><i class="bi bi-clock" aria-hidden="true"></i>{{ __('Time') }}</th>
                    @foreach($weekendDays as $day)
                        <th scope="col" class="day-{{ strtolower($day) }}"><i class="bi bi-calendar2" aria-hidden="true"></i> {{ __($day) }}</th>
                    @endforeach
                </tr>
            </thead>
            @forelse($weekendSessions as $sessionName => $entries)
            <tbody class="timetable-session-group" aria-label="{{ $sessionName }} schedule">
                <tr class="timetable-session-heading session-{{ strtolower($sessionName) }}">
                    <th colspan="3" scope="rowgroup">
                        <span class="timetable-session-title"><i class="bi bi-{{ $sessionIcons[$sessionName] }}" aria-hidden="true"></i> {{ $sessionName }} schedule</span>
                        <span class="timetable-session-hours">{{ substr($entries->min('starts_at'), 0, 5) }}&ndash;{{ substr($entries->max('ends_at'), 0, 5) }}</span>
                    </th>
                </tr>
                @foreach($entries->groupBy(fn ($lesson) => substr($lesson->starts_at, 0, 5).'|'.substr($lesson->ends_at, 0, 5))->sortKeys() as $time => $rowLessons)
                    @php([$from, $to] = explode('|', $time))
                    <tr class="timetable-hour-row">
                        <th scope="row">@isset($eveningLabels[$from])<small class="d-block">{{ __($eveningLabels[$from]) }}</small>@endisset<strong>{{ $from }}</strong><br>{{ $to }}</th>
                        @foreach($weekendDays as $day)
                            <td class="timetable-hour-cell day-{{ strtolower($day) }}">
                                @forelse($rowLessons->where('day', $day) as $entry)
                                    @include('school.timetables.lesson', ['showLessonDetails' => true, 'continuation' => false])
                                @empty
                                    <span class="text-secondary">{{ __('No lesson scheduled') }}</span>
                                @endforelse
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
            @empty
                <tbody><tr><td colspan="3" class="text-center text-secondary">{{ __('No lessons scheduled') }}</td></tr></tbody>
            @endforelse
        </table>
    </div>
</section>
