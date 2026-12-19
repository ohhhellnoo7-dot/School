@extends('school.layout')
@section('title', 'Results & Grades')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/monthly-results.css') }}?v={{ filemtime(public_path('css/monthly-results.css')) }}">
@endpush
@section('content')
<div class="mr-page" id="monthly-results">
    <header class="mr-hero">
        <img src="{{ asset('images/results-awards.png') }}" alt="">
        <nav aria-label="Breadcrumb">
            <a href="{{ route('dashboard') }}" aria-label="Dashboard"><i class="bi bi-house-door"></i></a>
            <i class="bi bi-chevron-right"></i>{{ $admin ? 'School workspace' : 'My Homeroom' }}
            <i class="bi bi-chevron-right"></i>Results &amp; Grades
        </nav>
        <div class="mr-intro">
            <span class="mr-medal"><i class="bi bi-award-fill"></i></span>
            <div><h1>Results &amp; Grades</h1>
            <p>View and manage students’ monthly scores, averages, ranks, and grades.</p></div>
        </div>
    </header>
    @if(!$room)
        <div class="mr-panel mr-empty">{{ $admin ? 'No classes available.' : 'You have no active homeroom assignment.' }}</div>
    @else
        @php
            $programRooms = $classes->where('program', $room->program);
            $graded = $results->whereNotNull('average')->count();
            $period = \Carbon\Carbon::parse($month.'-01')->format('F Y');
        @endphp
        <section class="mr-panel mr-summary" aria-label="Class summary">
            <div class="mr-room">
                <span class="mr-icon"><i class="bi bi-people-fill"></i></span>
                <div><h2>{{ $room->name }}{{ $room->section }} · {{ $period }}</h2>
                {{ collect([$room->program,$room->session])->filter()->join(' · ') }}</div>
            </div>
            <div class="mr-stats">
                @foreach([['people-fill',$results->count(),'Students'],['clipboard-check',$graded,'Graded'],['clock',$results->count()-$graded,'Pending']] as [$icon,$count,$label])
                    <div><i class="bi bi-{{ $icon }}"></i><span><b>{{ $count }}</b>{{ $label }}</span></div>
                @endforeach
            </div>
            <a class="mr-button" href="{{ route('modules.index', ['examinations','class'=>$room->id,'month'=>$month]) }}"><i class="bi bi-bar-chart-line-fill"></i>Class scores</a>
        </section>
        <form class="mr-panel mr-filters" method="get">
            <label>Program
                <span><i class="bi bi-mortarboard-fill"></i>
                <select class="form-select" aria-label="Homeroom programs" onchange="window.location.assign(this.value)">
                    @foreach($classes->unique('program') as $choice)
                        @php
                            $active = $choice->program === $room->program;
                        @endphp
                        <option value="{{ route('modules.index', ['grades','class'=>$active ? $room->id : $choice->id,'month'=>$month,'search'=>$search]) }}" @selected($active)>{{ $choice->program ?: 'Unspecified' }}</option>
                    @endforeach
                </select></span>
            </label>
            <label>Homeroom
                <span><i class="bi bi-people-fill"></i>
                <select name="class" class="form-select">
                    @foreach($programRooms as $class)
                        <option value="{{ $class->id }}" @selected($room->is($class))>{{ $class->name }}{{ $class->section }} · {{ $class->program }} {{ $class->session }}</option>
                    @endforeach
                </select></span>
            </label>
            <label>Month<span><i class="bi bi-calendar-event"></i>
                <input class="form-control" type="month" name="month" value="{{ $month }}" required></span>
            </label>
            <label>Student<span><i class="bi bi-person"></i>
                <input class="form-control" type="search" name="search" value="{{ $search }}" placeholder="Name or student ID"></span>
            </label>
            <button class="mr-button"><i class="bi bi-search"></i>Apply</button>
        </form>
        <section class="mr-panel mr-roster" aria-label="Monthly homeroom results">
        @if($students->isEmpty())
            <div class="mr-empty">{{ $search === '' ? 'No students enrolled in this homeroom.' : 'No matching students in this homeroom.' }}</div>
        @else
            <table>
                <thead><tr><th>#</th><th>Student</th><th>Monthly total</th><th>Average</th><th>Class rank</th><th>Grade</th></tr></thead>
                <tbody>
                @foreach($students as $student)
                    @php
                        $result = $results[$student->id];
                        $average = $result['average'];
                        $rank = $result['rank'];
                        $grade = $result['grade'];
                    @endphp
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <th scope="row"><div class="mr-person">
                            @include('school.partials.avatar', ['person'=>$student,'size'=>42])
                            <div>{{ $student->name }}<small>{{ $student->student_number }}</small></div>
                        </div></th>
                        <td data-label="Monthly total">
                            <div class="mr-score">
                                <i class="bi bi-clipboard-check-fill"></i>
                                <div>{{ $result['total'] ?? '–' }} / {{ $result['maximum'] }}
                                    <div class="mr-track"><span style="width:{{ min(100,max(0,(float)$average)) }}%"></span></div>
                                </div>
                                @if($average !== null)<small>{{ $average }}%</small>@endif
                            </div>
                        </td>
                        <td data-label="Average"><span class="mr-average">{{ $average === null ? 'Pending' : $average.'%' }}</span></td>
                        <td data-label="Class rank">
                            <div class="mr-rank" data-rank="{{ $rank }}">
                                @if($rank && $rank <= 3)<i class="bi bi-{{ $rank === 1 ? 'trophy-fill' : 'award-fill' }}"></i>@endif
                                <span>{{ $rank ? '#'.$rank : '–' }}@if($rank && $result['provisional'])<small>Provisional</small>@endif</span>
                            </div>
                        </td>
                        <td data-label="Grade"><span class="mr-grade {{ in_array($grade,['D','E','F']) ? 'mr-low' : '' }}">{{ $grade ?? '–' }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        </section>
    @endif
    @if($admin)
        <a class="mr-records" href="{{ route('modules.index',['grades','records'=>1]) }}"><i class="bi bi-list-ul"></i> Exam records</a>
    @endif
</div>
@endsection
