@php
    $tabs = ['published' => ['Published','layers'], 'draft' => ['Drafts','pencil-square'], 'archived' => ['Archived','archive']];
    $percent = $counts->sum() ? round(100 * $published->count() / $counts->sum()) : 0;
    $days = $next ? (int) today()->diffInDays($next->copy()->startOfDay()) : null;
    $deadline = $next ? ($days ? $days.' '.Str::plural('Day', $days) : 'Today') : 'None';
    $metrics = [
        ['file-earmark-text', $counts['draft'] ?? 0, 'Drafts'],
        ['archive', $counts['archived'] ?? 0, 'Archived'],
        ['people', $published->sum('teams_count'), 'Teams'],
        ['calendar2-event', $deadline, 'Next Deadline'],
    ];
@endphp
<section class="ta-metrics" aria-label="Assignment overview">
    <div><span class="ta-ring" style="--amount:{{ $percent }}%">{{ $percent }}%</span>
        <div><b>{{ $published->count() }}</b>Published<small>of {{ $counts->sum() }} {{ Str::plural('assignment', $counts->sum()) }}</small></div>
    </div>
    @foreach($metrics as [$icon, $value, $label])
        <div><i class="bi bi-{{ $icon }}"></i><div><b>{{ $value }}</b>{{ $label }}</div></div>
    @endforeach
</section>
<div class="ta-tools">
    <nav aria-label="Publication status">
        @foreach($tabs as $key => [$label, $icon])
            <a href="{{ route('modules.index', ['assignments', ...$filters, 'state' => $key]) }}" @if($state === $key) aria-current="page" @endif>
                <i class="bi bi-{{ $icon }}"></i>{{ $label }} <b>{{ $counts[$key] ?? 0 }}</b>
            </a>
        @endforeach
    </nav>
    <form action="{{ route('modules.index', 'assignments') }}">
        <input type="hidden" name="state" value="{{ $state }}">
        @if($admin)
            <label><i class="bi bi-person"></i><select name="teacher" aria-label="Teacher">
                <option value="">All teachers</option>
                @foreach($teachers as $teacher)
                    <option value="{{ $teacher->id }}" @selected((int) ($filters['teacher'] ?? 0) === $teacher->id)>{{ $teacher->name }}</option>
                @endforeach
            </select></label>
        @endif
        @foreach(['course' => ['Subject','mortarboard'], 'grade' => ['Grade','layers'], 'term' => ['Term','calendar2-week']] as $key => [$label,$icon])
            <label><i class="bi bi-{{ $icon }}"></i><select name="{{ $key }}" aria-label="{{ $label }}">
                <option value="">{{ $label }}: All</option>
                @foreach($options[$key] as $value)
                    <option @selected(($filters[$key] ?? '') === $value)>{{ $value }}</option>
                @endforeach
            </select></label>
        @endforeach
        <label class="ta-find"><button aria-label="Search"><i class="bi bi-search"></i></button>
            <input type="search" name="search" value="{{ $search }}" placeholder="Search assignments..." aria-label="Search assignments" maxlength="100">
        </label>
        @if(collect($filters)->except('state')->filter()->isNotEmpty())
            <a href="{{ route('modules.index', ['assignments','state'=>$state]) }}" aria-label="Clear filters"><i class="bi bi-x-lg"></i></a>
        @endif
    </form>
    <div>
        <button type="button" data-layout="grid" aria-label="Grid view" aria-pressed="true"><i class="bi bi-grid"></i></button>
        <button type="button" data-layout="list" aria-label="List view" aria-pressed="false"><i class="bi bi-list-ul"></i></button>
    </div>
</div>
