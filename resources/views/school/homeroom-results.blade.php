@extends('school.layout')
@section('title', 'Results & Grades')
@push('styles')
<style>
.hr-results {max-width:1240px;margin:auto;color:var(--ink);font-variant-numeric:tabular-nums}
.hr-results header,.hr-results form,.hr-results .roster-heading {display:flex;align-items:center;flex-wrap:wrap;gap:14px;justify-content:space-between}
.hr-results header {margin-bottom:22px}
.hr-results h1 {font-size:clamp(24px,3vw,32px);font-weight:750;margin:4px 0}
.hr-results h2 {font-size:19px;font-weight:700;margin:0}
.hr-results small {display:block;color:var(--text-secondary);font-weight:450}
.hr-results section {background:var(--surface);border:1px solid var(--border-color);border-radius:20px;overflow:hidden}
.hr-results .roster-heading {padding:22px;background:var(--wash)}
.hr-results form {padding:18px 22px;align-items:end;justify-content:start}
.hr-results .program-picker {display:grid;gap:6px;font-size:13px;font-weight:600;flex:1 1 145px}
.hr-results .program-picker summary {cursor:pointer;list-style:none}
.hr-results .program-picker nav {display:grid;padding:5px;gap:3px}
.hr-results label {font-size:13px;font-weight:600;display:grid;gap:6px;flex:1 1 155px}
.hr-results label:last-of-type {flex-grow:2}
.hr-results table {margin:0;min-width:680px}
.hr-results .table :is(th,td) {padding:14px 20px;vertical-align:middle;text-align:center}
.hr-results .table :is(th,td):first-child {text-align:left}
.hr-results thead th {background:var(--wash);font-size:13px}
.hr-results .letter {display:inline-block;min-width:40px;border-radius:9px;padding:5px;background:var(--wash);color:var(--blue);font-weight:700}
.hr-results .person {display:flex;align-items:center;gap:12px}
.hr-results .empty-state {text-align:center;padding:48px 20px}
@media(max-width:740px){
    .hr-results table,.hr-results tbody {display:block;min-width:0}
    .hr-results thead {position:absolute;clip-path:inset(100%);width:1px;overflow:hidden}
    .hr-results tbody tr {display:grid;grid-template-columns:1fr 1fr;border-top:1px solid var(--border-color)}
    .hr-results tbody th {grid-column:1/-1}
    .hr-results td:before {content:attr(data-label);display:block;font-size:12px;color:var(--text-secondary)}
}
</style>
@endpush
@section('content')
<div class="hr-results">
    <header>
        <div><div class="eyebrow">MY HOMEROOM</div><h1>Results &amp; Grades</h1></div>
        @if($room)
            <a class="btn btn-primary" href="{{ route('modules.index', ['examinations','class'=>$room->id,'month'=>$month]) }}">
                <i class="bi bi-table me-2" aria-hidden="true"></i>Class scores
            </a>
        @endif
    </header>
    <section>
    @if(!$room)
        <div class="empty-state">You have no active homeroom assignment.</div>
    @else
        <div class="roster-heading">
            <div>
                <h2>{{ $room->name }}{{ $room->section }} · {{ \Carbon\Carbon::parse($month.'-01')->format('F Y') }}</h2>
                <small>{{ collect([$room->program, $room->session])->filter()->join(' · ') }}</small>
            </div>
            <div><strong>{{ $results->count() }}</strong> students &nbsp; · &nbsp;
                <strong>{{ $results->whereNotNull('average')->count() }}</strong> graded &nbsp; · &nbsp;
                <strong>{{ $results->whereNull('average')->count() }}</strong> pending</div>
        </div>
        <form method="get">
            @php($programRooms = $classes->where('program', $room->program))
            <div class="program-picker">
                <span id="program-label">Program</span>
                <details>
                    <summary class="form-select" aria-labelledby="program-label program-value"><span id="program-value">{{ $room->program ?: 'Unspecified' }}</span></summary>
                    <nav aria-label="Homeroom programs">
                        @foreach($classes->unique('program') as $choice)
                            @php($active = $choice->program === $room->program)
                            <a class="btn btn-sm {{ $active ? 'btn-primary' : 'btn-light' }}"
                               @if($active) aria-current="true" @endif
                               href="{{ route('modules.index', ['grades','class'=>$active ? $room->id : $choice->id,'month'=>$month,'search'=>$search]) }}">
                                {{ $choice->program ?: 'Unspecified' }}
                            </a>
                        @endforeach
                    </nav>
                </details>
            </div>
            @if($programRooms->count() > 1)
                <label>Homeroom<select name="class" class="form-select">
                    @foreach($programRooms as $class)
                        <option value="{{ $class->id }}" @selected($room->is($class))>{{ $class->name }}{{ $class->section }} · {{ $class->program }} {{ $class->session }}</option>
                    @endforeach
                </select></label>
            @else
                <input type="hidden" name="class" value="{{ $room->id }}">
            @endif
            <label>Month<input class="form-control" type="month" name="month" value="{{ $month }}" required></label>
            <label>Student<input class="form-control" type="search" name="search" value="{{ $search }}" placeholder="Name or student ID"></label>
            <button class="btn btn-primary">Apply</button>
            @if($search !== '')
                <a class="btn btn-light" href="{{ route('modules.index', ['grades','class'=>$room->id,'month'=>$month]) }}">Clear search</a>
            @endif
        </form>
        @if($students->isEmpty())
            <div class="empty-state">{{ $search === '' ? 'No students enrolled in this homeroom.' : 'No matching students in this homeroom.' }}</div>
        @else
            <table class="table table-hover" aria-label="Monthly homeroom results">
                <thead><tr><th>Student</th><th>Monthly total</th><th>Average</th><th>Class rank</th><th>Grade</th></tr></thead>
                <tbody>
                @foreach($students as $student)
                    @php($result = $results[$student->id])
                    <tr>
                        <th scope="row"><div class="person">
                            @include('school.partials.avatar', ['person'=>$student, 'size'=>40])
                            <div>{{ $student->name }}<small>{{ $student->student_number }}</small></div>
                        </div></th>
                        <td data-label="Monthly total">{{ $result['total'] ?? '–' }} / {{ $result['maximum'] }}</td>
                        <td data-label="Average"><strong>{{ $result['average'] === null ? 'Pending' : $result['average'].'%' }}</strong></td>
                        <td data-label="Class rank">{{ $result['rank'] ? '#'.$result['rank'] : '–' }}
                            @if($result['rank'] && $result['provisional'])<small>Provisional</small>@endif
                        </td>
                        <td data-label="Grade"><span class="letter">{{ $result['grade'] ?? '–' }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    @endif
    </section>
</div>
@endsection
