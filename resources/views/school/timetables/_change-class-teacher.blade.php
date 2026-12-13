@php
    $currentName = $first->teacher?->name ?? __('Unassigned');
    $scope = $first->subject->name.' · '.$first->schoolClass->label.' · '.trans_choice(':count lesson|:count lessons', $group['slots']->count());
    $actionLabel = !$replacement ? __('Unassign') : ($first->teacher_id ? __('Swap teacher') : __('Assign all open lessons'));
@endphp
<form method="post" class="my-1" data-change-class-teacher
      action="{{ route('timetables.teacher-sessions.change-class', $first->subject_id, false) }}"
      data-confirm="{{ $actionLabel }}?&#10;{{ $scope }}&#10;{{ $currentName }} → {{ $replacement?->name ?? __('Unassigned') }}">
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
