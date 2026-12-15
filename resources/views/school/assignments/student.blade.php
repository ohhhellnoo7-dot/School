@extends('school.layout')
@section('title', __('Assignments'))
@include('school.assignments.assets')
@section('content')
<div class="aw" data-read-url="{{ route('assignments.read') }}">
    <header class="aw-head">
        <span class="aw-icon"><i class="bi bi-journal-check"></i></span>
        <div><h1>Assignments</h1><p>Open a teacher’s profile to read requirements and join a team.</p></div>
    </header>
    @forelse($profiles as $items)
        @php
            $subject = $items->first()->subject;
            $teacher = $items->first()->author ?? $subject->teacher ?? $subject->schoolClass->teacher;
            $unread = $items->filter(fn ($item) => !$item->participants->firstWhere('student_id', $student?->id)?->read_at)->modelKeys();
        @endphp
        <details class="aw-profile panel" data-unread="{{ json_encode($unread) }}" @if($items->contains('id', session('joined') ?? old('assignment_id'))) open @endif>
            <summary>
                @if($teacher)<img src="{{ $teacher->profile_photo_url }}" alt="" width="54" height="54">@else<i class="bi bi-book fs-2"></i>@endif
                <span><strong>{{ $teacher?->name ?? 'Class assignments' }}</strong><small>{{ $items->pluck('subject.name')->unique()->join(' · ') }}</small></span>
                @if($unread)<span class="badge rounded-pill text-bg-danger" data-count aria-label="{{ count($unread) }} unread">{{ count($unread) }}</span>@endif
                <span class="ms-auto">{{ $items->count() }} {{ Str::plural('assignment', $items->count()) }}</span>
                <i class="bi bi-chevron-down"></i>
            </summary>
            <div class="aw-grid">
                @foreach($items as $work)
                    <article class="aw-card panel" id="assignment-{{ $work->id }}">
                        @include('school.assignments.work')
                    </article>
                @endforeach
            </div>
        </details>
    @empty
        <p class="panel p-4">No assignments have been posted for your classes yet.</p>
    @endforelse
</div>
@endsection
