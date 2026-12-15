@extends('school.layout')
@section('title', __('Assignments'))
@include('school.assignments.assets')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/student-assignments.css') }}?v={{ filemtime(public_path('css/student-assignments.css')) }}">
@endpush
@section('content')
<div class="aw study-board" data-read-url="{{ route('assignments.read') }}">
    <header class="study-hero">
        <span class="aw-icon"><i class="bi bi-clipboard2-check"></i></span>
        <div><h1>Assignments</h1><p>Open a teacher’s profile to read requirements and join a team.</p></div>
        <div class="study-art" aria-hidden="true"><img src="{{ asset('images/homeroom-desk-art.png') }}" alt=""><img src="{{ asset('images/assignment-laptop.svg') }}" alt=""></div>
    </header>
    <div data-assignment-profiles>
    @fragment('profiles')
    @forelse($profiles as $teacherId => $items)
        @php
            $subject = $items->first()->subject;
            $teacher = $items->first()->author ?? $subject->teacher ?? $subject->schoolClass->teacher;
            $unread = $items->filter(fn ($item) => !$item->participants->firstWhere('student_id', $student?->id)?->read_at)->modelKeys();
        @endphp
        <details class="aw-profile panel" data-teacher="{{ $teacherId }}" data-unread="{{ json_encode($unread) }}" @if($profiles->count() === 1 || $items->contains('id', session('joined') ?? old('assignment_id'))) open @endif>
            <summary @if($profiles->count() === 1) hidden @endif>
                @if($teacher)<img src="{{ $teacher->profile_photo_url }}" alt="" width="54" height="54">@else<i class="bi bi-book fs-2"></i>@endif
                <span><strong>{{ $teacher?->name ?? 'Class assignments' }}</strong><small>{{ $items->map->courseLabel()->unique()->join(' · ') }}</small></span>
                @if($unread)<span class="badge rounded-pill text-bg-danger" data-count aria-label="{{ count($unread) }} unread">{{ count($unread) }}</span>@endif
                <span class="ms-auto">{{ $items->count() }} {{ Str::plural('assignment', $items->count()) }}</span>
                <i class="bi bi-chevron-down"></i>
            </summary>
            <div class="study-list">
                @foreach($items as $work)
                    <article class="study-work" id="assignment-{{ $work->id }}">
                        @include('school.assignments.student-work', ['total' => $profiles->sum(fn ($group) => $group->count())])
                    </article>
                @endforeach
            </div>
        </details>
    @empty
        <p class="panel p-4">No assignments have been posted for your classes yet.</p>
    @endforelse
    @endfragment
    </div>
</div>
@endsection
