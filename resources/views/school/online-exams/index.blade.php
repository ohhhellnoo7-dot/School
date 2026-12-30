@extends('school.layout')
@section('title', __('Examination'))
@push('styles')
<link rel="stylesheet" href="{{ asset('css/online-exams.css') }}?v={{ filemtime(public_path('css/online-exams.css')) }}">
@endpush
@section('content')
<main class="online-exam-page">
    <header class="online-exam-heading online-exam-index-heading">
        <span class="online-exam-mark"><i class="bi bi-journal-check"></i></span>
        <div><h1>Examination</h1><p>Create subject sections, set a time limit, and review student answers.</p></div>
        <a class="btn btn-primary ms-auto" href="{{ route('online-exams.create') }}"><i class="bi bi-plus-lg"></i> Create examination</a>
    </header>
    <section class="online-exam-list" id="online-examinations">
        @forelse($exams as $exam)
            <article class="online-exam-row">
                <span class="online-exam-row-icon"><i class="bi bi-ui-checks"></i></span>
                <div class="online-exam-row-copy"><strong>{{ $exam->name }}</strong><span>{{ $exam->online_subjects->join(' · ') }} · {{ $exam->subject?->schoolClass?->label }}</span></div>
                <span class="online-exam-row-meta">{{ $exam->date->format('M j, Y') }} · {{ $exam->online_total_marks }} points · {{ $exam->duration_minutes }} min</span>
                <a class="btn btn-sm btn-primary" href="{{ route('online-exams.attempts', $exam->id) }}">Student answers ({{ $exam->submissions_count }})</a>
            </article>
        @empty
            <div class="online-exam-list-empty"><strong>No examinations yet</strong><p class="mb-0 mt-1">Create an examination, then choose one or more subjects from your class.</p></div>
        @endforelse
    </section>
</main>
@endsection
