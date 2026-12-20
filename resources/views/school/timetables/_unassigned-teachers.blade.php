<div class="modal fade" id="unassigned-teachers" tabindex="-1" aria-labelledby="unassigned-teachers-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="unassigned-teachers-title">{{ __('Unassigned teachers') }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary">{{ $academicYear }}</p>
                @if($unassignedTeachers->isEmpty())
                    <p class="mb-0">{{ __('All active teachers have a lesson or classroom booking.') }}</p>
                @else
                    <div class="row g-2 mb-3">
                        <label class="col-md">
                            {{ __('Search teacher') }}
                            <input type="search" class="form-control" data-unassigned-search>
                        </label>
                        <label class="col-md">
                            {{ __('Program') }}
                            <select class="form-select" data-unassigned-program>
                                <option value="">{{ __('All programs') }}</option>
                                @foreach(collect($programs)->merge($unassignedTeachers->flatMap(fn ($teacher) => $teacher->allTeachingPrograms()))->unique()->sort() as $program)
                                    <option value="{{ $program }}">{{ __($program) }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="col-md">
                            {{ __('Session') }}
                            <select class="form-select" data-unassigned-session data-split-programs="{{ json_encode($splitPrograms) }}">
                                <option value="">{{ __('All sessions') }}</option>
                                @foreach(['Morning', 'Afternoon', 'Evening', 'Evening 1', 'Evening 2'] as $session)
                                    <option value="{{ $session }}">{{ __($session) }}</option>
                                @endforeach
                                <option value="unset">{{ __('Not set') }}</option>
                            </select>
                        </label>
                    </div>
                    <p class="mb-0" data-unassigned-empty role="status" hidden>{{ __('No teachers match your filters.') }}</p>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead><tr><th scope="col">{{ __('Teacher') }}</th><th scope="col">{{ __('Program') }}</th><th scope="col">{{ __('Configured sessions') }}</th></tr></thead>
                            <tbody>
                                @foreach($unassignedTeachers as $teacher)
                                    @php($weekendSessions = $teacher->weekend_teaching['sessions'] ?? [])
                                    <tr data-unassigned-teacher data-programs="{{ json_encode($teacher->allTeachingPrograms()) }}"
                                        data-sessions="{{ json_encode($teacher->teacher_session_programs ?? []) }}"
                                        data-weekend-sessions="{{ json_encode($weekendSessions) }}">
                                        <td><a href="{{ route('teacher-management.show', $teacher) }}">{{ $teacher->name }}</a></td>
                                        <td>
                                            {{ collect($teacher->teachingPrograms())->map(fn ($program) => __($program))->join(', ') ?: __('Not set') }}
                                            @if($teacher->weekend_teaching['program'] ?? null)
                                                <div>{{ __('Weekend') }} · {{ __($teacher->weekend_teaching['program']) }}</div>
                                            @endif
                                        </td>
                                        <td>
                                            @forelse($teacher->teacher_session_programs ?? [] as $slot => $assignment)
                                                <div>{{ __(match ($slot) { 'evening_1' => in_array($assignment['program'], $splitPrograms) ? 'Evening 1' : 'Evening', 'evening_2' => 'Evening 2', default => $slot }) }} · {{ __($assignment['program']) }}</div>
                                            @empty
                                                @if(!$weekendSessions) {{ __('Not set') }} @endif
                                            @endforelse
                                            @foreach($weekendSessions as $slot => $assignment)
                                                <div>{{ __('Weekend') }} · {{ __(ucfirst(str_replace('_', ' ', $slot))) }} · {{ __($assignment['program']) }}</div>
                                            @endforeach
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
