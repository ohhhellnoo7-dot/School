<div class="modal fade" id="unassigned-teachers" tabindex="-1" aria-labelledby="unassigned-teachers-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="unassigned-teachers-title">{{ __('Unassigned teachers') }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary">{{ __($teacherProgram ?: 'All programs') }} · {{ __($teacherSession ?: 'All sessions') }} · {{ $academicYear }}</p>
                @if($unassignedTeachers->isEmpty())
                    <p class="mb-0">{{ __('No teachers without lessons or classroom bookings match these filters.') }}</p>
                @else
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead><tr><th scope="col">{{ __('Teacher') }}</th><th scope="col">{{ __('Program') }}</th><th scope="col">{{ __('Configured sessions') }}</th></tr></thead>
                            <tbody>
                                @foreach($unassignedTeachers as $teacher)
                                    <tr>
                                        <td><a href="{{ route('teacher-management.show', $teacher) }}">{{ $teacher->name }}</a></td>
                                        <td>{{ collect($teacher->teachingPrograms())->map(fn ($program) => __($program))->join(', ') ?: __('Not set') }}</td>
                                        <td>
                                            @forelse($teacher->teacher_session_programs ?? [] as $slot => $assignment)
                                                <div>{{ __(match ($slot) { 'evening_1' => 'Evening 1', 'evening_2' => 'Evening 2', default => $slot }) }} · {{ __($assignment['program']) }}</div>
                                            @empty
                                                {{ __('Not set') }}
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
