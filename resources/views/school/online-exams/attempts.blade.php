@extends('school.layout')
@section('title', 'Examination answers')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/online-exams.css') }}?v={{ filemtime(public_path('css/online-exams.css')) }}">
@endpush
@section('content')
<main class="online-exam-page">
    <a class="online-back" href="{{ route('modules.index', 'assignments') }}#online-examinations"><i class="bi bi-arrow-left"></i> Exam/Assignment</a>
    <header class="online-exam-heading"><span class="online-exam-mark"><i class="bi bi-card-checklist"></i></span><div><h1>Student answers</h1><p>{{ $exam->name }} · {{ $exam->subject?->schoolClass?->label }} · {{ $exam->skill }}</p></div></header>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @forelse($attempts as $attempt)
        <section class="online-exam-panel">
            <div class="online-question-heading"><strong>{{ $attempt->student->name }} <span class="text-secondary">· {{ $attempt->student->student_number }}</span></strong><span>{{ $attempt->marks !== null ? $attempt->marks.' / '.$exam->total_marks : 'Needs written score' }}</span></div>
            <form method="post" action="{{ route('online-exams.grade', [$exam->id, $attempt->id]) }}">
                @csrf
                @foreach($exam->questions as $index => $question)
                    <div class="online-review-answer">
                        <strong>Question {{ $index + 1 }} · {{ $question['points'] }} points</strong>
                        <p>{{ $question['prompt'] }}</p>
                        <p><strong>Student answer:</strong> {{ $attempt->answers[$index] ?? 'No answer' }}</p>
                        @if($question['type'] === 'multiple_choice')
                            <small>Automatic score: {{ $attempt->question_scores[$index] ?? 0 }} / {{ $question['points'] }}</small>
                        @else
                            <label>Score for this answer
                                <input class="form-control" type="number" name="scores[{{ $index }}]" min="0" max="{{ $question['points'] }}" step="0.01" required value="{{ $attempt->question_scores[$index] ?? '' }}">
                            </label>
                        @endif
                    </div>
                @endforeach
                <div class="d-flex justify-content-between align-items-center gap-3 mt-3"><small class="text-secondary">Submitted {{ $attempt->submitted_at->format('M j, Y · g:i A') }}</small><button class="btn btn-primary">Save score</button></div>
            </form>
        </section>
    @empty
        <section class="online-exam-panel"><p class="mb-0">No students have submitted this examination yet.</p></section>
    @endforelse
</main>
@endsection
