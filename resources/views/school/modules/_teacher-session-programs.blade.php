@php
    $sessionPrograms = app(\App\Support\TeacherSessionPrograms::class);
    $slots = $sessionPrograms->slots();
    $overview = $sessionPrograms->overview($record, $slots);
    $busy = array_map(fn ($slot) => $slot['busy'], $overview);
    $busy['Evening'] = in_array(true, array_slice($busy, 2), true);
    $selectedPrograms = [];
    $currentPrograms = [];
    foreach ($slots as $slot => $programs) {
        $selected = old('teacher_session_programs.'.$slot, $record->teacher_session_programs[$slot]['program'] ?? null);
        $selectedPrograms[$slot] = is_string($selected) && isset($programs[$selected]) ? $selected : '';
        $currentPrograms[$slot] = collect($overview[$slot]['programs'] ?? [])->map(fn ($program) => __($program))->values()->all();
    }
@endphp
<fieldset class="account-sessions" data-teacher-session-programs @if(old('role', $record->role) !== 'teacher') hidden disabled @endif>
    <legend class="visually-hidden">{{ __('Teaching Sessions') }}</legend>
    <div class="account-session-heading">
        <span class="account-session-heading-icon"><i class="bi bi-calendar-week" aria-hidden="true"></i></span>
        <div>
            <h2>{{ __('Teaching Sessions') }}</h2>
            <p>{{ __('Choose a program for each session. The teacher’s timetable shows lessons after a class is assigned and scheduled.') }}</p>
            @if($record->exists && $record->role === 'teacher')
                <a class="text-link" href="{{ route('teacher-management.edit', $record) }}">{{ __('Review verified teaching subjects') }}</a>
            @endif
        </div>
    </div>
    @error('teacher_session_programs')<p class="text-danger small" role="alert">{{ $message }}</p>@enderror
    <div class="account-session-grid">
    @foreach(['Morning' => 'sun', 'Afternoon' => 'cloud', 'Evening' => 'moon-stars-fill'] as $session => $icon)
        @php
            $sessionSlots = $session === 'Evening' ? array_slice($slots, 2, null, true) : [$session => $slots[$session]];
            $tilePrograms = collect(array_keys($sessionSlots))->flatMap(fn ($slot) => $selectedPrograms[$slot] !== ''
                ? [__($selectedPrograms[$slot])] : $currentPrograms[$slot])->unique()->implode(', ');
        @endphp
        <details class="account-session account-session--{{ strtolower($session) }}" @if($errors->has('teacher_session_programs') || $errors->hasAny(array_map(fn ($slot) => 'teacher_session_programs.'.$slot, array_keys($sessionSlots)))) open @endif>
            <summary>
                <span class="account-session-icon"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i></span>
                <span class="account-session-title">
                    <strong>{{ __($session) }}</strong>
                    <small data-session-program-label @if($tilePrograms === '') hidden @endif>{{ $tilePrograms }}</small>
                </span>
                <span @class(['account-status', 'account-status--busy' => $busy[$session] ?? false])>{{ ($busy[$session] ?? false) ? __('Busy') : __('Free') }}</span>
                <i class="bi bi-chevron-right account-session-chevron" aria-hidden="true"></i>
            </summary>
            <div class="account-session-options">
                @foreach($sessionSlots as $slot => $programs)
                    @php($currentLabel = implode(', ', $currentPrograms[$slot]))
                    <div>
                        <label class="form-label" for="teaching-{{ $slot }}">
                            {{ $session === 'Evening' ? __('Evening :number', ['number' => substr($slot, 8)]) : __('Program') }}
                            @if($session === 'Evening')
                                <span @class(['account-status ms-1', 'account-status--busy' => $busy[$slot] ?? false])>{{ ($busy[$slot] ?? false) ? __('Busy') : __('Free') }}</span>
                            @endif
                        </label>
                        <select class="form-select" id="teaching-{{ $slot }}" name="teacher_session_programs[{{ $slot }}]">
                            <option value="" data-program-labels="{{ json_encode($currentPrograms[$slot]) }}">
                                {{ $currentLabel === '' ? __('No program selected') : __(':program (current)', ['program' => $currentLabel]) }}
                            </option>
                            @foreach($programs as $program => $hours)
                                <option value="{{ $program }}" data-program-labels="{{ json_encode([__($program)]) }}" @selected($selectedPrograms[$slot] === $program)>{{ __($program) }}@if($session === 'Evening') · {{ $hours['start'] }}–{{ $hours['end'] }}@endif</option>
                            @endforeach
                        </select>
                        @error('teacher_session_programs.'.$slot)<p class="text-danger small mt-1">{{ $message }}</p>@enderror
                    </div>
                @endforeach
            </div>
        </details>
    @endforeach
    </div>
</fieldset>
