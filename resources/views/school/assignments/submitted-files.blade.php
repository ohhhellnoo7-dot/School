<summary class="fw-bold"><i class="bi bi-folder2-open" aria-hidden="true"></i> @if($work->team_size) Teams &amp; @endif Submitted files ({{ $work->submissions->count() }})<i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
@php
    $maximum = app(\App\Services\MonthlySubjectScores::class)->maximum($work);
@endphp
@if($work->team_size)
    @php
        $teams = $work->participants->whereNotNull('team')->groupBy('team')->sortKeys();
        $filesByStudent = $work->submissions->groupBy('student_id');
    @endphp
    @foreach($teams as $number => $members)
        <section class="ta-team">
            <div class="team-caption">Team {{ $number }} <span>{{ $members->count() }}/{{ $work->team_size }}</span></div>
            @foreach($members as $member)
                @php($pupil = $member->student)
                <div class="ta-student-row">
                    <div class="ta-pupil">
                        <img src="{{ $pupil->profile_photo_url }}" width="36" height="36" alt="" loading="lazy"
                             data-avatar="{{ \App\Support\DefaultAvatar::url('student', $pupil->gender ?: $pupil->user?->gender) }}">
                        {{ $pupil->name }}
                    </div>
                    <div>
                        @forelse($filesByStudent->pull($member->student_id, []) as $file)
                            @include('school.assignments.review-row', ['paired' => true])
                        @empty
                            <small>{{ $member->team_score !== null ? 'Team score '.(float) $member->team_score.' / '.($maximum ?? '—') : 'Not submitted' }}</small>
                        @endforelse
                    </div>
                </div>
            @endforeach
        </section>
    @endforeach
    @if($filesByStudent->isNotEmpty())
        <div class="team-caption">No current team</div>
        @foreach($filesByStudent->flatten(1) as $file)
            @include('school.assignments.review-row', ['paired' => false])
        @endforeach
    @elseif($teams->isEmpty())
        <small>No teams yet. No submissions yet.</small>
    @endif
@else
    @forelse($work->submissions as $file)
        @include('school.assignments.review-row', ['paired' => false])
    @empty
        <small>No submissions yet.</small>
    @endforelse
@endif
