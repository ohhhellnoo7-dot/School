@extends('school.layout')
@section('title', 'Examinations')
@section('content')
<style>
.score-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,290px),1fr));gap:1rem}
.score-card,.score-panel{background:var(--bs-body-bg,white);border:1px solid #93b8ee66;border-radius:22px;box-shadow:0 8px 22px #164a9010}
.score-card{display:flex;flex-direction:column;gap:1rem;padding:1.4rem;color:inherit;text-decoration:none}
.score-card:hover,.score-card:focus-visible{border-color:#287afa;box-shadow:0 8px 22px #164a9020}
.score-grid{overflow:auto;max-height:62vh}
.score-grid table{border-collapse:separate;border-spacing:0}
.score-grid th,.score-grid td{padding:1rem;vertical-align:middle;min-width:165px;text-align:center}
.score-grid thead th{position:sticky;top:0;background:var(--bs-tertiary-bg,#eff6ff);z-index:2;text-transform:none;white-space:normal}
.score-grid tr>:first-child{position:sticky;left:0;text-align:left;min-width:clamp(135px,24vw,245px);background:var(--bs-body-bg,white);z-index:1;white-space:normal}
.score-grid thead tr>:first-child{z-index:3}
.score-grid input{max-width:105px;margin:auto;text-align:center;border-color:#83b5ff}
</style>
@if(!$room)
<h1 class="fw-bold">Examinations</h1>
<p class="text-body-secondary mb-4">Choose a class to review results and enter scores.</p>
<h2 class="h5 mb-3">My classes <span class="badge bg-primary-subtle text-primary">{{ $classes->count() }}</span></h2>
<div class="score-cards">
@forelse($classes as $item)
    <a class="score-card" href="{{ route('modules.index', ['examinations','class'=>$item->id]) }}">
        <div class="d-flex align-items-center justify-content-between">
            <span class="badge rounded-pill p-2 {{ $item->isHome ? 'bg-success-subtle text-success' : 'bg-primary-subtle text-primary' }}">
                <i class="bi {{ $item->isHome ? 'bi-house-door' : 'bi-book' }} me-1"></i>{{ $item->isHome ? 'Homeroom' : 'Teaching' }}
            </span>
            <small><i class="bi bi-people me-1"></i>{{ $item->students_count }} students</small>
        </div>
        <strong class="fs-5">{{ $item->label }}</strong>
        <span class="mt-auto text-primary">Open scores <i class="bi bi-arrow-right ms-1"></i></span>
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
        <div class="score-grid">
            <table class="table mb-0">
                <thead><tr><th>Student</th>
                @foreach($columns as $column)
                    <th class="{{ $column['editable'] ? 'text-primary' : '' }}">
                        @unless($column['editable'])<i class="bi bi-lock" aria-label="Read only"></i>@endunless
                        {{ $column['name'] }}<small class="d-block fw-normal mt-1">{{ $column['label'] }} / {{ $column['max'] }}</small>
                    </th>
                @endforeach
                </tr></thead>
                <tbody>
                @forelse($students as $student)
                    <tr><th scope="row">{{ $student->name }}<small class="d-block fw-normal">{{ $student->student_number }}</small></th>
                    @foreach($columns as $key => $column)
                        @php($mark = $key === 'attendance' ? ($attendance[$student->id] ?? null) : ($grades[$column['exam'].'.'.$student->id]->marks ?? null))
                        <td>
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
