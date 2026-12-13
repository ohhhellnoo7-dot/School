@extends('school.layout')
@section('title', 'Examinations')
@section('content')
<style>
.score-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,290px),1fr));gap:1rem}
.score-card{background:var(--bs-body-bg,white);border:1px solid #93b8ee66;border-radius:22px;box-shadow:0 8px 22px #164a9010}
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
</style>
@if(!$room)
<h1 class="fw-bold">Examinations</h1>
<p class="text-body-secondary mb-4">Choose a class to review results and enter scores.</p>
@isset($profiles)
    <section class="card p-3 mb-4">
        <h2 class="h5">Khmer monthly score maximums</h2>
        <p>Changes apply to new scoring months. The first saved monthly mark locks the scale for that class and month.</p>
        <form class="d-flex align-items-end gap-2 mb-3">
            <input type="hidden" name="scores" value="1">
            <label>Grade and track
                <select class="form-select" name="profile">
                @foreach($profiles as $key=>$option)
                    <option value="{{ $key }}" @selected((string)$profile === (string)$key)>Grade {{ $option['grade'] }} {{ \App\Models\ClassGroup::STREAMS[$option['stream']] ?? '' }}</option>
                @endforeach
                </select>
            </label>
            <button class="btn btn-outline-primary">Load</button>
        </form>
        <form method="post" action="{{ route('scores.settings') }}">
            @csrf
            @method('PUT')
            <div class="row g-3">
                @foreach($maxima as $name=>$max)
                <label class="col-6 col-md-3">{{ $name }}
                    <input class="form-control" name="maximums[{{ $name }}]" type="number" min="1" max="10000" required value="{{ old('maximums.'.$name, $max) }}">
                </label>
                @endforeach
            </div>
            <input type="hidden" name="profile" value="{{ $profile }}">
            <button class="btn btn-primary mt-3">Save Grade {{ $profiles[$profile]['grade'] }} {{ \App\Models\ClassGroup::STREAMS[$profiles[$profile]['stream']] ?? '' }} maximums</button>
            <span class="ms-2">Configured total / {{ array_sum($maxima) }}</span>
        </form>
    </section>
@endisset
<h2 class="h5 mb-3">{{ isset($profiles) ? 'All classes' : 'My classes' }} <span class="badge bg-primary-subtle text-primary">{{ $classes->count() }}</span></h2>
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
@include('school.score-sheet')
@endif
@endsection
