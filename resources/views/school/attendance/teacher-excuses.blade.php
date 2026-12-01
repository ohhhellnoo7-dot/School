@extends('school.layout')
@section('title', $isAdmin ? __('Teacher excuse requests') : __('My excuse requests'))
@if($isAdmin && session()->has('teacherExcuseReview'))
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/teacher-excuse-review.css') }}?v={{ filemtime(public_path('css/teacher-excuse-review.css')) }}">
    @endpush
@endif
@section('content')
<div class="page-heading">
    <h1>{{ $isAdmin ? __('Teacher excuse requests') : __('My excuse requests') }}</h1>
    <a class="btn btn-outline-secondary" href="{{ $isAdmin ? route('modules.index', 'teachers').'#teacher-attendance' : route('dashboard') }}">{{ $isAdmin ? __('Back to teachers') : __('Back to dashboard') }}</a>
</div>
@error('status')<p class="alert alert-danger" role="alert">{{ $message }}</p>@enderror
@error('starts_on', 'teacherExcuse')<p class="alert alert-danger" role="alert">{{ $message }}</p>@enderror
<div @unless($isAdmin) data-excuse-live-table @endunless>
    @include('school.attendance.teacher-excuse-table')
</div>
@if($isAdmin && ($review = session('teacherExcuseReview')))
    @include('school.attendance.teacher-excuse-review-completion', ['review' => $review])
@endif
@endsection
