<div class="small text-secondary w-100" data-all-subjects @if(!$selectedProgram || $selectedProgram === 'Khmer') hidden @endif>
    <strong>{{ __('All subjects') }}</strong>
    <span>{{ $selectedProgram !== 'Khmer' ? implode(', ', $programSubjects[$selectedProgram] ?? []) : '' }}</span>
</div>
@if(empty($primaryOnly) && !$weekend)
<fieldset class="d-flex flex-wrap align-items-end gap-2 w-100" data-khmer-session-subjects @disabled($selectedProgram !== 'Khmer') @if($selectedProgram !== 'Khmer') hidden @endif>
    @foreach([0, 1] as $index)
        <label>
            {{ __('Subject :number', ['number' => $index + 1]) }}
            <select class="form-select" name="session_subjects[]" @if($index === 0) required @endif>
                <option value="">{{ __('Choose subject') }}</option>
                @foreach($khmerSubjects as $name)
                    <option value="{{ $name }}" @selected(($selectedSubjects[$index] ?? null) === $name)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
    @endforeach
</fieldset>
@endif
