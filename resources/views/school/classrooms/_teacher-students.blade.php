@php
    $switchOptions = auth()->user()->role === 'administrator'
        ? $lessons->where('teacher_id', $assignment['id'])
            ->filter(fn ($lesson) => $lesson->subject && $lesson->schoolClass)
            ->map(function ($lesson) use ($academicYear) {
                $days = in_array($lesson->day, ['Saturday', 'Sunday'], true) ? 'weekend' : 'weekday';
                return [
                    'label' => $lesson->subject->name.' · '.$lesson->schoolClass->label.' · '.ucfirst($days),
                    'preview' => route('timetables.teacher-slot-candidates', ['subject' => $lesson->subject_id]),
                    'replace' => route('timetables.teacher-slot-replace', ['subject' => $lesson->subject_id]),
                    'class_days' => $days,
                    'academic_year' => $academicYear,
                ];
            })->unique(fn ($option) => $option['preview'].$option['class_days'])->values()
        : collect();
@endphp
<details @if($switchOptions->isNotEmpty()) data-room-teacher-switch="{{ $switchOptions->toJson() }}" @endif>
    <summary>
        <span class="room-teacher-avatar">
            <img class="rounded-circle object-fit-cover" src="{{ $assignment['photo_url'] }}" width="56" height="56" alt="" loading="lazy">
            @if($assignment['homerooms']->isNotEmpty())
                <span class="room-teacher-crown" title="Homeroom teacher" aria-hidden="true">&#x1F451;</span>
                <span class="visually-hidden">Homeroom teacher</span>
            @endif
        </span>
        <span class="room-teacher-identity">
            <strong>{{ $assignment['name'] }}</strong>
            @include('school.classrooms._teacher-attendance-badge', ['teacherAttendanceStatus' => $assignment['attendance_status'] ?? null])
            @php
                $badgeSubjects = $assignment['subjects']->merge($assignment['homeroom_teacher_subjects'])->unique();
                [$icon, $tone] = match (strtolower($badgeSubjects->first() ?? '')) {
                    'mathematics' => ['calculator-fill', 'purple'],
                    'english' => ['book', 'sky'],
                    'physics' => ['diagram-3', 'orange'],
                    'chemistry' => ['flask', 'green'],
                    'biology' => ['leaf-fill', 'green'],
                    'earth science' => ['globe-americas', 'teal'],
                    'khmer literature' => ['book', 'pink'],
                    'civics' => ['bank', 'blue'],
                    'ict' => ['display', 'purple'],
                    'physical education' => ['person-walking', 'yellow'],
                    'history' => ['bank2', 'red'],
                    'geography' => ['geo-alt-fill', 'teal'],
                    default => ['book', 'blue'],
                };
            @endphp
            @if($badgeSubjects->isNotEmpty() || $assignment['homerooms']->isEmpty())
                <span class="room-teacher-subject" data-tone="{{ $tone }}"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i>{{ $badgeSubjects->join(', ') ?: 'No subject assigned' }}</span>
            @else
                <small class="text-secondary">No teaching subject in this class</small>
            @endif
            @if($assignment['supervisor'])<small>Booking supervisor</small>@endif
        </span>
        <i class="bi bi-chevron-right room-teacher-chevron" aria-hidden="true"></i>
    </summary>
    <div class="mt-3">
        @if($assignment['homerooms']->isNotEmpty())
            <p class="small">{{ $assignment['homerooms']->join(', ') }} &middot; {{ $assignment['homeroom_sessions'] }} {{ Str::plural('homeroom session', $assignment['homeroom_sessions']) }}</p>
        @endif
        @if($switchOptions->isNotEmpty())
            <button type="button" class="btn btn-sm btn-outline-primary mb-2" data-open-teacher-switch>Switch teacher</button>
        @endif
        @php($teacherLessons = $lessons->where('teacher_id', $assignment['id'])->filter(fn ($lesson) => $lesson->subject_id)->groupBy('subject_id'))
        @forelse($teacherLessons as $subjectLessons)
            @php($subjectLesson = $subjectLessons->first())
            <h4 class="h6">{{ $subjectLesson->subject->name }}</h4>
            <p class="small">{{ $subjectLesson->schoolClass?->label }} · Enrollment in the class studying this subject</p>
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr><th>Student</th><th>Studies this subject with {{ $assignment['name'] }}</th></tr></thead>
                <tbody>@forelse($roomStudents as $teacherStudent)
                    @php($studiesSubject = $teacherStudent->studyClasses->contains(fn ($class) => $class->timetableOwnerId() === (int) $subjectLesson->school_class_id))
                    <tr><td>{{ $teacherStudent->name }}</td><td>{{ $studiesSubject ? 'Yes — enrolled' : 'No — different class' }}</td></tr>
                @empty<tr><td colspan="2">No students visible to your account.</td></tr>@endforelse</tbody>
            </table></div>
        @empty<p class="small">No subject lessons assigned in this program and session.{{ $assignment['supervisor'] ? ' This teacher supervises the room booking.' : '' }}</p>@endforelse
    </div>
</details>
