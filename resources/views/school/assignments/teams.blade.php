@if($work->team_size)
    <div class="aw-teams" id="teams-{{ $work->id }}">
        <strong>{{ $mine ? 'Your team · '.$mine : 'Teams' }}</strong>
        @foreach($teams as $number => $members)
            <div class="aw-team {{ $mine == $number ? 'aw-mine' : '' }}">
                <div><div class="team-caption">Team {{ $number }} · {{ $members->count() }}/{{ $work->team_size }}</div>
                    <ul class="aw-members">
                        @foreach($members as $member)
                            @php
                                $pupil = $member->student;
                                $avatar = \App\Support\DefaultAvatar::url('student', $pupil->gender ?: $pupil->user?->gender);
                                $photo = isset($student) && ($pupil->photo || $pupil->user?->profile_photo_path)
                                    ? route('classmates.photo', $pupil) : $pupil->profile_photo_url;
                            @endphp
                            <li>
                                <img src="{{ $photo }}" data-avatar="{{ $avatar }}" width="36" height="36" alt="" loading="lazy">
                                <span>{{ $pupil->name }}</span>
                                @if(isset($student) && $pupil->id === $student->id)<span class="study-pill">You</span>@endif
                            </li>
                        @endforeach
                    </ul>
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
