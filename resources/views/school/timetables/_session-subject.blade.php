<div class="small text-secondary w-100" data-all-subjects @if(!$selectedProgram || $selectedProgram === 'Khmer') hidden @endif>
    <strong>{{ __('All subjects') }}</strong>
    <span>{{ $selectedProgram !== 'Khmer' ? implode(', ', $programSubjects[$selectedProgram] ?? []) : '' }}</span>
</div>
@if(empty($primaryOnly) && !$weekend)
<fieldset class="khmer-session-subjects" data-khmer-session-subjects data-required-subject-count="{{ count($selectedSubjects) >= 2 ? 2 : 1 }}" @if($selectedProgram !== 'Khmer') hidden @endif>
    @foreach([0, 1] as $index)
        <label>
            {{ __('Subject :number', ['number' => $index + 1]) }}
            <select class="form-select" name="session_subjects[]" @disabled($selectedProgram !== 'Khmer') @if($index < (count($selectedSubjects) >= 2 ? 2 : 1)) required @endif>
                <option value="">{{ __('Choose subject') }}</option>
                @foreach($khmerSubjects as $name)
                    <option value="{{ $name }}" @selected(($selectedSubjects[$index] ?? null) === $name)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
    <small class="text-secondary w-100">{{ __('These subjects are shared across this teacher’s Khmer sessions.') }}</small>
</fieldset>
@endif
