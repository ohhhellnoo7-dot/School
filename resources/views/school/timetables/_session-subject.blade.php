<div class="small text-secondary w-100" data-all-subjects @if(!$selectedProgram || $selectedProgram === 'Khmer') hidden @endif>
    <strong>{{ __('All subjects') }}</strong>
    <span>{{ $selectedProgram !== 'Khmer' ? implode(', ', $programSubjects[$selectedProgram] ?? []) : '' }}</span>
</div>
@if(empty($primaryOnly) && !$weekend)
@php
    $subjectsLocked = $subjectsLocked ?? false;
    $subjectSourceSlot = $subjectSourceSlot ?? null;
@endphp
<fieldset class="khmer-session-subjects" data-khmer-session-subjects
    data-required-subject-count="{{ count($selectedSubjects) >= 2 ? 2 : 1 }}"
    data-subject-source-slot="{{ $subjectSourceSlot }}"
    data-subjects-locked="{{ $subjectsLocked ? 'true' : 'false' }}"
    @if($selectedProgram !== 'Khmer') hidden @endif>
    @foreach([0, 1] as $index)
        <label>
            {{ __('Subject :number', ['number' => $index + 1]) }}
            <select class="form-select" name="session_subjects[]" @disabled($selectedProgram !== 'Khmer' || $subjectsLocked) @if($index < (count($selectedSubjects) >= 2 ? 2 : 1) && !$subjectsLocked) required @endif>
                <option value="">{{ __('Choose subject') }}</option>
                @foreach($khmerSubjects as $name)
                    <option value="{{ $name }}" @selected(($selectedSubjects[$index] ?? null) === $name)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
    @foreach($selectedSubjects as $name)
        <input type="hidden" name="session_subjects[]" value="{{ $name }}" data-locked-session-subject @disabled($selectedProgram !== 'Khmer' || !$subjectsLocked)>
    @endforeach
    <small class="text-secondary w-100" data-khmer-subject-help
        data-locked-text="{{ $subjectSourceSlot ? __('Using the same Khmer subjects as :session.', ['session' => $subjectSourceSlot === '__primary__' ? __('the primary program') : __($subjectSourceSlot)]) : '' }}"
        data-editable-text="{{ __('These subjects are shared across this teacher’s Khmer sessions.') }}">
        {{ $subjectsLocked ? __('Using the same Khmer subjects as :session.', ['session' => $subjectSourceSlot === '__primary__' ? __('the primary program') : __($subjectSourceSlot)]) : __('These subjects are shared across this teacher’s Khmer sessions.') }}
    </small>
</fieldset>
@endif
