@php
    $destination = $exchange['class'];
    $incoming = $teacher->name.' → '.$first->schoolClass->label;
@endphp
<form method="post" class="my-2 p-2 border rounded-3" data-change-class-teacher
    action="{{ route('timetables.teacher-sessions.change-class', $first->subject_id, false) }}">
    <input type="hidden" name="operation" value="exchange">
    @if($chosenSlot)
        <input type="hidden" name="period_id" value="{{ request('period_id') }}">
        <strong>{{ $sessionLabel($chosenSlot) }}</strong>
    @endif
    <input type="hidden" name="whole_class" value="1">
    <input type="hidden" name="class_days" value="{{ $classDays }}">
    <input type="hidden" name="current_teacher" value="{{ $first->teacher_id ?? 0 }}">
    <input type="hidden" name="teacher_id" value="{{ $teacher->id }}">
    <input type="hidden" name="version" value="{{ $group['version'] }}">
    <input type="hidden" name="exchange_class" value="{{ $destination->id }}">
    <input type="hidden" name="exchange_version" value="{{ $exchange['version'] }}">
    <div class="small">{{ $incoming }}</div>
    @if($first->teacher_id)
        <div class="small">{{ $first->teacher->name }} → {{ $destination->label }}</div>
    @else
        <input type="hidden" name="cover_teacher" value="0">
        <input type="hidden" name="confirm_vacancy" value="1">
        <div class="small fw-semibold">{{ __(':class will be unassigned.', ['class' => $destination->label]) }}</div>
    @endif
    <button class="btn btn-sm btn-primary mt-2" type="submit">
        <i class="bi bi-arrow-left-right" aria-hidden="true"></i> {{ __('Exchange teacher') }}
    </button>
    <p class="small text-danger mb-0" data-session-error role="alert"></p>
</form>
