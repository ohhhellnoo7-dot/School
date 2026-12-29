@php
    $source = $exchange['source'];
    $destination = $exchange['destination'];
    $time = substr($source->starts_at, 0, 5).'–'.substr($source->ends_at, 0, 5);
@endphp
<form method="post" class="my-2 p-2 border rounded-3" data-change-class-teacher
    action="{{ route('timetables.teacher-sessions.change-class', $source->subject_id, false) }}">
    <input type="hidden" name="operation" value="exchange_subject">
    <input type="hidden" name="class_days" value="{{ $classDays }}">
    <input type="hidden" name="current_teacher" value="{{ $source->teacher_id }}">
    <input type="hidden" name="teacher_id" value="{{ $teacher->id }}">
    <input type="hidden" name="source_lesson" value="{{ $source->id }}">
    <input type="hidden" name="version" value="{{ $exchange['source_version'] }}">
    <input type="hidden" name="exchange_lesson" value="{{ $destination->id }}">
    <input type="hidden" name="exchange_lesson_version" value="{{ $exchange['destination_version'] }}">
    <div class="small mb-1">
        {{ $source->subject->name }} · {{ __($source->day) }} · {{ $time }}
        <span class="text-secondary">{{ $source->schoolClass->label }} ↔ {{ $destination->schoolClass->label }}</span>
    </div>
    <button type="submit" class="btn btn-sm btn-primary">
        <i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>
        {{ __('Exchange classes') }} · {{ $destination->schoolClass->label }}
    </button>
    <p class="small text-danger mb-0" data-session-error role="alert"></p>
</form>
