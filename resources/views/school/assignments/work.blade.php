@php
    $closed = $work->deadline()->isPast();
    $teams = $work->participants->whereNotNull('team')->groupBy('team')->sortKeys();
    $mine = isset($student) ? $work->participants->firstWhere('student_id', $student->id)?->team : null;
    $canJoin = isset($student) && !$closed && !$mine;
@endphp
<div class="aw-bar">
    <strong class="aw-subject">{{ $work->courseLabel() }}</strong>
    <span class="aw-mode"><i class="bi bi-{{ $work->team_size ? 'people' : 'person' }}"></i>
        {{ $work->team_size ? 'Up to '.$work->team_size.' per team' : 'Individual' }}
    </span>
</div>
<small>{{ $work->subject->schoolClass->label }}</small>
<h3>{{ $work->title }}</h3>
<div class="{{ $closed ? 'text-secondary' : 'text-primary' }}"><i class="bi bi-calendar-event"></i>
    {{ $closed ? 'Closed' : 'Due' }} {{ $work->deadline()->format('M j, Y · g:i A') }}
</div>
<strong>Requirements</strong>
<p class="aw-requirements">{{ $work->description }}</p>
@if($work->team_size)
    <div class="aw-teams">
        <strong>{{ $mine ? 'Your team · '.$mine : 'Teams' }}</strong>
        @foreach($teams as $number => $members)
            <div class="aw-team {{ $mine == $number ? 'aw-mine' : '' }}">
                <div>Team {{ $number }} · {{ $members->count() }}/{{ $work->team_size }}
                    <small>{{ $members->pluck('student.name')->join(', ') }}</small>
                </div>
                @if($members->count() >= $work->team_size)
                    <span>Full</span>
                @elseif($canJoin)
                    @include('school.assignments.join', ['choice' => $number])
                @endif
            </div>
        @endforeach
        @if($teams->isEmpty())<small>No teams yet.</small>@endif
        @if($canJoin)
            @include('school.assignments.join', ['choice' => 0])
        @endif
    </div>
@endif
