@extends('school.layout')
@section('title', 'ScoreExamination')
@section('content')
@if(!$room)
@include('school.exam-directory')
@else
@include('school.score-sheet')
@endif
@endsection
