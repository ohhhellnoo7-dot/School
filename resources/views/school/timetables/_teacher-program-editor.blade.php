<form class="d-flex flex-wrap align-items-end gap-2 mt-2"
    action="{{ route('timetables.teacher-sessions.store', $teacher, false) }}" method="post" data-save-teacher-program>
    @csrf
    <input type="hidden" name="class_days" value="{{ $weekend ? 'weekend' : 'weekday' }}">
    @if($slot)
        <input type="hidden" name="slot" value="{{ $slot }}">
    @endif
    <input type="hidden" name="previous_program" value="{{ $currentProgram }}">
    <label>
        {{ $slot ? __('Session program') : __('Primary program') }}
        <select class="form-select" name="program" required>
            <option value="">{{ __('Select program') }}</option>
            @foreach($programOptions as $program)
                <option value="{{ $program }}" @selected($currentProgram === $program)>{{ __($program) }}</option>
            @endforeach
        </select>
    </label>
    @if($slot || $weekend)
        @include('school.timetables._session-subject', [
            'selectedProgram' => $currentProgram,
            'selectedSubjects' => $slot
                ? (($subjectsLocked ?? false)
                    ? ($defaultKhmerSubjects ?? [])
                    : ($sessions[$slot]['subjects'] ?? array_filter([$sessions[$slot]['subject'] ?? null]) ?: ($defaultKhmerSubjects ?? [])))
                : [],
            'subjectsLocked' => $subjectsLocked ?? false,
            'subjectSourceSlot' => $subjectSourceSlot ?? null,
        ])
    @else
        @include('school.timetables._session-subject', ['selectedProgram' => $currentProgram, 'primaryOnly' => true])
        @php($currentSubjects = $primaryQualifications->get($teacher->id, collect())->pluck('subject_name'))
        <fieldset class="w-100" data-khmer-program-subjects @disabled($currentProgram !== 'Khmer') @if($currentProgram !== 'Khmer') hidden @endif>
            <div class="row g-2">
                @foreach([0, 1] as $index)
                    <label class="col-sm">
                        {{ __('Subject :number', ['number' => $index + 1]) }}
                        <select class="form-select" name="subjects[]" required>
                            <option value="">{{ __('Choose subject') }}</option>
                            @foreach($khmerSubjects as $subject)
                                <option value="{{ $subject }}" @selected($currentSubjects->get($index) === $subject)>{{ $subject }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
            </div>
        </fieldset>
    @endif
    <button type="submit" class="btn btn-sm btn-primary" name="operation" value="{{ $slot ? 'change-session' : 'change-primary' }}">
        {{ __('Save program') }}
    </button>
    @if($currentProgram)
        <button type="submit" class="btn btn-sm btn-outline-danger" name="operation" value="{{ $slot ? 'stop-session' : 'stop-primary' }}" formnovalidate>
            {{ __('Stop program') }}
        </button>
    @endif
    <p class="w-100 mb-0 small text-danger" data-session-error role="alert"></p>
</form>
