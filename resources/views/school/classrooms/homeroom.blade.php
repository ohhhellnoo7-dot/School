@extends('school.layout')
@section('title', __('My Homeroom'))

@push('styles')
<link rel="stylesheet" href="{{ asset('css/homeroom.css') }}?v={{ filemtime(public_path('css/homeroom.css')) }}">
@endpush
@push('scripts')
<script src="{{ asset('js/homeroom.js') }}?v={{ filemtime(public_path('js/homeroom.js')) }}" defer></script>
@endpush

@section('content')
@fragment('homeroom-content')
<div class="homeroom-page" data-homeroom-page data-loading="{{ __('Loading roster…') }}" data-error="{{ __('Could not load this roster. Try again.') }}">
    <header class="homeroom-hero">
        <a class="btn btn-sm btn-light" href="{{ route('class-groups.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ __('Back to Classes') }}</a>
        <h1><span class="homeroom-heading-icon"><i class="bi bi-house-door-fill" aria-hidden="true"></i></span>{{ __('My Homeroom') }}</h1>
        @include('school.classrooms._teacher-room-switch', ['familyRoomView' => false])
    </header>
    <p class="mb-0" role="status" data-homeroom-status hidden></p>

    @if($selectedTeachingClass ?? null)
        <section class="homeroom-summary" aria-labelledby="teaching-class-heading">
            <div class="homeroom-class">
                <span class="homeroom-class-icon"><i class="bi bi-mortarboard" aria-hidden="true"></i></span>
                <div>
                    <h2 id="teaching-class-heading">{{ $selectedTeachingClass->grade_section }}</h2>
                    <span>{{ __($selectedTeachingClass->program ?? '') }}</span>
                </div>
            </div>
            <div class="homeroom-sessions">
                @include('school.classrooms._homeroom-session-buttons', ['sessionOptions' => $homerooms->flatMap->sessions])
            </div>
            <div class="homeroom-classroom">
                <img src="{{ asset('images/classroom-card.webp') }}" alt="" width="1672" height="941">
                @if($roomNumbers->isNotEmpty())
                    <span><i class="bi bi-geo-alt" aria-hidden="true"></i>{{ trans_choice('Classroom :rooms|Classrooms :rooms', $roomNumbers->count(), ['rooms' => $roomNumbers->join(', ')]) }}</span>
                @endif
            </div>
        </section>
        @include('school.classrooms._homeroom-roster', ['rosterSession' => $selectedTeachingClass->session ?: 'Class'])
    @else
    @forelse($homerooms as $homeroom)
        @php($isSelected = $selectedSession?->class_group_id === $homeroom->id)
        <section class="homeroom-summary" aria-labelledby="homeroom-class-{{ $homeroom->id }}">
            <div class="homeroom-class">
                <span class="homeroom-class-icon"><i class="bi bi-mortarboard" aria-hidden="true"></i></span>
                <div>
                    <h2 id="homeroom-class-{{ $homeroom->id }}">{{ $homeroom->name }}</h2>
                    <span>{{ __('Grade :grade', ['grade' => $homeroom->grade]) }}{{ $homeroom->section ? ' '.$homeroom->section : '' }}</span>
                </div>
            </div>
            <div class="homeroom-sessions">
                @include('school.classrooms._homeroom-session-buttons', ['sessionOptions' => $homeroom->sessions])
                @if($homeroom->sessions->isEmpty() && $englishClasses->isEmpty())
                    <span>{{ __('No sessions assigned yet.') }}</span>
                @endif
            </div>
            <div class="homeroom-classroom">
                <img src="{{ asset('images/classroom-card.webp') }}" alt="" width="1672" height="941">
                @if($isSelected && $roomNumbers->isNotEmpty())
                    <span><i class="bi bi-geo-alt" aria-hidden="true"></i>{{ trans_choice('Classroom :rooms|Classrooms :rooms', $roomNumbers->count(), ['rooms' => $roomNumbers->join(', ')]) }}</span>
                @endif
            </div>
        </section>

        @if($isSelected)
            @include('school.classrooms._homeroom-roster', ['rosterSession' => $selectedSession->session])
        @endif
    @empty
        @empty($selectedTeachingClass)
            <p class="homeroom-summary mb-0">{{ __('You don’t have an assigned homeroom yet.') }}</p>
        @endempty
    @endforelse
    @endif
</div>
@endfragment
@endsection
