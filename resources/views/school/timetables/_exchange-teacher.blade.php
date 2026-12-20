@php
    $destination = $exchange['class'];
    $incoming = $teacher->name.' → '.$first->schoolClass->label;
    $outgoing = ($first->teacher?->name ?? __("Replacement")).' → '.$destination->label;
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
        <div class="small">{{ $outgoing }}</div>
    @else
        <label class="small w-100">{{ __('Choose a teacher for :class', ['class' => $destination->label]) }}
            <select name="cover_teacher" class="form-select form-select-sm" required
                data-vacancy-warning="{{ __('Move :teacher to :target and leave :source without a teacher for these weekend lessons?', ['teacher' => $teacher->name, 'target' => $first->schoolClass->label, 'source' => $destination->label]) }}">
                <option value="">{{ __('Choose an option') }}</option>
                @foreach($teachers as $cover)
                    <option value="{{ $cover->id }}">{{ $cover->name }}</option>
                @endforeach
                <option value="0">{{ __('Leave :class unassigned', ['class' => $destination->name]) }}</option>
            </select>
        </label>
    @endif
    <button class="btn btn-sm btn-primary mt-2" type="submit">
        <i class="bi bi-arrow-left-right" aria-hidden="true"></i> {{ __('Exchange teacher') }}
    </button>
    <p class="small text-danger mb-0" data-session-error role="alert"></p>
</form>
