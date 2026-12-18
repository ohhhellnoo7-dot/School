@if($showPlanDates ?? false)
@php($subjects = $lessons->pluck('subject.name')->filter()->unique()->values())
@else
<section class="panel p-3"><div class="d-flex flex-wrap gap-3 mb-3"><span class="teacher-legend lesson">{{ __('Teaching') }}</span>@if(app(\App\Services\TeacherManagementService::class)->requiredBreaks($teacher))<span class="teacher-legend break">{{ __('Free Period') }}</span>@endif<span class="teacher-legend">{{ __('Available / Off duty') }}</span><span class="teacher-legend conflict">{{ __('Conflict') }}</span></div>
@endif
<div class="table-responsive"><table class="table teacher-weekly-grid"><thead><tr><th>{{ __('Time') }}</th>@foreach(\App\Services\TeacherManagementService::DAYS as $day)<th @if($showPlanDates ?? false) data-weekday="{{ $loop->index }}" @endif>{{ __($day) }}@if($showPlanDates ?? false)<small class="d-block">{{ $monday->copy()->addDays($loop->index)->format('M j') }}</small>@endif</th>@endforeach</tr></thead><tbody>
@php($windows = collect(\App\Services\TeacherManagementService::SESSIONS)->filter(fn ($hours, $session) => $session !== 'Evening' || $periods->contains(fn ($p) => substr($p->end_time, 0, 5) > '17:00') || $lessons->contains(fn ($s) => substr($s->ends_at, 0, 5) > '17:00')))
@php($windows = $scheduleSessions ?? $windows)
@foreach($windows as $session => [$from, $to])
@if(request()->filled('session') && request('session') !== $session) @continue @endif
<?php
    $sessionHasWork = $lessons->contains(fn ($lesson) => \App\Services\TeacherManagementService::overlaps($from, $to, $lesson->starts_at, $lesson->ends_at))
        || $breaks->contains(fn ($break) => \App\Services\TeacherManagementService::overlaps($from, $to, $break->start_time, $break->end_time))
        || $periods->contains(fn ($period) => ! $period->unavailable && \App\Services\TeacherManagementService::overlaps($from, $to, $period->start_time, $period->end_time));
?>
@if($sessionHasWork)
<tr class="teacher-session-divider teacher-session-{{ strtolower($session) }}"><th colspan="6" scope="colgroup"><i class="bi bi-{{ ['Morning' => 'sunrise', 'Afternoon' => 'sun', 'Evening' => 'moon-stars'][$session] }} me-2" aria-hidden="true"></i>{{ __($session) }} {{ __('session') }} <span>{{ $from }}&ndash;{{ $to }}</span></th></tr>
@endif
@for($minute = \App\Services\TeacherManagementService::minute($from); $minute + 60 <= \App\Services\TeacherManagementService::minute($to); $minute += 60)
@php($start = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60)) @php($end = sprintf('%02d:%02d', intdiv($minute+60, 60), ($minute+60)%60))
<?php
    $hasWork = $lessons->contains(fn ($lesson) => \App\Services\TeacherManagementService::overlaps($start, $end, $lesson->starts_at, $lesson->ends_at))
        || $breaks->contains(fn ($break) => \App\Services\TeacherManagementService::overlaps($start, $end, $break->start_time, $break->end_time))
        || collect(\App\Services\TeacherManagementService::DAYS)->contains(fn ($day) => $service->onDuty($teacher, $day, $start, $end));
