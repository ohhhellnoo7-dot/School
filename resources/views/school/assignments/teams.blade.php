@if($work->team_size)
    <div class="aw-teams" id="teams-{{ $work->id }}">
        <strong><i class="bi bi-people" aria-hidden="true"></i> {{ $mine ? 'Your team · '.$mine : 'Teams' }}</strong>
        @foreach($teams as $number => $members)
            @php
                $graded = $members->whereNotNull('team_score')->isNotEmpty();
            @endphp
            <div class="aw-team {{ $mine == $number ? 'aw-mine' : '' }}">
                <div><div class="team-caption">Team {{ $number }}
                    <span>@isset($student)<i class="bi bi-people" aria-hidden="true"></i> @endisset{{ $members->count() }}/{{ $work->team_size }}{{ isset($student) && $members->count() >= $work->team_size ? ' · Full' : '' }}</span>
                </div>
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
                                @if(isset($student) && $pupil->id === $student->id)
                                    <span class="study-pill">You</span>
                                    @unless($closed)
                                        <form class="study-exit" method="post" action="{{ route('assignments.leave', $work->id) }}"
                                              data-team="{{ $number }}" data-saved="{{ $file ? 'yes' : 'no' }}"
                                              data-confirm="Leave Team {{ $number }}?{{ $graded ? '' : ' Your spot will be available to another student.' }}{{ $file ? ' Your submitted file and score will stay with you.' : '' }}">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="team" value="{{ $number }}">
                                            <button type="submit" class="study-leave" aria-haspopup="dialog"><i class="bi bi-box-arrow-right" aria-hidden="true"></i> Leave group</button>
                                        </form>
                                    @endunless
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
                @if($graded)
                    <span>Graded · Closed</span>
                @elseif($members->count() >= $work->team_size)
                    @unless(isset($student))<span>Full</span>@endunless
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
