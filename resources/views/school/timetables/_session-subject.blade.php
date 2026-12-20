<div class="small text-secondary w-100" data-all-subjects @if(!$selectedProgram || $selectedProgram === 'Khmer') hidden @endif>
    <strong>{{ __('All subjects') }}</strong>
    <span>{{ $selectedProgram !== 'Khmer' ? implode(', ', $programSubjects[$selectedProgram] ?? []) : '' }}</span>
</div>
@if(empty($primaryOnly) && !$weekend)
<label @if($selectedProgram !== 'Khmer') hidden @endif>
    {{ __('Subject') }}
    <select class="form-select" name="session_subject" @disabled($selectedProgram !== 'Khmer')>
        <option value="">{{ __('Choose subject') }}</option>
        @foreach($khmerSubjects as $name)
            <option value="{{ $name }}" @selected($selectedSubject === $name)>{{ $name }}</option>
        @endforeach
    </select>
</label>
@endif
