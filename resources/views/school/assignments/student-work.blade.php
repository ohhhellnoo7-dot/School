@php
    $deadline = $work->deadline();
    $closed = $deadline->isPast();
    $days = (int) today()->diffInDays($deadline->copy()->startOfDay(), false);
    $left = $closed ? 'Closed' : ($days ? $days.' '.Str::plural('day', $days) : 'Today');
    $teams = $work->participants->whereNotNull('team')->groupBy('team')->sortKeys();
    $membership = $work->participants->firstWhere('student_id', $student?->id);
    $mine = $membership?->team;
    $teamScore = $membership?->team_score;
    $canJoin = $student && !$closed && !$mine;
    $file = $work->submissions->first();
    $needsTeam = $work->team_size && !$mine;
    $steps = $work->team_size ? ['View requirements', 'Join team', 'Do assignment', 'Submit'] : ['View requirements', 'Do assignment', 'Submit'];
    $step = ($file || $teamScore !== null) ? count($steps) : ($needsTeam ? 2 : count($steps) - 1);
    $status = $teamScore !== null ? 'Graded' : ($file ? 'Submitted' : ($closed ? 'Closed' : ($mine ? 'In progress' : 'Not started')));
    $lines = preg_split('/\R/u', $work->description, -1, PREG_SPLIT_NO_EMPTY);
    $icons = ['bullseye', 'chat-left-text', 'question-circle', 'stars'];
@endphp
<div class="study-stats">
    <a href="{{ route('assignments.inbox') }}" data-pick-teacher aria-haspopup="dialog"><i class="bi bi-clipboard-check"></i><span><b>{{ $total }}</b>My Assignments</span></a>
    <a href="#{{ $work->team_size ? 'teams' : 'requirements' }}-{{ $work->id }}"><i class="bi bi-people"></i><span><b>{{ $work->team_size ? ($teams->get($mine)?->count() ?? 0) : 'Solo' }}</b>{{ $work->team_size ? 'Team Members' : 'Individual' }}</span></a>
    <a href="#dates-{{ $work->id }}"><i class="bi bi-hourglass-split"></i><span><b>{{ $left }}</b>Time Left</span></a>
    <a href="#{{ $work->team_size ? 'teams' : 'submit' }}-{{ $work->id }}"><i class="bi bi-person-workspace"></i><span><b>{{ $work->team_size ? 'Up to '.$work->team_size : '1' }}</b>{{ $work->team_size ? 'Members per Team' : 'Student' }}</span></a>