?>
@if(! $hasWork) @continue @endif
<tr><th scope="row">{{ $start }}–{{ $end }}</th>@foreach(\App\Services\TeacherManagementService::DAYS as $day)
@php($dailyLessons = $lessons->filter(fn ($s) => $s->day === $day && \App\Services\TeacherManagementService::overlaps($start, $end, $s->starts_at, $s->ends_at)))
@php($dailyBreaks = $breaks->filter(fn ($b) => $b->weekday === $day && \App\Services\TeacherManagementService::overlaps($start, $end, $b->start_time, $b->end_time)))
@php($conflict = $dailyLessons->contains(fn ($a) => $dailyLessons->contains(fn ($b) => $a->id !== $b->id && \App\Services\TeacherManagementService::overlaps($a->starts_at, $a->ends_at, $b->starts_at, $b->ends_at))) || $dailyLessons->contains(fn ($s) => $dailyBreaks->contains(fn ($b) => \App\Services\TeacherManagementService::overlaps($s->starts_at, $s->ends_at, $b->start_time, $b->end_time))))
<?php
    $single = $dailyLessons->count() === 1 ? $dailyLessons->first() : null;
    $canSpan = $single && \App\Services\TeacherManagementService::duration($single->starts_at, $single->ends_at) % 60 === 0
        && !$breaks->contains(fn ($b) => $b->weekday === $day && \App\Services\TeacherManagementService::overlaps($single->starts_at, $single->ends_at, $b->start_time, $b->end_time))
        && !$lessons->contains(fn ($s) => $s->id !== $single->id && $s->day === $day && \App\Services\TeacherManagementService::overlaps($single->starts_at, $single->ends_at, $s->starts_at, $s->ends_at));
    $span = $canSpan ? max(1, (int) ceil((min(\App\Services\TeacherManagementService::minute($single->ends_at), \App\Services\TeacherManagementService::minute($to)) - $minute) / 60)) : 1;
?>
@if($canSpan && \App\Services\TeacherManagementService::minute($single->starts_at) < $minute) @continue @endif
<td @if($showPlanDates ?? false) data-weekday="{{ $loop->index }}" @endif rowspan="{{ $span }}" class="{{ $conflict ? 'teacher-cell-conflict' : '' }}">@if($conflict)<strong class="text-danger d-block">{{ __('Review conflict') }}</strong>@endif
@foreach($dailyLessons as $slot)
@if($showPlanDates ?? false)
<article title="{{ $slot->subject?->schoolClass?->label }} · {{ substr($slot->starts_at, 0, 5) }}–{{ substr($slot->ends_at, 0, 5) }}" class="plan-lesson tone-{{ min(2, (int)$subjects->search($slot->subject?->name)) }}">
    <i class="bi bi-book"></i>
    <div><strong>{{ $slot->subject?->name }}</strong><br>{{ $slot->subject?->schoolClass?->name }} · {{ $slot->subject?->schoolClass?->section }}
    <small class="d-block"><i class="bi bi-geo-alt"></i> {{ __('Room') }} {{ $slot->room ?: __('Not assigned') }}</small>
    <small class="{{ $span > 1 || substr($slot->starts_at, 0, 5) !== $start || substr($slot->ends_at, 0, 5) !== $end ? 'd-block' : 'visually-hidden' }}">{{ substr($slot->starts_at, 0, 5) }}–{{ substr($slot->ends_at, 0, 5) }}</small></div>
</article>
@else
<article class="teacher-lesson-card"><span class="teacher-lesson-session teacher-session-{{ strtolower($session) }}">{{ __($session) }}</span><strong>{{ $slot->subject?->name }}</strong><span>{{ $slot->subject?->schoolClass?->label }} · {{ __('Room') }} {{ $slot->room ?: __('Not assigned') }}</span><small>{{ substr($slot->starts_at, 0, 5) }}–{{ substr($slot->ends_at, 0, 5) }}</small></article>
@endif
@endforeach
@foreach($dailyBreaks as $b)<article class="teacher-break-card"><strong>{{ __('FREE PERIOD') }}</strong><span>{{ __('1 HOUR') }}</span><small>{{ substr($b->start_time, 0, 5) }}–{{ substr($b->end_time, 0, 5) }}</small></article>@endforeach
@if($dailyLessons->isEmpty() && $dailyBreaks->isEmpty())<span @if($showPlanDates ?? false) class="plan-empty" title="{{ __($service->onDuty($teacher, $day, $start, $end) ? 'Available' : 'Off duty') }}" @else class="small text-secondary" @endif>{{ __($service->onDuty($teacher, $day, $start, $end) ? 'Available' : 'Off duty') }}</span>@endif</td>@endforeach</tr>
@endfor @endforeach
</tbody></table></div>
@if($showPlanDates ?? false)
<footer class="plan-key">
    <strong>{{ __('Legend') }}</strong>
    @foreach($subjects->take(2) as $name)<span class="tone-{{ $loop->index }}">{{ $name }}</span>@endforeach
    @if($subjects->count() > 2)<span class="tone-2">{{ __('Other subjects') }}</span>@endif
    <div><i class="bi bi-geo-alt"></i> {{ __('Room') }}</div>
    <div><i class="bi bi-people"></i> {{ __('Grade') }} · {{ __('Class') }}</div>
</footer>
@else
</section>
@endif
