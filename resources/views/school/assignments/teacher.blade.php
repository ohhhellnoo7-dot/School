@extends('school.layout')
@section('title', __('Assignments'))
@include('school.assignments.assets')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/teacher-assignments.css') }}?v={{ filemtime(public_path('css/teacher-assignments.css')) }}">
@endpush
@section('exam-sidebar-art')
    <div class="ta-campus" aria-hidden="true"></div>
@endsection
@push('scripts')
<script defer src="{{ asset('js/teacher-assignments.js') }}?v={{ filemtime(public_path('js/teacher-assignments.js')) }}"></script>
@unless($admin)
<script defer src="{{ asset('js/assignment-review.js') }}?v={{ filemtime(public_path('js/assignment-review.js')) }}"></script>
@endunless
@endpush
@section('content')
@unless($admin)
<dialog id="assignment-review" aria-labelledby="review-title">
    <header><div><strong id="review-title"></strong><small></small></div>
        <button type="button" class="btn" aria-label="Close preview"><i class="bi bi-x-lg"></i></button>
    </header>
    <div class="review-preview" aria-live="polite"></div>
    <form>
        @csrf
        <a download><i class="bi bi-download"></i> Download</a>
        <label>Score <input class="form-control" type="number" required name="score" min="0" max="10" step="0.01"> / 10</label>
        <button class="btn btn-primary">Save score</button>
        <small role="status"></small>
    </form>
</dialog>
@endunless
<div class="aw ta-board">
    <header class="aw-head">
        <span class="aw-icon"><i class="bi bi-clipboard2-check"></i></span>
        <div><h1>Assignments</h1><p>{{ $admin ? 'View assignments and submission progress across all teachers.' : 'Set requirements, deadlines and team sizes for your classes.' }}</p></div>
        <div class="ta-art" aria-hidden="true">
            <i class="ta-plant"></i><i class="ta-books"></i><i class="ta-pens"></i>
            <img src="{{ asset('images/assignment-laptop.svg') }}" alt="">
            <img src="{{ asset('images/assignment-cap.svg') }}" alt="">
        </div>
        @if($admin)
            <a class="btn btn-primary ms-auto" id="aw-create" href="{{ route('modules.create', 'assignments') }}"><i class="bi bi-plus-lg"></i> Create assignment</a>
        @else
            <button class="btn btn-primary ms-auto" id="aw-create" @disabled($subjects->isEmpty() && count(auth()->user()->teachingPrograms()) < 2)><i class="bi bi-plus-lg"></i> Create assignment</button>
        @endif
    </header>
    @if(!$admin && $subjects->isEmpty())
        <p class="panel p-4">No teaching subjects are linked to your account. Ask your administrator to check your classes.</p>
    @endif
    @if(!$admin && ($subjects->isNotEmpty() || count(auth()->user()->teachingPrograms()) > 1))
        @include('school.assignments.form')
    @endif
    @include('school.assignments.teacher-toolbar')
    <small role="status" id="review-sync"></small>
    <div class="aw-grid" @unless($admin) data-live="{{ route('assignments.live') }}" @endunless>
        @forelse($works as $work)
            @include('school.assignments.teacher-card')
        @empty
            <p class="panel p-4">{{ $search ? 'No assignments match your search.' : 'No assignments in this view.' }}</p>
        @endforelse
    </div>
    {{ $works->links() }}
</div>
@endsection
