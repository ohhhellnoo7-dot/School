@php
    $source = $exchange['source'];
    $destination = $exchange['destination'];
    $sourceFirst = $source->first();
    $destinationFirst = $destination->first();
    $hours = $source->count();
    $destinationClasses = $destination->map(fn ($lesson) => $lesson->schoolClass->label)->unique()->join(', ');
@endphp
<form method="post" class="my-2 p-2 border rounded-3" data-change-class-teacher
    action="{{ route('timetables.teacher-sessions.change-class', $sourceFirst->subject_id, false) }}">
    <input type="hidden" name="operation" value="exchange_subject">
    <input type="hidden" name="class_days" value="{{ $classDays }}">
    <input type="hidden" name="current_teacher" value="{{ $sourceFirst->teacher_id }}">
    <input type="hidden" name="teacher_id" value="{{ $teacher->id }}">
    @foreach($source as $lesson)<input type="hidden" name="source_lessons[]" value="{{ $lesson->id }}">@endforeach
    <input type="hidden" name="version" value="{{ $exchange['source_version'] }}">
    @foreach($destination as $lesson)<input type="hidden" name="exchange_lessons[]" value="{{ $lesson->id }}">@endforeach
    <input type="hidden" name="exchange_lesson_version" value="{{ $exchange['destination_version'] }}">
    <div class="small mb-1">
        {{ $sourceFirst->subject->name }} · {{ $hours }} {{ __('hours') }}
        <span class="text-secondary">{{ $sourceFirst->schoolClass->label }} ↔ {{ $destinationFirst->schoolClass->label }}</span>
    </div>
    <button type="submit" class="btn btn-sm btn-primary">
        <i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>
        {{ __('Exchange classes') }} · {{ $destinationClasses }}
    </button>
    <p class="small text-danger mb-0" data-session-error role="alert"></p>
</form>
