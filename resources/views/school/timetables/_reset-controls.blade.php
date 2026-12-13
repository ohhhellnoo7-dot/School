@php($reset = \Illuminate\Support\Facades\DB::table('timetable_reset_settings')->where('id', 1)->first())
@php($resetSnapshot = json_decode($reset->teaching_assignments ?? '{}', true))
@php($resetProgram = $resetSnapshot['program'] ?? null)
<div class="d-flex flex-wrap align-items-center gap-2">
    @if($allowClassReset ?? false)
        <button type="button" class="btn btn-outline-danger btn-sm" data-open-class-reset disabled>{{ __('Reset this class') }}</button>
        <form method="post" action="{{ route('timetables.restore') }}" data-timetable-restore data-restore-selected-class hidden>
            @csrf
            <input type="hidden" name="batch">
            <button type="submit" class="btn btn-outline-primary btn-sm">{{ __('Restore this class') }}</button>
        </form>
        <form method="post" action="{{ route('timetables.schedule-settings.restore-follow', [], false) }}" data-restore-follow hidden
            data-confirm="{{ __('Undo the latest lesson change in this class?') }}"
            data-error="{{ __('Could not undo the lesson change. Try again.') }}"
            data-success="{{ __('The latest lesson change was undone.') }}">
            @csrf
            <input type="hidden" name="class">
            <input type="hidden" name="academic_year">
            <input type="hidden" name="step">
            <button type="submit" class="btn btn-outline-primary btn-sm">{{ __('Undo last lesson change') }}</button>
            <small class="d-block text-center text-secondary mt-1" data-undo-deadline-label></small>
        </form>
    @endif
    <button type="button" class="btn btn-outline-danger btn-sm" data-open-timetable-reset>{{ __('Reset Khmer schedules') }}</button>
    @if($reset->batch)
        @unless(isset($resetSnapshot['class_scope']) || \App\Models\Schedule::when($resetProgram, fn ($lessons) => $lessons->forProgram($resetProgram))->exists() || \App\Models\Schedule::withoutGlobalScope('active')->where('renewal_batch', $reset->batch)->exists())
            <form method="post" action="{{ route('timetables.renew') }}">
                @csrf
                <input type="hidden" name="swap_classes" value="1">
                <input type="hidden" name="batch" value="{{ $reset->batch }}">
                @if($view === 'students' && $selected && (! $resetProgram || \App\Models\SchoolClass::whereKey($selected)->where('program', $resetProgram)->exists()))
                    <input type="hidden" name="focus_class" value="{{ $selected }}">
                    <input type="hidden" name="focus_year" value="{{ $academicYear }}">
                @endif
                <button type="submit" class="btn btn-primary btn-sm">{{ __('Renew schedules') }}</button>
            </form>
        @endunless
        <form method="post" action="{{ route('timetables.restore') }}" data-timetable-restore @if($allowClassReset ?? false) data-restore-from-records @endif>
            @csrf
            <input type="hidden" name="batch" value="{{ $reset->batch }}">
            @if($allowClassReset ?? false)
                <input type="hidden" name="records_class">
                <input type="hidden" name="records_year">
            @endif
            <button type="submit" class="btn btn-outline-primary btn-sm">{{ __('Restore schedules') }}</button>
        </form>
    @else
        <button type="button" class="btn btn-outline-secondary btn-sm" disabled>{{ __('Restore schedules') }}</button>
    @endif
    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#timetable-password-modal">{{ __('Change reset password') }}</button>
</div>
@error('renew')
    <div class="alert alert-danger mt-2 mb-0" role="alert">{{ $message }}</div>
@enderror
