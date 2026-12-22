@php
    $name = $weeklySubjects[$id]['name'];
    $sources = $periodLessons->filter(fn ($lesson) => $lesson->subject_id != $id
        && $minuteOf($lesson->ends_at) - $minuteOf($lesson->starts_at) === 60);
    $own = $periodLessons->where('subject_id', $id);
    $canGive = $minutes % 60 === 0 && $own->sum(fn ($lesson) =>
        $minuteOf($lesson->ends_at) - $minuteOf($lesson->starts_at)) === $minutes;
    $rules = app(\App\Services\LessonManagementService::class);
    $url = route('timetables.class-records.allocate', [], false);
@endphp
@if($sources->isNotEmpty() || $canGive)
    <details class="class-record-hour-transfer" name="class-hour-choice">
        <summary>{{ $name }} <strong>{{ $formatMinutes($minutes) }}</strong></summary>
        @if($sources->isNotEmpty())
            <form data-evening-transfer action="{{ $url }}" data-subject="{{ $name }}" data-success="{{ __('Weekly hours updated.') }}">
                <label>{{ __('Take 1 hour from') }}
                    <select name="slot" class="form-select form-select-sm" required>
                        <option value="">{{ __('Choose subject, day and time') }}</option>
                        @foreach($sources as $lesson)
                            <option value="{{ $lesson->id }}" data-version="{{ $rules->version($lesson) }}">{{ $lesson->subject->name }} · {{ __($lesson->day) }} {{ substr($lesson->starts_at, 0, 5) }}–{{ substr($lesson->ends_at, 0, 5) }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="btn btn-sm btn-primary">{{ __('Add 1 hour') }} · {{ $name }} → {{ $formatMinutes($minutes + 60) }}</button>
                <span class="text-danger" role="alert"></span>
            </form>
        @endif
        @if($canGive)
            <form data-evening-transfer action="{{ $url }}" data-success="{{ __('Weekly hours updated.') }}">
                @foreach($own as $lesson)
                    <input type="hidden" value="{{ $lesson->id }}" data-version="{{ $rules->version($lesson) }}">
                @endforeach
                <input type="hidden" name="hours" value="{{ $minutes / 60 }}">
                <label>{{ __('Give all :hours to', ['hours' => $formatMinutes($minutes)]) }}
                    <select name="recipient" class="form-select form-select-sm" required>
                        <option value="">{{ __('Choose subject') }}</option>
                        @foreach($periodMinutes->except($id) as $other => $amount)
                            <option value="{{ $weeklySubjects[$other]['name'] }}">{{ $weeklySubjects[$other]['name'] }} · {{ $formatMinutes($amount) }} → {{ $formatMinutes($amount + $minutes) }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Remove :subject', ['subject' => $name]) }}</button>
                <small>{{ __('Only lessons in the selected evening session will change.') }}</small>
                <span class="text-danger" role="alert"></span>
            </form>
        @endif
    </details>
@else
    {{ $name }} <strong>{{ $formatMinutes($minutes) }}</strong>
@endif
