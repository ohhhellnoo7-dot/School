@php
    $nameFilter = mb_strtolower(trim((string) request('search')));
    $matchingTeachers = $statusTeachers->filter(fn ($teacher) => $nameFilter === ''
        || str_contains(mb_strtolower($teacher->name), $nameFilter)
        || str_contains(mb_strtolower($teacher->profile_number ?? ''), $nameFilter));
@endphp
<div class="modal fade" id="payroll-status-{{ $status }}" tabindex="-1" aria-labelledby="payroll-status-{{ $status }}-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="payroll-status-{{ $status }}-title">{{ $label }} · {{ $month->format('F Y') }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body">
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
                                            1 => [$profile->single_day_session ? __($profile->single_day_session) : __('Daytime')],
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
            </div>
        </div>
    </div>
</div>
