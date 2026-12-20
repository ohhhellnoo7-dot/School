@php
    $currentName = $first->teacher?->name ?? __('Unassigned');
    $actionLabel = $wholeClass ? __('Swap teacher for all subjects') : (!$replacement ? __('Unassign') : ($first->teacher_id ? __('Swap teacher') : __('Assign all open lessons')));
@endphp
<form method="post" class="my-1" data-change-class-teacher
      action="{{ route('timetables.teacher-sessions.change-class', $first->subject_id, false) }}">
    @if($wholeClass)
        <input type="hidden" name="whole_class" value="1">
        @if($classDays)<input type="hidden" name="class_days" value="{{ $classDays }}">@endif
    @endif
    <input type="hidden" name="version" value="{{ $group['version'] }}">
    <input type="hidden" name="current_teacher" value="{{ $first->teacher_id ?? 0 }}">
    <input type="hidden" name="operation" value="{{ $replacement ? 'replace' : 'unassign' }}">
    @if($replacement)<input type="hidden" name="teacher_id" value="{{ $replacement->id }}">@endif
    <button type="submit" class="btn btn-sm {{ $replacement ? 'btn-primary' : 'btn-outline-danger' }}">
        <i class="bi {{ $replacement ? 'bi-arrow-left-right' : 'bi-person-dash' }} me-1" aria-hidden="true"></i>
        {{ $actionLabel }}@if($replacement && $first->teacher_id) · {{ $currentName }}@endif
    </button>
    <p class="small text-danger mb-0" data-session-error role="alert"></p>
</form>
