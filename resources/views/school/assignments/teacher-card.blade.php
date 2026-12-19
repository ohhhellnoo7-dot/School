@php
    $groups = $work->participants->whereNotNull('team')->groupBy('team');
    $enrolled = $work->subject->schoolClass->students_count;
    $sent = $work->submissions_count ?? $work->submissions->count();
    $progress = $enrolled ? min(100, round(100 * $sent / $enrolled)) : 0;
    $due = $work->deadline();
    $daysLeft = (int) today()->diffInDays($due->copy()->startOfDay(), false);
    $remaining = $state === 'archived' ? 'Archived' : ($due->isPast() ? 'Closed' : ($daysLeft ? $daysLeft.' '.Str::plural('day', $daysLeft).' left' : 'Today'));
    $art = ['assignment-mail', 'assignment-laptop', 'task-clipboard', 'task-books', 'task-reading', 'task-globe'][$loop->index % 6];
@endphp
<article class="ta-card">
    <details class="ta-menu">
        <summary aria-label="Actions for {{ $work->title }}"><i class="bi bi-three-dots"></i></summary>
        <div>
            <a href="{{ route('modules.edit', ['assignments', $work]) }}"><i class="bi bi-pencil"></i> Edit</a>
            @if($admin)
                <a href="{{ route('modules.show', ['assignments', $work]) }}"><i class="bi bi-eye"></i> View</a>
            @else
            <form method="post" action="{{ route('assignments.publication', $work) }}">
                @csrf @method('PATCH')
                <button name="state" value="{{ $state === 'published' ? 'archived' : 'published' }}">
                    <i class="bi bi-{{ $state === 'published' ? 'archive' : 'arrow-up-circle' }}"></i>
                    {{ ['published'=>'Archive','draft'=>'Publish','archived'=>'Restore'][$state] }}
                </button>
            </form>
            @endif
            <form method="post" action="{{ route('modules.destroy', ['assignments', $work]) }}" data-confirm="Delete this assignment and all its teams?">
                @csrf @method('DELETE')
                <button class="text-danger"><i class="bi bi-trash"></i> Delete</button>
            </form>
        </div>
    </details>
    <details class="ta-info" name="assignment-details">
        <summary>
            <img src="{{ asset('images/'.$art.'.svg') }}" alt="">
            <span class="ta-subject"><i class="bi bi-book"></i> {{ $work->courseLabel() }}</span>
            <span class="ta-room">{{ $work->subject->schoolClass->label }}
                @if($admin)<span class="d-block"><i class="bi bi-person"></i> {{ $owners[$work->id]?->name ?? __('Unassigned') }}</span>@endif
            </span>
            <strong>{{ $work->title }}</strong>
            <span class="ta-date"><i class="bi bi-calendar-event"></i> Due: {{ $due->format('M j, Y, g:i A') }}
                <span><i class="bi bi-hourglass-split"></i> {{ $remaining }}</span>
            </span>
            <span class="ta-bottom">
                <span><i class="bi bi-people"></i>
                    {{ !$work->team_size ? 'Individual' : ($groups->isEmpty() ? 'No teams yet' : ($groups->count() === 1 ? 'Team '.$groups->keys()->first().' · '.$groups->first()->count().'/'.$work->team_size : $groups->count().' teams')) }}
                </span>
                <span class="ta-total" data-enrolled="{{ $enrolled }}">
                    <span><i class="bi bi-file-earmark-text"></i> Submitted: <b>{{ $sent }}</b>{{ $enrolled ? '/'.$enrolled : '' }}</span>
                    <progress max="100" value="{{ $progress }}" aria-label="Submission rate"></progress><em>{{ $progress }}%</em>
                </span>
                <i class="bi bi-chevron-right"></i>
            </span>
        </summary>
        <div class="ta-expanded">
            <section class="ta-brief">
                <strong><i class="bi bi-card-checklist" aria-hidden="true"></i> Requirements</strong>
                <ol>
                    @foreach(preg_split('/\R/u', $work->description, -1, PREG_SPLIT_NO_EMPTY) as $line)
                        @if(trim($line) !== '')<li>{{ $line }}</li>@endif
                    @endforeach
                </ol>
            </section>
            @unless($admin)
            <details class="aw-teams {{ $work->team_size ? 'ta-team-files' : '' }}" data-files="{{ $work->id }}" open>
                @include('school.assignments.submitted-files')
            </details>
            @endunless
        </div>
    </details>
</article>
