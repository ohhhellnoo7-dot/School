@extends('school.layout')
@section('title', $exam->name)
@push('styles')
<link rel="stylesheet" href="{{ asset('css/online-exams.css') }}?v={{ filemtime(public_path('css/online-exams.css')) }}">
@endpush
@push('scripts')
<script defer src="{{ asset('js/online-exam-timer.js') }}?v={{ filemtime(public_path('js/online-exam-timer.js')) }}"></script>
@endpush
@section('content')
<main class="online-exam-page online-take-shell">
    <a class="online-back" href="{{ route('dashboard', ['section' => 'coursework']) }}"><i class="bi bi-arrow-left"></i> Coursework</a>
    <header class="online-exam-heading">
        <span class="online-exam-mark"><i class="bi bi-journal-check"></i></span>
        <div><h1>{{ $exam->name }}</h1><p>{{ $exam->subject?->name }} · {{ $exam->skill }} · {{ $exam->subject?->schoolClass?->label }}</p></div>
    </header>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <section class="online-exam-panel">
        <div class="online-take-banner">
            <div><strong>{{ $exam->date->translatedFormat('l, M j, Y') }} · {{ $startsAt?->format('g:i A') }}</strong><div class="text-secondary">{{ $exam->duration_minutes }} minutes · {{ $exam->total_marks }} points</div></div>
            @if($attempt && !$attempt->submitted_at)<div><small>Time remaining</small><div class="online-take-clock" data-exam-clock data-ends="{{ $endsAt?->timestamp }}">--:--</div></div>@endif
        </div>
        @if($exam->instructions)<p>{{ $exam->instructions }}</p>@endif
        @if($exam->source_file_path)<p><a class="btn btn-outline-primary" href="{{ route('online-exams.source', $exam->id) }}"><i class="bi bi-file-earmark-arrow-down"></i> Open question source: {{ $exam->source_file_name }}</a></p>@endif

        @if($attempt?->submitted_at)
            <div class="alert alert-success mb-0">
                @if($attempt->marks !== null)
                    <strong>Your score: {{ $attempt->marks }} / {{ $exam->total_marks }}</strong>
                @else
                    Your answers were submitted. Your teacher will score the written questions.
                @endif
            </div>
        @elseif($attempt)
            <form method="post" action="{{ route('online-exams.submit', $exam->id) }}" data-exam-answer-form>
                @csrf
                @foreach($questions as $index => $question)
                    <article class="online-question online-take-question">
                        <header><strong>Question {{ $index + 1 }} <span class="text-secondary">· {{ $question['points'] }} {{ \Illuminate\Support\Str::plural('point', $question['points']) }}</span></strong></header>
                        <p>{{ $question['prompt'] }}</p>
                        @if($question['type'] === 'multiple_choice')
                            @foreach($question['choices'] as $choiceIndex => $choice)
                                <label class="online-student-choice"><input type="radio" name="answers[{{ $index }}]" value="{{ $choiceIndex }}" @checked((string) old('answers.'.$index, $attempt->answers[$index] ?? '') === (string) $choiceIndex)> {{ $choice }}</label>
                            @endforeach
                        @else
                            <label>Your answer<textarea class="form-control" rows="4" maxlength="5000" name="answers[{{ $index }}]">{{ old('answers.'.$index, $attempt->answers[$index] ?? '') }}</textarea></label>
                        @endif
                    </article>
                @endforeach
                <div class="online-take-submit"><button class="btn btn-primary" type="submit" data-submit-exam><i class="bi bi-send"></i> Submit answers</button></div>
            </form>
        @elseif(!$startsAt || now(config('classrooms.timezone'))->lt($startsAt))
            <div class="alert alert-info mb-0">This examination opens at {{ $startsAt?->format('M j, Y · g:i A') }}.</div>
        @else
            <div class="alert alert-secondary mb-0">The time window for this examination has ended.</div>
        @endif
    </section>
</main>
@endsection
