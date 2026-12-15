@extends('school.layout')
@section('title', __('Assignments'))
@include('school.assignments.assets')
@section('content')
<div class="aw">
    <header class="aw-head">
        <span class="aw-icon"><i class="bi bi-journal-check"></i></span>
        <div><h1>Assignments</h1><p>Set requirements, deadlines and team sizes for your classes.</p></div>
        <button class="btn btn-primary ms-auto" id="aw-create" @disabled($subjects->isEmpty() && count(auth()->user()->teachingPrograms()) < 2)><i class="bi bi-plus-lg"></i> Create assignment</button>
    </header>
    @if($subjects->isEmpty())
        <p class="panel p-4">No teaching subjects are linked to your account. Ask your administrator to check your classes.</p>
    @endif
    @if($subjects->isNotEmpty() || count(auth()->user()->teachingPrograms()) > 1)
        @include('school.assignments.form')
    @endif
    <div class="aw-bar">
        <h2>Published <span class="badge text-bg-primary">{{ $works->total() }}</span></h2>
        <form class="d-flex gap-2" action="{{ route('modules.index', 'assignments') }}">
            <input class="form-control" type="search" name="search" value="{{ $search }}" placeholder="Search assignments or subjects" aria-label="Search assignments" maxlength="100">
            <button class="btn btn-outline-primary" aria-label="Search"><i class="bi bi-search"></i></button>
            @if($search !== '')<a class="btn btn-light" href="{{ route('modules.index', 'assignments') }}">Reset</a>@endif
        </form>
    </div>
    <div class="aw-grid">
        @forelse($works as $work)
            <article class="aw-card panel">
                @include('school.assignments.work')
                <details class="aw-teams" @if($work->submissions->isNotEmpty()) open @endif>
                    <summary class="fw-bold"><i class="bi bi-files"></i> Submitted files ({{ $work->submissions->count() }})</summary>
                    @forelse($work->submissions as $file)
                        <div class="aw-team mt-2">
                            <div>{{ $file->student->name }}<small>{{ $file->updated_at->format('M j, Y · g:i A') }}</small></div>
                            <a class="btn btn-sm btn-outline-primary" download href="{{ route('assignments.download', [$work->id, $file->id]) }}"><i class="bi bi-download"></i> Download {{ $file->filename ?? 'PDF' }}</a>
                        </div>
                    @empty
                        <small>No submissions yet.</small>
                    @endforelse
                </details>
                <footer class="aw-bar">
                    <a class="btn btn-outline-primary btn-sm" href="{{ route('modules.edit', ['assignments', $work]) }}"><i class="bi bi-pencil"></i> Edit</a>
                    <form method="post" action="{{ route('modules.destroy', ['assignments', $work]) }}" data-confirm="Delete this assignment and all its teams?">
                        @csrf @method('DELETE')
                        <button class="btn btn-outline-danger btn-sm">Delete</button>
                    </form>
                </footer>
            </article>
        @empty
            <p class="panel p-4">{{ $search ? 'No assignments match your search.' : 'No assignments yet. Create your first assignment to share it with your class.' }}</p>
        @endforelse
    </div>
    {{ $works->links() }}
</div>
@endsection
