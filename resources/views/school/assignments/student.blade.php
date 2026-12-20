@extends('school.layout')
@section('title', __('Assignments'))
@include('school.assignments.assets')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/student-assignments.css') }}?v={{ filemtime(public_path('css/student-assignments.css')) }}">
<link rel="stylesheet" href="{{ asset('css/submission.css') }}?v={{ filemtime(public_path('css/submission.css')) }}">
@endpush
@push('scripts')
<script defer src="{{ asset('js/submission.js') }}?v={{ filemtime(public_path('js/submission.js')) }}"></script>
@endpush
@section('exam-sidebar-art')
    <div class="study-campus" aria-hidden="true"></div>
@endsection
@section('content')
@include('school.assignments.submission-dialog')
<dialog id="study-exit-dialog" aria-labelledby="exit-heading" aria-describedby="exit-description">
    <form method="dialog">
        <span class="exit-icon"><i class="bi bi-box-arrow-right" aria-hidden="true"></i></span>
        <h2 id="exit-heading"></h2>
        <p id="exit-description">You can join a different group before the deadline.</p>
        <div>
            <button value="stay" autofocus>Stay in group</button>
            <button value="leave">Yes, leave</button>
        </div>
    </form>
</dialog>
<dialog id="study-picker" aria-labelledby="study-picker-title">
    <form method="dialog"><h2 id="study-picker-title">My Assignments</h2><button class="btn" aria-label="Close"><i class="bi bi-x-lg"></i></button></form>
    <div data-profile-list></div>
</dialog>
<div class="aw study-board" data-read-url="{{ route('assignments.read') }}">
    <header class="study-hero">
        <span class="aw-icon"><i class="bi bi-clipboard2-check"></i></span>
        <div><h1>Assignments</h1><p>Open a teacher’s profile to read requirements and join a team.</p></div>
        <div class="study-art" aria-hidden="true"><img src="{{ asset('images/homeroom-desk-art.png') }}" alt=""><img src="{{ asset('images/assignment-laptop.svg') }}" alt=""></div>
        <div class="study-periods">
            @include('school.score-calendar', ['periodValue'=>$selectedPeriod, 'periodYears'=>$calendarYears, 'optional'=>false])
            <div data-month-notices aria-live="polite"></div>
        </div>
    </header>
    <p class="panel p-4 mx-3" data-month-empty @if($selectedPeriod) hidden @endif>No assignments have been posted yet.</p>
    <div data-assignment-profiles data-current="{{ $currentPeriod }}">
    @fragment('profiles')
    @foreach($periods as $period => $works)
    <div data-study-month="{{ $period }}" @if($period !== $selectedPeriod) hidden @endif>
    @foreach($works->groupBy(fn ($work) => $work->author_id ?: $work->subject->teacher_id ?: $work->subject->schoolClass->teacher_id ?: 0) as $teacherId => $items)
        @php
            $subject = $items->first()->subject;
            $teacher = $items->first()->author ?? $subject->teacher ?? $subject->schoolClass->teacher;
            $unread = $items->filter(fn ($item) => !$item->participants->firstWhere('student_id', $student?->id)?->read_at)->modelKeys();
        @endphp
        <details class="aw-profile panel" data-teacher="{{ $period }}-{{ $teacherId }}" data-unread="{{ json_encode($unread) }}" open>
            <summary @if($loop->first) hidden @endif>
                @if($teacher)<img src="{{ $teacher->profile_photo_url }}" alt="" width="54" height="54">@else<i class="bi bi-book fs-2"></i>@endif
                <span><strong>{{ $teacher?->name ?? 'Class assignments' }}</strong><small>{{ $items->map->courseLabel()->unique()->join(' · ') }}</small></span>
                @if($unread)<span class="badge rounded-pill text-bg-danger" data-count aria-label="{{ count($unread) }} unread">{{ count($unread) }}</span>@endif
                <span class="ms-auto">{{ $items->count() }} {{ Str::plural('assignment', $items->count()) }}</span>
                <i class="bi bi-chevron-down"></i>
            </summary>
            <div class="study-list">
                @foreach($items as $work)
                    <article class="study-work" id="assignment-{{ $work->id }}">
                        @include('school.assignments.student-work', ['total' => $works->count()])
                    </article>
                @endforeach
            </div>
        </details>
    @endforeach
    </div>
    @endforeach
    @endfragment
    </div>
</div>
@endsection
