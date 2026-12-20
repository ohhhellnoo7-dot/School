@php
    $currentName = $first->teacher?->name ?? __('Unassigned');
    $actionLabel = $wholeClass ? ($first->teacher_id ? __('Replace teacher for all subjects') : __('Assign teacher')) : (!$replacement ? __('Unassign') : ($first->teacher_id ? __('Swap teacher') : __('Assign all open lessons')));
@endphp
<form method="post" class="my-1" data-change-class-teacher
      action="{{ route('timetables.teacher-sessions.change-class', $first->subject_id, false) }}">
    @if($wholeClass && request()->filled('period_id'))
        <input type="hidden" name="period_id" value="{{ request('period_id') }}">
    @endif
    @if($wholeClass)
        <input type="hidden" name="whole_class" value="1">
    @endif
    @if($classDays)<input type="hidden" name="class_days" value="{{ $classDays }}">@endif
    <input type="hidden" name="version" value="{{ $group['version'] }}">
    <input type="hidden" name="current_teacher" value="{{ $first->teacher_id ?? 0 }}">
    <input type="hidden" name="operation" value="{{ $replacement ? 'replace' : 'unassign' }}">
    @if($replacement)<input type="hidden" name="teacher_id" value="{{ $replacement->id }}">@endif
    <button type="submit" class="btn btn-sm {{ $replacement ? 'btn-primary' : 'btn-outline-danger' }}">
        <i class="bi {{ $wholeClass ? 'bi-person-check' : ($replacement ? 'bi-arrow-left-right' : 'bi-person-dash') }} me-1" aria-hidden="true"></i>
        {{ $actionLabel }}@if($replacement && $first->teacher_id) · {{ $currentName }}@endif
    </button>
    @if($wholeClass && $replacement && $first->teacher_id)
        <p class="small mb-0">{{ __(':new takes these lessons. :old becomes free at these times.', ['new' => $replacement->name, 'old' => $currentName]) }}</p>
    @endif
    <p class="small text-danger mb-0" data-session-error role="alert"></p>
</form>
