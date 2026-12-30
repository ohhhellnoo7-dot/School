@extends('school.layout')
@section('title', __('Exam/Assignment'))
@include('school.assignments.assets')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/teacher-assignments.css') }}?v={{ filemtime(public_path('css/teacher-assignments.css')) }}">
<link rel="stylesheet" href="{{ asset('css/online-exams.css') }}?v={{ filemtime(public_path('css/online-exams.css')) }}">
@endpush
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
        <label>Score <input class="form-control" type="number" required name="score" min="0" step="0.01"> / <span data-score-max></span></label>
        <button class="btn btn-primary">Save score</button>
        <small data-monthly-target></small>
        <small role="status"></small>
    </form>
</dialog>
@endunless
<div class="aw ta-board">
    <header class="aw-head">
        <span class="aw-icon"><i class="bi bi-clipboard2-check"></i></span>
        <div><h1>Exam/Assignment</h1><p>{{ $admin ? 'View assignments and submission progress across all teachers.' : 'Set requirements, deadlines and team sizes for your classes.' }}</p></div>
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
        <a class="btn btn-primary aw-create-exam" href="{{ route('online-exams.create') }}"><i class="bi bi-ui-checks"></i> Create examination</a>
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
    <section class="online-exam-list" id="online-examinations">
        <header><div><h2><i class="bi bi-journal-check"></i> Online examinations</h2><p>Timed exams, student submissions and written answer scoring.</p></div><a class="btn btn-outline-primary" href="{{ route('online-exams.create') }}"><i class="bi bi-plus-lg"></i> Create examination</a></header>
        @forelse($onlineExams as $onlineExam)
            <article class="online-exam-row">
                <span class="online-exam-row-icon"><i class="bi bi-ui-checks"></i></span>
                <div class="online-exam-row-copy"><strong>{{ $onlineExam->name }}</strong><span>{{ $onlineExam->skill }} · {{ $onlineExam->subject?->name }} · {{ $onlineExam->subject?->schoolClass?->label }}</span></div>
                <span class="online-exam-row-meta">{{ $onlineExam->date->format('M j, Y') }} · {{ $onlineExam->total_marks }} points</span>
                <a class="btn btn-sm btn-primary" href="{{ route('online-exams.attempts', $onlineExam->id) }}">Answers ({{ $onlineExam->submissions_count }})</a>
            </article>
        @empty
            <p class="online-exam-list-empty">No online examinations yet. Create one to add questions and assign it to a class.</p>
        @endforelse
    </section>
</div>
@endsection
