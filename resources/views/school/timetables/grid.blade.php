@if($classDraftSlots?->isNotEmpty() ?? false)
    @include('school.timetables._class-draft-grid')
@else
@if(!empty($curriculum['unknown']))<div class="alert alert-warning">Weekly curriculum hours are not configured. Timetable completeness cannot be verified; empty periods have not been filled automatically.</div>@endif
@if(!empty($curriculum['unknown']) && auth()->user()->role === 'administrator')
<form method="post" action="{{ route('timetables.curriculum.setup') }}" class="panel p-3 mb-3">@csrf<p>Set missing weekly hours for all classes using school defaults. Existing configured hours and lessons are preserved. You can adjust the allocations in Scheduling Settings.</p><label class="d-block mb-2"><input type="checkbox" name="use_school_defaults" value="1" required> Use school defaults for missing weekly hours</label><button class="btn btn-primary">Configure missing curriculum for all classes</button></form>
@endif
@if(!empty($curriculum['missing']))<div class="alert alert-warning">Incomplete timetable: required curriculum hours are missing for {{ implode(', ',$curriculum['missing']) }}. Check teacher qualifications, working hours, workload limits, and classroom reservations before generating the remaining lessons.</div>@endif
@if(!empty($curriculum['excess']))<div class="alert alert-warning">Scheduled hours exceed the weekly curriculum for {{ implode(', ', $curriculum['excess']) }}. Review these lessons against Scheduling Settings.</div>@endif
@foreach($pendingTeacherSessions ?? [] as $assignment)
    <p class="alert alert-info mb-2"><strong>{{ $assignment['label'] }} &middot; {{ __($assignment['program']) }}</strong> &mdash; {{ __('No schedule yet') }}</p>
@endforeach
@if(!empty($teacherId) && $lessons->isEmpty() && empty($classTimetableLessonIds?->count()) && empty($pendingTeacherSessions?->count()))<p class="alert alert-info">{{ __('You have no lessons scheduled for this selection.') }}</p>@endif
@if(empty($teacherId) && ($view ?? null) === 'teachers' && !empty($subjectSearch))<p class="small text-secondary px-3 pt-3">{{ $subjectSearch }} lessons are highlighted. Other subjects remain visible in muted cards and still count as busy time.</p>@endif
@php
    $studentSession = ($view ?? null) === 'students' ? $classes->firstWhere('id', $selected)?->session : null;
    $sessionGroups = collect($periods)->groupBy(function ($period) use ($studentSession) {
        if ($studentSession) return $studentSession;
        $minute = \App\Services\TeacherManagementService::minute($period[0]);
        return $minute < 12 * 60 ? 'Morning' : ($minute < 17 * 60 ? 'Afternoon' : 'Evening');
    }, true);
    if ($view === 'classrooms' && $lessons->isNotEmpty()) {
        // Keep every slot in an occupied session, including multi-hour continuations.
        $occupied = [];
        foreach ($cells as $dayCells) {
            $occupied += $dayCells;
        }
        $sessionGroups = $sessionGroups->filter(fn ($slots) => $slots->intersectByKeys($occupied)->isNotEmpty());
    }
    $sessionIcons = ['Morning'=>'sunrise', 'Afternoon'=>'sun', 'Evening'=>'moon-stars'];
    $weekendCohort = ($view === 'classrooms' && (
        request('class_days') === 'weekend'
        || ($lessons->isNotEmpty() && $lessons->every(fn ($lesson) => in_array($lesson->day, \App\Services\TeacherManagementService::WEEKEND_DAYS, true)))
    ))
        || ($studentSession && $classes->firstWhere('id', $selected)?->classGroup?->class_days === 'weekend');
    [$weekendLessons, $outsideWeekdayLessons] = $outside->partition(fn ($lesson) => in_array($lesson->day, ['Saturday', 'Sunday'], true));
    if (($view ?? null) === 'teachers') {
        $weekendLessons = $weekendLessons->where('teacher_id', $selected);
    }
