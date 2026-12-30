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
    $oldSubject = (int) old('subject_id', $classes->firstWhere('id', $oldClass)?->examSubjects?->first()?->id);
    $oldQuestions = old('questions', []);
@endphp
<main class="online-exam-page">
    <header class="online-exam-heading">
        <a href="{{ route('modules.index', 'assignments') }}" class="online-back"><i class="bi bi-arrow-left"></i> Exam/Assignment</a>
        <span class="online-exam-mark"><i class="bi bi-ui-checks"></i></span>
        <div><h1>Create examination</h1><p>Build a timed exam for a class or publish it to all matching classes.</p></div>
    </header>

    @if($classes->isEmpty())
        <section class="online-exam-panel"><h2>No eligible classes</h2><p>Online examinations are available for non-Khmer classes with a course assigned to your account.</p></section>
    @else
    <form class="online-exam-form" method="post" action="{{ route('online-exams.store') }}" enctype="multipart/form-data" data-exam-builder>
        @csrf
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
        <section class="online-exam-panel">
            <div class="online-section-title"><span>01</span><div><h2>Choose class and subject</h2><p>Students in the selected class can see and take this examination.</p></div></div>
            <fieldset class="online-target-options"><legend>Publish to</legend>
                <label class="online-target-card"><input type="radio" name="target_mode" value="single" @checked(old('target_mode', 'single') === 'single')><span><i class="bi bi-mortarboard"></i><strong>One class</strong><small>Choose a class and course</small></span></label>
                <label class="online-target-card"><input type="radio" name="target_mode" value="all" @checked(old('target_mode') === 'all')><span><i class="bi bi-collection"></i><strong>All matching classes</strong><small>Choose weekday/weekend and course</small></span></label>
            </fieldset>
            <div class="online-exam-grid">
                <label data-single-field>Class
                    <select class="form-select" name="target_class_id" data-class-select>
                        @foreach(['weekday' => 'Weekday classes', 'weekend' => 'Weekend classes'] as $dayType => $label)
                            <optgroup label="{{ $label }}">
                                @foreach($classes->where('examDays', $dayType) as $class)
                                    <option value="{{ $class->id }}" @selected($oldClass === $class->id)>{{ $class->label }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </label>
                <label data-all-field hidden>Class schedule
                    <select class="form-select" name="class_days" data-class-days>
                        <option value="all" @selected(old('class_days', 'all') === 'all')>Weekday and weekend classes</option>
                        <option value="weekday" @selected(old('class_days') === 'weekday')>Weekday classes only</option>
                        <option value="weekend" @selected(old('class_days') === 'weekend')>Weekend classes only</option>
                    </select>
                </label>
                <label data-single-field>Course
                    <select class="form-select" name="subject_id" data-subject-select>
                        @foreach($classes as $class)
                            @foreach($class->examSubjects as $subject)
                                <option value="{{ $subject->id }}" data-class-id="{{ $class->id }}" @selected($oldSubject === $subject->id)>{{ $subject->name }}</option>
                            @endforeach
                        @endforeach
                    </select>
                </label>
                <label data-all-field hidden>Course for matching classes
                    <select class="form-select" name="course_name" data-course-select>
                        @foreach($courses as $course)<option value="{{ $course }}" @selected(old('course_name', $courses->first()) === $course)>{{ $course }}</option>@endforeach
                    </select>
                </label>
                <label>Subject skill
                    <select class="form-select" name="skill" required>
                        @foreach(['Vocabulary', 'Reading', 'Listening', 'Grammar', 'Writing'] as $skill)
                            <option value="{{ $skill }}" @selected(old('skill', 'Vocabulary') === $skill)>{{ $skill }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Examination name
                    <input class="form-control" name="name" maxlength="255" required value="{{ old('name') }}" placeholder="e.g. Unit 3 Vocabulary Test">
                </label>
            </div>
        </section>

        <section class="online-exam-panel">
            <div class="online-section-title"><span>02</span><div><h2>Questions and points</h2><p>Write questions here, or attach a source file students can open during the exam. Total points must be at least 10.</p></div></div>
            <label>Instructions for students <span class="online-optional">Optional</span>
                <textarea class="form-control" rows="3" name="instructions" maxlength="5000" placeholder="Explain how students should complete this exam.">{{ old('instructions') }}</textarea>
            </label>
            <div class="online-question-heading"><strong>Questions</strong><span data-question-total>0 points</span></div>
            <div class="online-question-list" data-question-list>
                @foreach($oldQuestions as $index => $question)
                    <article class="online-question" data-question data-index="{{ $index }}">
                        <header><strong>Question <span data-question-number>{{ $loop->iteration }}</span></strong><button type="button" class="online-remove-question" data-remove-question aria-label="Remove question"><i class="bi bi-trash"></i></button></header>
                        <div class="online-question-fields">
                            <label>Question type<select class="form-select" name="questions[{{ $index }}][type]" data-question-type><option value="written" @selected(($question['type'] ?? 'written') === 'written')>Written answer</option><option value="multiple_choice" @selected(($question['type'] ?? '') === 'multiple_choice')>Multiple choice</option></select></label>
                            <label>Points<input class="form-control" type="number" min="1" max="1000" step="1" name="questions[{{ $index }}][points]" value="{{ $question['points'] ?? 1 }}" required data-question-points></label>
                        </div>
                        <label>Question<textarea class="form-control" rows="3" maxlength="5000" name="questions[{{ $index }}][prompt]" required>{{ $question['prompt'] ?? '' }}</textarea></label>
                        <div class="online-choice-fields" data-choice-fields @if(($question['type'] ?? '') !== 'multiple_choice') hidden @endif>
                            <strong>Answer choices</strong>
                            <div data-choice-list>
                                @foreach(($question['choices'] ?? ['', '', '', '']) as $choiceIndex => $choice)
                                    <label class="online-choice-row"><span>{{ chr(65 + $choiceIndex) }}</span><input class="form-control" name="questions[{{ $index }}][choices][{{ $choiceIndex }}]" value="{{ $choice }}" maxlength="500" @if(($question['type'] ?? '') === 'multiple_choice') required @endif><button type="button" data-remove-choice aria-label="Remove choice"><i class="bi bi-x"></i></button></label>
                                @endforeach
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-add-choice><i class="bi bi-plus"></i> Add answer choice</button>
                            <label class="online-correct-answer">Correct answer<select class="form-select" name="questions[{{ $index }}][answer]" @if(($question['type'] ?? '') !== 'multiple_choice') disabled @endif><option value="">Choose correct answer</option>@foreach(($question['choices'] ?? ['', '', '', '']) as $choiceIndex => $choice)<option value="{{ $choiceIndex }}" @selected((string) ($question['answer'] ?? '') === (string) $choiceIndex)>{{ chr(65 + $choiceIndex) }}</option>@endforeach</select></label>
                        </div>
                    </article>
                @endforeach
            </div>
            <div class="online-question-actions"><button class="btn btn-outline-primary" type="button" data-add-question><i class="bi bi-plus-lg"></i> Add question</button><span data-question-guidance>Add questions until the total reaches at least 10 points.</span></div>
            <label class="online-source-file">Question source file <span class="online-optional">Optional</span>
                <input class="form-control" type="file" name="source_file" accept=".pdf,.doc,.docx,.txt,.png,.jpg,.jpeg,.mp3,.wav,.m4a,.ogg">
                <small>PDF, Word, text, image or listening audio; up to 20 MB. Students can open this file while taking the exam.</small>
            </label>
        </section>

        <section class="online-exam-panel">
            <div class="online-section-title"><span>03</span><div><h2>Exam schedule</h2><p>The exam closes after the selected duration.</p></div></div>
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
<template data-question-template>
    <article class="online-question" data-question data-index="__INDEX__">
        <header><strong>Question <span data-question-number></span></strong><button type="button" class="online-remove-question" data-remove-question aria-label="Remove question"><i class="bi bi-trash"></i></button></header>
        <div class="online-question-fields">
            <label>Question type<select class="form-select" name="questions[__INDEX__][type]" data-question-type><option value="written">Written answer</option><option value="multiple_choice">Multiple choice</option></select></label>
            <label>Points<input class="form-control" type="number" min="1" max="1000" step="1" name="questions[__INDEX__][points]" value="1" required data-question-points></label>
        </div>
        <label>Question<textarea class="form-control" rows="3" maxlength="5000" name="questions[__INDEX__][prompt]" required></textarea></label>
        <div class="online-choice-fields" data-choice-fields hidden>
            <strong>Answer choices</strong><div data-choice-list></div>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-add-choice><i class="bi bi-plus"></i> Add answer choice</button>
            <label class="online-correct-answer">Correct answer<select class="form-select" name="questions[__INDEX__][answer]" disabled><option value="">Choose correct answer</option></select></label>
        </div>
    </article>
</template>
@endsection
