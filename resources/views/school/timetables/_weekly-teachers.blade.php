@if($headerTeachers->isEmpty())
<span class="class-record-hour-teacher">&middot;
    @forelse($scheduledTeachers->get($subjectId, []) as $teacherId => $name)
        @php $sessions = $teacherSessions->get($teacherId)?->get($subject['name']); @endphp
        @if($sessions?->has($subjectId))
            <button type="button" class="weekly-teacher" aria-haspopup="dialog"
                data-teacher="{{ $teacherId }}" data-subject="{{ $subjectId }}" data-subject-name="{{ $subject['name'] }}"
                data-highlight-teacher-subjects="{{ collect($teacherSubjectIdsById->get($teacherId, [$subjectId]))->values()->toJson() }}"
                data-sessions="{{ json_encode($sessions->map(fn ($entry) => ['label' => __($entry['session']), 'version' => $entry['version']])) }}"
                data-stop-url="{{ route('timetables.teacher-sessions.change-class', $subjectId, false) }}">{{ $name }}</button>
        @else
            {{ $name }}
        @endif
        @unless($loop->last), @endunless
    @empty
        {{ __('Unassigned') }}
    @endforelse
</span>
@endif