@endphp
@unless($weekendCohort || $sessionGroups->isEmpty())
<div class="panel timetable-scroll"><table class="shared-timetable weekday-timetable"><caption>{{ __('Weekly schedule — Monday–Friday') }}</caption><thead><tr><th scope="col"><i class="bi bi-clock" aria-hidden="true"></i> {{ __('Time') }}</th>@foreach(\App\Services\TeacherManagementService::DAYS as $day)<th scope="col" class="day-{{ strtolower($day) }}"><i class="bi bi-calendar2" aria-hidden="true"></i>
    @if($parentSchedule ?? null)
        <span class="parent-timetable-day">
            <strong>{{ __($day) }}</strong>
            <time datetime="{{ $parentSchedule['weekStart']->addDays($loop->index)->toDateString() }}">{{ $parentSchedule['weekStart']->addDays($loop->index)->translatedFormat('M j') }}</time>
        </span>
    @else
        {{ __($day) }}
    @endif
</th>@endforeach</tr></thead>
@foreach($sessionGroups as $sessionName => $sessionPeriods)
<tbody class="timetable-session-group" aria-label="{{ $sessionName }} schedule">
<tr class="timetable-session-heading session-{{ strtolower($sessionName) }}"><th colspan="6" scope="rowgroup"><span class="timetable-session-title"><i class="bi bi-{{ $sessionIcons[$sessionName] }}" aria-hidden="true"></i> {{ $sessionName }} schedule</span><span class="timetable-session-hours">{{ $sessionPeriods->first()[0] }}–{{ $sessionPeriods->last()[1] }}</span></th></tr>
@foreach($sessionPeriods as $index => [$from,$to])<tr class="timetable-hour-row"><th scope="row">@isset($eveningLabels[$from])<small class="d-block">{{ __($eveningLabels[$from]) }}</small>@endisset<strong>{{ $from }}</strong>@if(auth()->user()->role === 'parent') &ndash; @else<br>@endif{{ $to }}</th>
@foreach(\App\Services\TeacherManagementService::DAYS as $day)
@php
    $cell = $cells[$day][$index] ?? null;
    $free = $breaks->first(fn ($break) => $break->weekday === $day && substr($break->start_time, 0, 5) === $from);
    $continuation = $cell === false;
    if ($continuation) {
        for ($previous = $index - 1; $previous >= 0; $previous--) {
            $candidate = $cells[$day][$previous] ?? null;
            if (is_array($candidate) && $previous + $candidate['span'] > $index) {
                $cell = $candidate;
                break;
            }
        }
        if ($cell === false) $cell = null;
    }
@endphp
<td class="timetable-hour-cell day-{{ strtolower($day) }}">
@if($cell && $cell['lessons']->count() > 1 && $cell['lessons']->contains(fn ($entry) => !isset($classTimetableLessonIds[$entry->id])))<article class="timetable-conflict-card"><strong>CONFLICT DETECTED</strong><p>{{ $cell['lessons']->count() }} lessons assigned</p>@if(auth()->user()->role === 'administrator')<a href="{{ route('timetables.conflicts', $cell['lessons']->first()) }}">View Conflict</a>@endif</article>
@elseif($cell)
    @foreach($cell['lessons'] as $entry)
        @include('school.timetables.lesson', ['entry' => $entry, 'continuation' => $continuation])
    @endforeach
@elseif(auth()->user()->role === 'parent')<span class="parent-timetable-empty" aria-label="{{ __('No lesson scheduled') }}">&mdash;</span>
@elseif(auth()->user()->role === 'administrator' && $view === 'teachers' && $selected && !$free)
    <button type="button" class="btn btn-sm btn-outline-secondary m-2" aria-haspopup="dialog"
        data-teacher-slot="{{ $selected }}" data-year="{{ $academicYear }}" data-day="{{ $day }}"
        data-start="{{ $from }}" data-end="{{ $to }}">{{ __('Find classes') }}</button>
@else <span class="text-secondary">{{ $free ? 'Designated teacher free period' : ((empty($teacherId) && ($view ?? null) === 'students' && $classes->firstWhere('id', $selected)?->program === 'Khmer') ? 'INCOMPLETE: required lesson missing' : 'No lesson scheduled') }}</span>@endif
</td>@endforeach</tr>@endforeach
</tbody>
@endforeach
</table></div>
@endunless
@if($weekendCohort || $weekendLessons->isNotEmpty())
    @include('school.timetables._weekend-lessons')
@endif
@if($outsideWeekdayLessons->isNotEmpty())<section class="panel p-3 mt-3"><h2 class="h5">Lessons outside the configured grid</h2><p>These records need review and are shown in full.</p>@foreach($outsideWeekdayLessons as $entry)@include('school.timetables.lesson')@endforeach</section>@endif
@endif
