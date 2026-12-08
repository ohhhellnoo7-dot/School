@php
    $nameFilter = mb_strtolower(trim((string) request('search')));
    $matchingTeachers = $statusTeachers->filter(fn ($teacher) => $nameFilter === ''
        || str_contains(mb_strtolower($teacher->name), $nameFilter)
        || str_contains(mb_strtolower($teacher->profile_number ?? ''), $nameFilter));
@endphp
<dialog class="payroll-status-dialog payroll-surface" id="payroll-status-{{ $status }}" aria-labelledby="payroll-status-{{ $status }}-title">
    <header class="d-flex align-items-center justify-content-between gap-3 mb-3">
        <h2 class="fs-5 mb-0" id="payroll-status-{{ $status }}-title">{{ $label }} ? {{ $month->format('F Y') }}</h2>
        <form method="dialog">
            <button class="btn-close" aria-label="{{ __('Close') }}" autofocus></button>
        </form>
    </header>
    @if($matchingTeachers->isEmpty())
        <p class="mb-0">{{ __('No teachers in this group match the current search.') }}</p>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th scope="col">{{ __('Teacher') }}</th><th scope="col">{{ __('Program') }}</th><th scope="col">{{ __('Sessions') }}</th></tr></thead>
                <tbody>
                    @foreach($matchingTeachers as $teacher)
                        @php
                            $profile = $statusProfiles->get($teacher->id);
                            $sessions = match ($profile?->day_sessions) {
                                2 => [__('Morning'), __('Afternoon')],
                                1 => [__('Daytime')],
                                default => [],
                            };
                            if ($profile?->evening_sessions) $sessions[] = __('Evening');
                        @endphp
                        <tr>
                            <td><a href="{{ route('teacher-management.show', $teacher) }}">{{ $teacher->name }}</a></td>
                            <td>{{ collect($teacher->teachingPrograms())->map(fn ($program) => __($program))->join(', ') ?: __('Not set') }}</td>
                            <td>
                                @forelse($teacher->teacher_session_programs ?? [] as $slot => $assignment)
                                    <div>{{ __(match ($slot) { 'evening_1' => 'Evening 1', 'evening_2' => 'Evening 2', default => $slot }) }} · {{ __($assignment['program']) }}</div>
                                @empty
                                    {{ implode(', ', $sessions) ?: __('Not set') }}
                                @endforelse
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</dialog>
