@extends('school.layout')
@section('title', __('Create examination'))
@push('styles')
<link rel="stylesheet" href="{{ asset('css/online-exams.css') }}?v={{ filemtime(public_path('css/online-exams.css')) }}">
@endpush
@push('scripts')
<script defer src="{{ asset('js/online-exam-builder.js') }}?v={{ filemtime(public_path('js/online-exam-builder.js')) }}"></script>
@endpush
@section('content')
@php
    $defaultClass = $classes->first();
    $oldClass = (int) old('target_class_id', $defaultClass?->id);
    $oldSections = old('sections', []);
@endphp
<main class="online-exam-page">
    <header class="online-exam-heading">
        <a href="{{ route('modules.index', 'assignments') }}" class="online-back"><i class="bi bi-arrow-left"></i> Examinations</a>
        <span class="online-exam-mark"><i class="bi bi-ui-checks"></i></span>
        <div><h1>Create examination</h1><p>Choose your class subjects, build each section, and publish one timed exam.</p></div>
    </header>

    @if($classes->isEmpty())
        <section class="online-exam-panel"><h2>No eligible classes</h2><p>Online examinations are available for non-Khmer classes with subjects assigned to your account.</p></section>
    @else
    <form class="online-exam-form" method="post" action="{{ route('online-exams.store') }}" enctype="multipart/form-data" data-exam-builder>
        @csrf
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
        <section class="online-exam-panel">
            <div class="online-section-title"><span>01</span><div><h2>Exam and class</h2><p>Subjects shown below come from the selected class.</p></div></div>
            <fieldset class="online-target-options"><legend>Publish to</legend>
                <label class="online-target-card"><input type="radio" name="target_mode" value="single" @checked(old('target_mode', 'single') === 'single')><span><i class="bi bi-mortarboard"></i><strong>One class</strong><small>Choose a class and its subjects</small></span></label>
                <label class="online-target-card"><input type="radio" name="target_mode" value="all" @checked(old('target_mode') === 'all')><span><i class="bi bi-collection"></i><strong>Matching classes</strong><small>Use these subject sections across classes</small></span></label>
            </fieldset>
            <div class="online-exam-grid">
                <label data-single-field>Class
                    <select class="form-select" name="target_class_id" data-class-select required>
                        @foreach(['weekday' => 'Weekday classes', 'weekend' => 'Weekend classes'] as $dayType => $label)
                            <optgroup label="{{ $label }}">
                                @foreach($classes->where('examDays', $dayType) as $class)
                                    <option value="{{ $class->id }}" data-subjects="{{ $class->examSubjects->pluck('name')->values()->toJson() }}" @selected($oldClass === $class->id)>{{ $class->label }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label data-all-field hidden>Class schedule
                    <select class="form-select" name="class_days" data-class-days disabled>
                        <option value="all" @selected(old('class_days', 'all') === 'all')>Weekday and weekend classes</option>
                        <option value="weekday" @selected(old('class_days') === 'weekday')>Weekday classes only</option>
                        <option value="weekend" @selected(old('class_days') === 'weekend')>Weekend classes only</option>
                    </select>
                </label>
                <label>Examination name
                    <input class="form-control" name="name" maxlength="255" required value="{{ old('name') }}" placeholder="e.g. Unit 3 Examination">
                </label>
            </div>
        </section>

        <section class="online-exam-panel">
            <div class="online-section-title"><span>02</span><div><h2>Subject sections</h2><p>Select a subject, add Q&amp;A or multiple-choice questions, then add another subject. Each subject needs at least 10 points.</p></div></div>
            <label>Instructions for students <span class="online-optional">Optional</span>
                <textarea class="form-control" rows="3" name="instructions" maxlength="5000" placeholder="Explain how students should complete this examination.">{{ old('instructions') }}</textarea>
            </label>
            <div class="online-subject-section-list" data-section-list>
                @foreach($oldSections as $sectionIndex => $section)
                    <article class="online-subject-section" data-section data-index="{{ $sectionIndex }}">
                        <header><div><span class="online-section-kicker">SUBJECT SECTION</span><h3>Section <span data-section-number>{{ $loop->iteration }}</span></h3></div><div class="online-section-total" data-section-total>0 points</div><button type="button" data-remove-section class="online-remove-question" aria-label="Remove subject section"><i class="bi bi-trash"></i></button></header>
                        <label>Subject
                            <select class="form-select" name="sections[{{ $sectionIndex }}][subject_name]" data-section-subject required>
                                @foreach($courses as $course)<option value="{{ $course }}" @selected(($section['subject_name'] ?? $courses->first()) === $course)>{{ $course }}</option>@endforeach
                            </select>
                        </label>
                        <div class="online-question-list" data-question-list>
                            @foreach(($section['questions'] ?? []) as $questionIndex => $question)
                                <article class="online-question" data-question data-index="{{ $questionIndex }}">
                                    <header><strong>Question <span data-question-number>{{ $loop->iteration }}</span></strong><button type="button" class="online-remove-question" data-remove-question aria-label="Remove question"><i class="bi bi-trash"></i></button></header>
                                    <div class="online-question-fields">
                                        <label>Question type<select class="form-select" name="sections[{{ $sectionIndex }}][questions][{{ $questionIndex }}][type]" data-question-type><option value="written" @selected(($question['type'] ?? 'written') === 'written')>Q&amp;A · Student writes an answer</option><option value="multiple_choice" @selected(($question['type'] ?? '') === 'multiple_choice')>Multiple choice</option></select></label>
                                        <label>Points<input class="form-control" type="number" min="1" max="1000" step="1" name="sections[{{ $sectionIndex }}][questions][{{ $questionIndex }}][points]" value="{{ $question['points'] ?? 1 }}" required data-question-points></label>
                                    </div>
                                    <label>Question<textarea class="form-control" rows="3" maxlength="5000" name="sections[{{ $sectionIndex }}][questions][{{ $questionIndex }}][prompt]" required>{{ $question['prompt'] ?? '' }}</textarea></label>
                                    <div class="online-choice-fields" data-choice-fields @if(($question['type'] ?? '') !== 'multiple_choice') hidden @endif>
                                        <strong>Answer choices</strong><div data-choice-list>
                                            @foreach(($question['choices'] ?? ['', '', '', '']) as $choiceIndex => $choice)
                                                <label class="online-choice-row"><span>{{ chr(65 + $choiceIndex) }}</span><input class="form-control" name="sections[{{ $sectionIndex }}][questions][{{ $questionIndex }}][choices][{{ $choiceIndex }}]" value="{{ $choice }}" maxlength="500" @if(($question['type'] ?? '') === 'multiple_choice') required @endif><button type="button" data-remove-choice aria-label="Remove choice"><i class="bi bi-x"></i></button></label>
                                            @endforeach
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-add-choice><i class="bi bi-plus"></i> Add answer choice</button>
                                        <label class="online-correct-answer">Correct answer<select class="form-select" name="sections[{{ $sectionIndex }}][questions][{{ $questionIndex }}][answer]" @if(($question['type'] ?? '') !== 'multiple_choice') disabled @endif><option value="">Choose correct answer</option>@foreach(($question['choices'] ?? ['', '', '', '']) as $choiceIndex => $choice)<option value="{{ $choiceIndex }}" @selected((string) ($question['answer'] ?? '') === (string) $choiceIndex)>{{ chr(65 + $choiceIndex) }}</option>@endforeach</select></label>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                        <div class="online-question-actions"><button class="btn btn-outline-primary btn-sm" type="button" data-add-question><i class="bi bi-plus-lg"></i> Add question</button><span data-section-guidance>Add questions until this subject reaches 10 points.</span></div>
                    </article>
                @endforeach
            </div>
            <button class="btn btn-outline-primary" type="button" data-add-section><i class="bi bi-plus-lg"></i> Add another subject</button>
            <label class="online-source-file">Question source file <span class="online-optional">Optional</span>
                <input class="form-control" type="file" name="source_file" accept=".pdf,.doc,.docx,.txt,.png,.jpg,.jpeg,.mp3,.wav,.m4a,.ogg">
                <small>PDF, Word, text, image, or listening audio; up to 20 MB. Students can open this file during the exam.</small>
            </label>
        </section>

        <section class="online-exam-panel">
            <div class="online-section-title"><span>03</span><div><h2>Exam schedule</h2><p>All subject sections share this start time and duration.</p></div></div>
            <div class="online-exam-grid online-schedule-grid">
                <label>Exam date<input class="form-control" type="date" name="date" required min="{{ today()->toDateString() }}" value="{{ old('date') }}"></label>
                <label>Start time<input class="form-control" type="time" name="start_time" required value="{{ old('start_time') }}"></label>
                <label>Duration in hours<input class="form-control" type="number" name="duration_hours" min="0.5" max="8" step="0.5" required value="{{ old('duration_hours', 1) }}"></label>
            </div>
        </section>
        <footer class="online-exam-footer"><a class="btn btn-light" href="{{ route('modules.index', 'assignments') }}">Cancel</a><button class="btn btn-primary" type="submit"><i class="bi bi-cloud-arrow-up"></i> Save and publish examination</button></footer>
    </form>
    @endif
</main>
<template data-section-template>
    <article class="online-subject-section" data-section data-index="__SECTION__">
        <header><div><span class="online-section-kicker">SUBJECT SECTION</span><h3>Section <span data-section-number></span></h3></div><div class="online-section-total" data-section-total>0 points</div><button type="button" data-remove-section class="online-remove-question" aria-label="Remove subject section"><i class="bi bi-trash"></i></button></header>
        <label>Subject<select class="form-select" name="sections[__SECTION__][subject_name]" data-section-subject required>@foreach($courses as $course)<option value="{{ $course }}">{{ $course }}</option>@endforeach</select></label>
        <div class="online-question-list" data-question-list></div>
        <div class="online-question-actions"><button class="btn btn-outline-primary btn-sm" type="button" data-add-question><i class="bi bi-plus-lg"></i> Add question</button><span data-section-guidance>Add questions until this subject reaches 10 points.</span></div>
    </article>
</template>
<template data-question-template>
    <article class="online-question" data-question data-index="__QUESTION__">
        <header><strong>Question <span data-question-number></span></strong><button type="button" class="online-remove-question" data-remove-question aria-label="Remove question"><i class="bi bi-trash"></i></button></header>
        <div class="online-question-fields">
            <label>Question type<select class="form-select" name="sections[__SECTION__][questions][__QUESTION__][type]" data-question-type><option value="written">Q&amp;A · Student writes an answer</option><option value="multiple_choice">Multiple choice</option></select></label>
            <label>Points<input class="form-control" type="number" min="1" max="1000" step="1" name="sections[__SECTION__][questions][__QUESTION__][points]" value="1" required data-question-points></label>
        </div>
        <label>Question<textarea class="form-control" rows="3" maxlength="5000" name="sections[__SECTION__][questions][__QUESTION__][prompt]" required></textarea></label>
        <div class="online-choice-fields" data-choice-fields hidden><strong>Answer choices</strong><div data-choice-list></div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add-choice><i class="bi bi-plus"></i> Add answer choice</button>
            <label class="online-correct-answer">Correct answer<select class="form-select" name="sections[__SECTION__][questions][__QUESTION__][answer]" disabled><option value="">Choose correct answer</option></select></label>
        </div>
    </article>
</template>
@endsection
