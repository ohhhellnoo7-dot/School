@extends('school.layout')
@section('title', 'Examinations')
@section('content')
<style>
.score-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,290px),1fr));gap:1rem}
.score-card,.score-panel{background:var(--bs-body-bg,white);border:1px solid #93b8ee66;border-radius:22px;box-shadow:0 8px 22px #164a9010}
.score-card{display:flex;flex-direction:column;gap:1rem;padding:1.4rem;color:inherit;text-decoration:none}
.score-card:hover,.score-card:focus-visible{border-color:#287afa;box-shadow:0 8px 22px #164a9020}
.score-card.is-homeroom{
    background:radial-gradient(circle at 100% 0,#ffffff18 0 28%,transparent 28.5%),linear-gradient(125deg,#064c51,#087568);
    border-color:#109485;
    color:white;
    box-shadow:0 8px 22px #04685830;
}
.score-card.is-homeroom:hover,.score-card.is-homeroom:focus-visible{border-color:#59e2c3;box-shadow:0 8px 26px #04685850}
.is-homeroom .badge{background:#ccfbeb;color:#064c51}
.is-homeroom .score-link{color:#ccfbeb}
.score-grid{container-type:inline-size;overflow:auto;max-height:65vh}
.score-grid table.table{width:100%;min-width:0;table-layout:fixed;border-collapse:separate;border-spacing:0}
.score-grid .table tr>:is(th,td){padding:.65rem .25rem;vertical-align:middle;min-width:0;text-align:center;white-space:normal;overflow-wrap:anywhere}
.score-grid .table thead th,.score-caption{font-size:.8rem;text-transform:none;letter-spacing:normal;line-height:1.3}
.score-grid thead th{position:sticky;top:0;background:var(--bs-tertiary-bg,#eff6ff);z-index:2}
.score-grid .table tr>th:first-child{text-align:left;width:165px;padding-inline:.75rem}
.score-grid .form-control{width:100%;min-width:0;max-width:90px;margin:auto;padding:.4rem .1rem;text-align:center;border-color:#83b5ff;font-size:.875rem;appearance:textfield}
.score-grid input::-webkit-inner-spin-button{appearance:none}
.score-caption{display:none}
@isset($columns)
@container (max-width: {{ 165 + max(2,count($columns))*86 }}px){
    .score-grid table.table,.score-grid tbody{display:block}
    .score-grid thead{display:none}
    .score-grid tbody tr{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(120px,100%),1fr))}
    .score-grid .table tbody tr>th:first-child{grid-column:1/-1;width:auto;background:var(--bs-tertiary-bg,#eff6ff)}
    .score-grid tbody td{display:flex;flex-direction:column;align-items:center;justify-content:space-between;gap:.45rem}
    .score-caption{display:block;font-weight:600}
    .score-grid td[colspan]{grid-column:1/-1}
}
@endisset
</style>
@if(!$room)
<h1 class="fw-bold">Examinations</h1>
<p class="text-body-secondary mb-4">Choose a class to review results and enter scores.</p>
<h2 class="h5 mb-3">My classes <span class="badge bg-primary-subtle text-primary">{{ $classes->count() }}</span></h2>
<div class="score-cards">
@forelse($classes as $item)
    <a @class(['score-card', 'is-homeroom' => $item->isHome]) href="{{ route('modules.index', ['examinations','class'=>$item->id]) }}">
        <div class="d-flex align-items-center justify-content-between">
            <span class="badge rounded-pill p-2 {{ $item->isHome ? '' : 'bg-primary-subtle text-primary' }}">
                <i class="bi {{ $item->isHome ? 'bi-house-door-fill' : 'bi-book' }} me-1"></i>{{ $item->isHome ? 'Homeroom' : 'Teaching' }}
            </span>
            <small><i class="bi bi-people me-1"></i>{{ $item->students_count }} students</small>
        </div>
        <strong class="fs-5">{{ $item->label }}</strong>
        <span class="mt-auto {{ $item->isHome ? 'score-link' : 'text-primary' }}">{{ $item->isHome ? 'Scores & attendance' : 'Open scores' }} <i class="bi bi-arrow-right ms-1"></i></span>
    </a>
@empty
    <p>No classes assigned yet.</p>
@endforelse
</div>
@else
<a href="{{ route('modules.index','examinations') }}"><i class="bi bi-arrow-left"></i> My classes</a>
<h1 class="h3 fw-bold my-3">{{ $room->label }}</h1>
<div class="score-panel overflow-hidden">
    <div class="p-4 d-flex flex-wrap gap-3 justify-content-between align-items-center">
        <div>
            <h2 class="h5">{{ $room->isHome ? 'Homeroom scores' : 'Class scores' }} · {{ $students->count() }} students</h2>
            <small>Enter monthly scores for the selected month. Dated exams stay visible across months.<br>
            <i class="bi bi-lock"></i> Other subjects are read-only. Blank fields leave saved marks unchanged.</small>
        </div>
        <form class="d-flex align-items-end gap-2">
            <input type="hidden" name="class" value="{{ $room->id }}">
            <label>Score month<input type="month" name="month" value="{{ $month }}" class="form-control mt-1" required></label>
            <button class="btn btn-outline-primary">Show</button>
        </form>
    </div>
    <form method="post" action="{{ route('teacher.scores.store',$room->id) }}">
        @csrf
        <input type="hidden" name="month" value="{{ $month }}">
        @php($columns = collect($columns)->sortByDesc('editable'))
        <div class="score-grid">
            <table class="table mb-0">
                <thead><tr><th>Student</th>
                @foreach($columns as $column)
                    <th class="{{ $column['editable'] ? 'text-primary' : '' }}">
                        @unless($column['editable'])<i class="bi bi-lock" aria-label="Read only"></i>@endunless
                        {{ $column['name'] }}<small class="d-block fw-normal mt-1">{{ $column['label'] === 'Monthly score' ? 'Monthly' : $column['label'] }} / {{ $column['max'] }}</small>
                    </th>
                @endforeach
                </tr></thead>
                <tbody>
                @forelse($students as $student)
                    <tr><th scope="row">{{ $student->name }}<small class="d-block fw-normal">{{ $student->student_number }}</small></th>
                    @foreach($columns as $key => $column)
                        @php($mark = $key === 'attendance' ? ($attendance[$student->id] ?? null) : ($grades[$column['exam'].'.'.$student->id]->marks ?? null))
                        <td>
                            <span class="score-caption {{ $column['editable'] ? 'text-primary' : '' }}">
                                @unless($column['editable'])<i class="bi bi-lock"></i>@endunless
                                {{ $column['name'] }}
                                <small class="d-block fw-normal">{{ $column['label'] }} / {{ $column['max'] }}</small>
                            </span>
                            @if($column['editable'])
                                <input class="form-control" type="number" min="0" max="{{ $column['max'] }}" step="0.01"
                                    aria-label="{{ $student->name }} · {{ $column['name'] }} · {{ $column['label'] }}"
                                    name="scores[{{ $key }}][{{ $student->id }}]" placeholder="—"
                                    value="{{ old('scores.'.$key.'.'.$student->id, $mark) }}">
                            @else
                                {{ $mark ?? '—' }}
                            @endif
                        </td>
                    @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($columns)+1 }}">No students enrolled.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($students->isNotEmpty() && collect($columns)->contains('editable',true))
            <div class="p-3 text-end"><button class="btn btn-primary"><i class="bi bi-check2 me-1"></i> Save scores</button></div>
        @endif
    </form>
</div>
@endif
@endsection