</div>
<div class="study-layout">
    <section class="study-paper">
        <div class="study-meta">
            <span class="study-pill"><i class="bi bi-book"></i> {{ $work->courseLabel() }}</span>
            <span>{{ $work->subject->schoolClass->label }}</span>
            <div class="study-tools">
                <a href="#submit-{{ $work->id }}" title="Go to submission" aria-label="Go to submission"><i class="bi bi-file-earmark-arrow-up"></i></a>
                <button type="button" data-copy-work title="Copy assignment link" aria-label="Copy assignment link"><i class="bi bi-link-45deg"></i></button>
            </div>
        </div>
        <div class="study-title">
            <h2><i class="bi bi-envelope-paper"></i> {{ $work->title }}</h2>
            <div><i class="bi bi-calendar2-check"></i> Due: {{ $deadline->format('M j, Y, g:i A') }}
                <span><i class="bi bi-hourglass-split"></i> {{ $days > 0 && !$closed ? $left.' left' : $left }}</span>
            </div>
        </div>
        <section class="study-req" id="requirements-{{ $work->id }}">
            <h3><i class="bi bi-file-earmark-text"></i> Requirements</h3>
            <ul>
                @foreach($lines as $line)
                    <li><i class="bi bi-{{ $icons[$loop->index % 4] }}"></i><span>{{ $line }}</span></li>
                @endforeach
            </ul>
        </section>
        @include('school.assignments.teams')
        <section class="study-upload" id="submit-{{ $work->id }}">
            <h3><i class="bi bi-file-earmark-arrow-up"></i> Submit your file</h3>
            @if($teamScore !== null)
                <strong class="study-pill">Team score {{ (float) $teamScore }} / {{ app(\App\Services\MonthlySubjectScores::class)->maximum($work) ?? '—' }}</strong>
            @elseif($file?->score !== null)
                <strong class="study-pill" data-student-score>Score {{ (float) $file->score }} / {{ app(\App\Services\MonthlySubjectScores::class)->maximum($work) ?? '—' }}</strong>
            @endif
            <div class="study-receipt" @if(!$file) hidden @endif>
                <a @if($file) href="{{ route('assignments.download', [$work->id, $file->id]) }}" @endif download>
                    <i class="bi bi-file-earmark-check" aria-hidden="true"></i>
                    <span><b dir="auto">{{ $file?->filename ?? 'Submitted file' }}</b><small><i class="bi bi-download"></i> Download</small></span>
                </a>
                @unless($closed)
                    <details class="study-withdraw">
                        <summary><i class="bi bi-arrow-counterclockwise"></i> Unsubmit</summary>
                        <form action="{{ route('assignments.unsubmit', $work->id) }}" method="post" data-withdraw>
                            @csrf
                            @method('DELETE')
                            <p>Remove this file from the assignment? You can submit again before the deadline.</p>
                            <button type="button" class="btn btn-light" data-cancel-withdraw>Cancel</button>
                            <button type="submit" class="btn btn-danger">Yes, unsubmit</button>
                        </form>
                    </details>
                @endunless
            </div>
            @if($closed)
                <p>Submissions are closed.</p>
            @elseif($needsTeam)
                <p>Join or start a team above before {{ $file ? 'replacing' : 'submitting' }} your file.</p>
            @else
                <form action="{{ route('assignments.submit', $work->id) }}" method="post" enctype="multipart/form-data">
                    @csrf
                    <input type="hidden" name="assignment_id" value="{{ $work->id }}">
                    <label for="file-{{ $work->id }}">All file types · Up to 2 MB{{ $work->team_size ? ' · One grade applies to everyone on the team at grading time' : '' }}</label>
                    <input class="form-control" type="file" id="file-{{ $work->id }}" name="file" required>
                    <button class="btn btn-primary"><i class="bi bi-cloud-arrow-up"></i> {{ $file ? 'Replace file' : 'Submit file' }}</button>
                </form>
            @endif
        </section>
    </section>
    <aside class="study-side">
        <section class="study-teacher">
            @if($teacher)<img alt="" width="54" height="54" src="{{ $teacher->profile_photo_url }}">@endif
            <div><strong>{{ $teacher?->name ?? 'Class assignments' }}</strong> <span class="study-pill">Teacher</span>
                <div>{{ $work->courseLabel() }}</div>
            </div>
            <button type="button" data-pick-teacher aria-haspopup="dialog" aria-label="Choose a teacher" title="Choose a teacher"><i class="bi bi-people"></i></button>
        </section>
        <section class="study-progress">
            <h3><i class="bi bi-layers"></i> Assignment Status <span class="study-pill">{{ $status }}</span></h3>
            <ol>
                @foreach($steps as $label)
                    <li @class(['passed' => $loop->iteration <= $step]) @if($step === $loop->iteration) aria-current="step" @endif>
                        <b>{{ $loop->iteration }}</b>{{ $label }}
                    </li>
                @endforeach
            </ol>
        </section>
        <section class="study-dates" id="dates-{{ $work->id }}">
            <h3><i class="bi bi-calendar2-week"></i> Important Dates</h3>
            <dl>
                <div><dt>Assigned</dt><dd>{{ $work->created_at?->format('M j, Y, g:i A') ?? '—' }}</dd></div>
                <div><dt>Due Date</dt><dd>{{ $deadline->format('M j, Y, g:i A') }}</dd></div>
                <div><dt>Submitted</dt><dd>{{ $file?->updated_at->format('M j, Y, g:i A') ?? 'Not submitted' }}</dd></div>
            </dl>
        </section>
    </aside>
</div>
