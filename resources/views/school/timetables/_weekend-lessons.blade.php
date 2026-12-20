@php
    $weekendDays = ['Saturday', 'Sunday'];
    $timeRows = $weekendLessons->groupBy(fn ($lesson) => substr($lesson->starts_at, 0, 5).'|'.substr($lesson->ends_at, 0, 5))->sortKeys();
@endphp
<section class="mt-3" aria-labelledby="weekend-lessons-heading">
    <h2 id="weekend-lessons-heading" class="h5 px-3">{{ __('Weekend lessons') }}</h2>
    @if(($view ?? null) === 'teachers' && $weekendLessons->isNotEmpty())
        <p class="small px-3">
            {{ $weekendLessons->first()->teacher?->name }} (#{{ $selected }}) · {{ $academicYear }}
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
                        <th scope="col"><i class="bi bi-calendar2" aria-hidden="true"></i>{{ __($day) }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse($timeRows as $time => $lessons)
                    @php([$from, $to] = explode('|', $time))
                    <tr class="timetable-hour-row">
                        <th scope="row"><strong>{{ $from }}</strong><br>{{ $to }}</th>
                        @foreach($weekendDays as $day)
                            <td class="timetable-hour-cell day-{{ strtolower($day) }}">
                                @forelse($lessons->where('day', $day) as $entry)
                                    @include('school.timetables.lesson', ['showLessonDetails' => true])
                                @empty
                                    <span class="text-secondary">{{ __('No lesson scheduled') }}</span>
                                @endforelse
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="3" class="text-center text-secondary">{{ __('No lessons scheduled') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
