@extends('school.layout')
@section('title', __('Class announcement'))

@section('content')
    <div class="page-heading">
        <h1>{{ __('Class announcement') }}</h1>
        <a class="btn btn-outline-secondary" href="{{ route('dashboard') }}">{{ __('Back to dashboard') }}</a>
    </div>

    <section class="panel">
        <div class="panel-body">
            @isset($selectedClass)
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <h2 class="h5 mb-0">{{ $selectedClass->label }}</h2>
                    <a href="{{ route('class-announcements.create') }}">{{ __('Change class') }}</a>
                </div>
                <form method="post" action="{{ route('class-announcements.store', $selectedClass) }}">
                    @csrf
                    <label for="announcement-body" class="form-label">{{ __('Message for students in this class') }}</label>
                    <textarea id="announcement-body" name="body" class="form-control @error('body') is-invalid @enderror" rows="6" maxlength="5000" required @error('body') aria-invalid="true" aria-describedby="announcement-error" @enderror>{{ old('body') }}</textarea>
                    @error('body')<div class="invalid-feedback" id="announcement-error">{{ $message }}</div>@enderror
                    <button class="btn btn-primary mt-3" type="submit">{{ __('Post announcement') }}</button>
                </form>
            @else
                <h2 class="h5">{{ __('Choose a class') }}</h2>
                <div class="d-flex flex-wrap gap-2">
                    @forelse($classes as $class)
                        <a class="btn btn-outline-primary" href="{{ route('class-announcements.create', $class) }}">{{ $class->label }}</a>
                    @empty
                        <p class="mb-0">{{ __('You have no assigned classes yet.') }}</p>
                    @endforelse
                </div>
            @endisset
        </div>
    </section>
@endsection
