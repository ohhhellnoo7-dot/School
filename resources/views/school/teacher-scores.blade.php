@extends('school.layout')
@section('title', 'Examinations')
@section('content')
@if(!$room)
@include('school.exam-directory')
@else
@include('school.score-sheet')
@endif
@endsection
