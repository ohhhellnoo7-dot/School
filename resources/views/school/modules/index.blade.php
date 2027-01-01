@extends('school.layout')
@section('title', $meta['title'])
@if($module === 'grades')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/grades.css') }}?v={{ filemtime(public_path('css/grades.css')) }}">
    @endpush
@endif
@if($module === 'announcements')
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/announcement-directory.css') }}?v={{ filemtime(public_path('css/announcement-directory.css')) }}">
    @endpush
@endif
@section('content')
@if($module === 'examinations' && auth()->user()->role === 'administrator')
    <a class="btn btn-primary mb-3" href="{{ route('modules.index', ['examinations','scores'=>1]) }}">Class Scores &amp; subject maximums</a>
@endif
@php
    $canWrite = \App\Support\SchoolModules::canWrite(auth()->user(), $module);
    $columns = array_filter($meta['fields'], fn ($type) => $type !== 'password');
    if ($module === 'grades') unset($columns['examination_id']);
    $filters = isset($columns['status']) && is_array($columns['status']) ? $columns['status'] : (collect($columns)->first(fn ($type) => is_array($type)) ?? []);
    if ($module === 'fees') $filters = ['paid', 'pending', 'partially_paid', 'overdue'];
    $teacherAttendance = isset($attendanceSummary) && auth()->user()->role === 'teacher';
    $attendanceThemeClass = $teacherAttendance ? '' : 'windy-only';
@endphp
@if($module === 'announcements')<div class="announcement-page">@endif
@if(isset($attendanceSummary))
<div class="page-heading windy-original">
    <div><div class="eyebrow">SCHOOL WORKSPACE</div><h1>{{ $meta['title'] }}</h1><p>Track student attendance with clarity.</p></div>
    @if($canWrite)<a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>Add record</a>@endif
</div>
<section class="student-attendance-hero windy-only" aria-labelledby="student-attendance-heading">
    <div class="student-attendance-breadcrumb">{{ __('School workspace') }} <i class="bi bi-chevron-right" aria-hidden="true"></i> {{ __('Attendance') }}</div>
    <div class="student-attendance-heading">
        <i class="bi bi-calendar-check" aria-hidden="true"></i>
        <div><h1 id="student-attendance-heading">{{ __('Attendance') }}</h1><p>{{ __('Track student attendance with clarity and real-time updates.') }}</p></div>
    </div>
</section>
@include('school.partials.student-attendance-summary', ['summaryClass' => 'windy-only'])
@elseif($module === 'teachers')
<x-scholar-hero tag="section" class="page-heading school-hero teacher-hero" aria-labelledby="teacher-heading">
    <div>
        <div class="eyebrow">{{ __('School workspace') }}</div>
        <h1 id="teacher-heading">{{ $meta['title'] }}</h1>
        <p>{{ __('Meet the educators shaping tomorrow.') }}</p>
    </div>
    @if($canWrite)<a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>Add record</a>@endif
</x-scholar-hero>
<div class="teacher-summary" aria-label="Teacher overview">
@foreach(['total' => ['Total teachers', 'people-fill', 'School community'], 'male' => ['Male teachers', 'person-fill', 'Teaching team'], 'female' => ['Female teachers', 'person-hearts', 'Teaching team'], 'subjects' => ['Subjects taught', 'book-half', 'Across all programs']] as $key => [$label, $icon, $note])
<article class="teacher-stat teacher-stat-{{ $key }}">
    <span class="teacher-stat-icon"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i></span>
    <div><h2>{{ __($label) }}</h2><strong>{{ number_format($teacherSummary[$key]) }}</strong></div>
    <small>{{ __($note) }}</small>
    <svg class="teacher-stat-spark" viewBox="0 0 120 45" fill="none" aria-hidden="true"><path d="M2 38 Q16 14 28 26 T52 19 T76 16 T96 22 T118 25" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
</article>
@endforeach
</div>
@elseif($module === 'classes')
<x-scholar-hero tag="section" class="page-heading school-hero class-hero" aria-labelledby="class-heading">
    <div><div class="eyebrow">{{ __('School workspace') }}</div><h1 id="class-heading">{{ $meta['title'] }}</h1><p>{{ __('Organize classrooms and learning communities.') }}</p></div>
    @if($canWrite)<a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>Add record</a>@endif
</x-scholar-hero>
<div class="teacher-summary" aria-label="Class overview">
@foreach(['total' => ['Total classes', 'book-half', 'Unique grades and sections'], 'students' => ['Total students', 'people-fill', 'Enrolled in your classes'], 'teachers' => ['Class teachers', 'mortarboard-fill', 'Assigned classroom teachers'], 'occupied' => ['Classes with students', 'building', 'Program and session entries']] as $key => [$label, $icon, $note])
<article class="teacher-stat class-stat-{{ $key }}"><span class="teacher-stat-icon"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i></span><div><h2>{{ __($label) }}</h2><strong>{{ number_format($classSummary[$key]) }}</strong></div><small>{{ __($note) }}</small><svg class="teacher-stat-spark" viewBox="0 0 120 45" fill="none" aria-hidden="true"><path d="M2 38 Q16 14 28 26 T52 19 T76 16 T96 22 T118 25" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></article>
@endforeach
</div>
@elseif($module === 'subjects')
<x-scholar-hero tag="section" class="page-heading school-hero subject-hero" aria-labelledby="subject-heading">
    <div>
        <h1 id="subject-heading"><i class="bi bi-book me-2" aria-hidden="true"></i>{{ $meta['title'] }}</h1>
        <p>{{ __('Manage school subjects, codes, teachers, and assignments') }}</p>
    </div>
    <div class="subject-hero-actions">
        @if(auth()->user()->role === 'administrator')
            <a class="btn btn-outline-secondary" href="{{ route('khmer-curriculum.index') }}"><i class="bi bi-journal-bookmark me-1" aria-hidden="true"></i>{{ __('Khmer curriculum by grade and stream') }}</a>
        @endif
        @if($canWrite)
            <a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>{{ __('Add subject') }}</a>
        @endif
    </div>
</x-scholar-hero>
<div class="teacher-summary" aria-label="Subject overview">
@foreach(['total' => ['Total subjects', 'book-half'], 'assigned' => ['With assigned teachers', 'mortarboard-fill'], 'unassigned' => ['Without assigned teachers', 'person-dash'], 'classes' => ['Classes covered', 'building']] as $key => [$label, $icon])
<article class="teacher-stat subject-stat-{{ $key }}">
    <span class="teacher-stat-icon"><i class="bi bi-{{ $icon }}" aria-hidden="true"></i></span>
    <div><h2>{{ __($label) }}</h2><strong>{{ number_format($subjectSummary[$key]) }}</strong></div>
    @if(in_array($key, ['assigned', 'unassigned']) && $subjectSummary['total'])
        <span class="subject-stat-share">{{ number_format(100 * $subjectSummary[$key] / $subjectSummary['total'], 1) }}%</span>
    @endif
</article>
@endforeach
</div>
@elseif($module === 'parents')
    @include('school.modules._parent-overview')
@elseif($module === 'announcements')
<div class="announcement-heading">
    <div class="announcement-heading-copy">
        <div class="announcement-eyebrow">{{ __('School community') }}</div>
        <h1>{{ $meta['title'] }}</h1>
        <p>{{ __('Stay informed with the latest news, events, and updates from your school.') }}
            <span class="announcement-count">{{ trans_choice(':count announcement|:count announcements', $records->total(), ['count' => number_format($records->total())]) }}</span>
        </p>
    </div>
    @if($canWrite)
        <a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>{{ __('Add announcement') }}</a>
    @endif
</div>
@elseif($module === 'grades')
    @include('school.modules._grade-overview')
@else
<div class="page-heading"><div><div class="eyebrow">SCHOOL WORKSPACE</div><h1>{{ $meta['title'] }}</h1><p>{{ match ($module) {
 'teachers' => 'Meet the educators shaping tomorrow.',
 'classes' => 'Organize classrooms and learning communities.',
 'subjects' => 'Explore and manage academic subjects.',
 'attendance' => 'Track student attendance with clarity.',
 'examinations' => 'Organize assessments and examination schedules.',
 'fees' => 'Manage tuition, payments, and outstanding balances.',
 'assignments' => 'Organize lessons, activities, and coursework.',
 'schedules' => 'Keep every school day organized.',
 default => 'Browse and manage your school records.'
} }}</p></div>
@if($canWrite)<a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>Add record</a>@endif</div>
@endif
<section class="directory-panel {{ $module === 'parents' ? '' : 'panel' }} {{ $module === 'announcements' ? 'announcement-directory-panel' : '' }} {{ isset($attendanceSummary) ? 'student-attendance-panel' : '' }}" @if($module === 'parents') id="parent-directory" @elseif($module === 'subjects') id="subject-directory-panel" aria-live="polite" @endif>
@if(isset($attendanceSummary))
<div class="panel-header windy-original"><h2>{{ $meta['title'] }} <span class="badge text-bg-light">{{ $records->total() }}</span></h2></div>
<div class="panel-header student-attendance-toolbar windy-only">
    <h2><i class="bi bi-people-fill" aria-hidden="true"></i> {{ __('Attendance list') }} <span class="badge">{{ number_format($records->total()) }} {{ __('records') }}</span></h2>
    <div class="student-attendance-tools">
        <span class="student-attendance-date"><i class="bi bi-calendar3" aria-hidden="true"></i> {{ __('Summary') }} &middot; {{ $attendanceSummary['date']->format('M j, Y') }}</span>
        @if($canWrite)<a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>{{ __('Add record') }}</a>@endif
    </div>
</div>
@elseif($module === 'subjects')
<div class="panel-header">
    <h2>{{ __('Subjects') }} <span class="badge text-bg-light">{{ number_format($records->total()) }}</span></h2>
    <div class="subject-view-toggle" role="group" aria-label="{{ __('Subject display') }}">
        <button type="button" class="btn" data-subject-view="list" aria-pressed="true" aria-label="{{ __('List view') }}"><i class="bi bi-list-ul" aria-hidden="true"></i></button>
        <button type="button" class="btn" data-subject-view="grid" aria-pressed="false" aria-label="{{ __('Grid view') }}"><i class="bi bi-grid" aria-hidden="true"></i></button>
    </div>
</div>
@elseif($module === 'grades')
<div class="panel-header">
    <h2><i class="bi bi-bar-chart-line-fill"></i>{{ __('Results & Grades') }} <span><i class="bi bi-stack"></i> {{ number_format($records->total()) }} {{ __('Records') }}</span></h2>
    @if($canWrite)
        <a href="{{ route('modules.create', $module) }}" class="btn btn-primary"><i class="bi bi-plus-lg"></i> {{ __('Add record') }}</a>
        <a href="{{ route('modules.index', 'examinations') }}" class="btn btn-light"><i class="bi bi-bar-chart-line-fill"></i> {{ __('Class scores') }}</a>
    @endif
</div>
@elseif($module !== 'announcements')
<div class="panel-header"><h2>@if($module === 'parents')<i class="bi bi-people-fill" aria-hidden="true"></i> {{ __('Parents & guardians') }}@else{{ $meta['title'] }}@endif <span class="badge text-bg-light">{{ $module === 'classes' ? $uniqueClassCount : number_format($records->total()) }}</span></h2>@if($module === 'classes')<span class="small text-secondary">{{ $records->total() }} program / session entries · Classes counted by grade and section</span>@endif</div>
@endif
<form class="{{ match ($module) { 'parents' => 'parent-filter-toolbar', 'announcements' => 'announcement-filters', default => 'filter-grid d-flex flex-wrap gap-2 px-4 pb-3' } }}" method="get" @if($module === 'grades') id="grade-filters" data-live-filters aria-label="Filter results and grades" @elseif($module === 'subjects') id="subject-filters" aria-label="Filter subjects" @elseif($module === 'parents') id="parent-filters" aria-label="{{ __('Filter parents and guardians') }}" @elseif($module === 'announcements') aria-label="{{ __('Filter announcements') }}" @elseif(isset($attendanceClasses)) id="attendance-filters" @endif>
    @if($module === 'grades')
        @include('school.modules._grade-filters')
    @else
    @if($module === 'examinations' && auth()->user()->role === 'administrator')
        <input type="hidden" name="records" value="1">
    @endif
    @if($module === 'parents')
        <div class="parent-filter-search">
            <label for="search" class="form-label"><i class="bi bi-people" aria-hidden="true"></i>{{ __('Search') }}</label>
            <div class="input-group">
                <button class="btn btn-outline-secondary" type="submit" aria-label="{{ __('Search') }}"><i class="bi bi-search" aria-hidden="true"></i></button>
                <input id="search" class="form-control" type="search" name="search" value="{{ request('search') }}" placeholder="{{ __('Name, profile number, or email') }}">
            </div>
        </div>
        <div class="parent-filter-date">
            <label for="parent-attendance-date" class="form-label"><i class="bi bi-calendar3" aria-hidden="true"></i>{{ __('Attendance date') }}</label>
            <input id="parent-attendance-date" class="form-control" type="date" name="date" value="{{ $parentAttendanceDate->toDateString() }}">
        </div>
        <a class="parent-filter-reset" href="{{ route('modules.index', $module) }}"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> {{ __('Reset') }}</a>
        <div><label for="parent-program" class="form-label"><i class="bi bi-people-fill" aria-hidden="true"></i>{{ __('Program') }}</label><select id="parent-program" name="program" class="form-select"><option value="">{{ __('All programs') }}</option>@foreach($parentSummary['programs']->keys() as $program)<option value="{{ $program }}" @selected(request('program') === $program)>{{ __($program === 'Japan' ? 'Japanese' : $program) }}</option>@endforeach</select></div>
        <div><label for="parent-session" class="form-label"><i class="bi bi-clock" aria-hidden="true"></i>{{ __('Session') }}</label><select id="parent-session" name="session" class="form-select"><option value="">{{ __('All sessions') }}</option>@foreach(['Morning', 'Afternoon', 'Evening'] as $session)<option value="{{ $session }}" @selected(request('session') === $session)>{{ $session }}</option>@endforeach</select></div>
        <div><label for="parent-grade" class="form-label"><i class="bi bi-layers" aria-hidden="true"></i>Grade / class</label><select id="parent-grade" name="grade" class="form-select"><option value="">All grades / classes</option>@foreach($parentGrades as $grade)<option value="{{ $grade->name.'::'.$grade->section }}" data-program="{{ $grade->program }}" data-session="{{ $grade->session }}" @selected(request('grade') === $grade->name.'::'.$grade->section)>{{ $grade->name }}{{ $grade->section }}</option>@endforeach</select></div>
    @endif
    @if($module === 'teachers')<div><label for="program" class="form-label">{{ __('Program') }}</label><select class="form-select" id="program" name="program"><option value="">{{ __('All programs') }}</option>@foreach(['Khmer', 'English', 'Chinese'] as $program)<option value="{{ $program }}" @selected(request('program') === $program)>{{ $program }}</option>@endforeach</select></div>@endif
    @if($module === 'subjects')<div><label for="subject-program" class="form-label">{{ __('Program') }}</label><select class="form-select" id="subject-program" name="program"><option value="">{{ __('All programs') }}</option>@foreach($subjectFilterPrograms as $program)<option value="{{ $program }}" @selected(request('program') === $program)>{{ $program === 'Japan' ? 'Japanese' : $program }}</option>@endforeach</select></div>@endif
    @if($module === 'teachers')
        <div><label for="teacher-session" class="form-label">{{ __('Session') }}</label><select class="form-select" id="teacher-session" name="session"><option value="">{{ __('All sessions') }}</option>@foreach(['Morning', 'Afternoon', 'Evening'] as $session)<option value="{{ $session }}" @selected(request('session') === $session)>{{ $session }}</option>@endforeach</select></div>
        <div><label for="teacher-class" class="form-label">{{ __('Class') }}</label><select class="form-select" id="teacher-class" name="class"><option value="">{{ __('All classes') }}</option>@foreach($teacherFilterClasses as $class)<option value="{{ $class->id }}" data-program="{{ $class->program }}" data-session="{{ $class->session }}" @selected(request('class') == $class->id)>{{ $class->label }}</option>@endforeach</select></div>
    @endif
    @unless($module === 'parents')
        <div class="directory-search-field"><label for="search" class="form-label">{{ __('Search') }}</label>@if($module === 'subjects')<div class="input-group"><input class="form-control" id="search" type="search" name="search" value="{{ request('search') }}" placeholder="Search subjects, code, or teacher..."><button class="btn btn-primary" type="submit" aria-label="{{ __('Search subjects') }}"><i class="bi bi-search" aria-hidden="true"></i> {{ __('Search') }}</button></div>@elseif($module === 'announcements')<div class="announcement-search-wrap"><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" id="search" type="search" name="search" value="{{ request('search') }}" placeholder="{{ __('Search records') }}"></div>@else<input class="form-control" id="search" type="search" name="search" value="{{ request('search') }}" placeholder="{{ $module === 'teachers' ? 'Search name prefix or email' : 'Search records' }}">@endif</div>
    @endunless
    @if($module === 'parents')<div><label for="parent-gender" class="form-label"><i class="bi bi-people-fill" aria-hidden="true"></i>{{ __('Gender') }}</label><select id="parent-gender" name="gender" class="form-select"><option value="">All genders</option>@foreach(['male' => 'Male', 'female' => 'Female', 'unspecified' => 'Other / not provided'] as $key => $label)<option value="{{ $key }}" @selected(request('gender') === $key)>{{ $label }}</option>@endforeach</select></div>@endif
    @if($module === 'classes')<div><label for="class-session" class="form-label">{{ __('Session') }}</label><select id="class-session" name="session" class="form-select"><option value="">{{ __('All sessions') }}</option>@foreach(['Morning', 'Afternoon', 'Evening'] as $session)<option value="{{ $session }}" @selected(request('session') === $session)>{{ $session }}</option>@endforeach</select></div>@endif
    @if($filters && !isset($attendanceClasses))<div><label for="filter" class="form-label">@if($module === 'parents')<i class="bi bi-funnel" aria-hidden="true"></i>@endif{{ $module === 'classes' ? __('Program') : __('Filter') }}</label><select class="form-select" id="filter" name="filter"><option value="">{{ $module === 'classes' ? 'All programs' : 'All' }}</option>@foreach($filters as $filter)<option value="{{ $filter }}" @selected(request('filter') === $filter)>{{ \Illuminate\Support\Str::headline($filter) }}</option>@endforeach</select></div>@endif
    @if($module === 'subjects')<div><label for="subject-class" class="form-label">{{ __('School class') }}</label><select id="subject-class" class="form-select" name="class"><option value="">{{ __('All grades / classes') }}</option>@foreach($subjectClassOptions as $id => $label)<option value="{{ $id }}" @selected(request('class') == $id)>{{ $label }}</option>@endforeach</select></div>@endif
    @if($module === 'subjects')<div><label for="subject-filter" class="form-label">{{ __('Subject') }}</label><select id="subject-filter" class="form-select" name="subject"><option value="">{{ __('All subjects') }}</option>@foreach($subjectFilterOptions as $id => $label)<option value="{{ $id }}" @selected(request('subject') == $id)>{{ $label }}</option>@endforeach</select></div>@endif
    @if(in_array($module, ['classes', 'subjects']))<div><label for="teacher" class="form-label">{{ __('Teacher') }}</label><select class="form-select" id="teacher" name="teacher"><option value="">All teachers</option>@foreach($options['teacher'] as $id => $name)<option value="{{ $id }}" @selected(request('teacher') == $id)>{{ $name }}</option>@endforeach</select></div>@endif
    @if($module === 'attendance' && !isset($attendanceClasses))<div><label class="form-label" for="date">Date</label><input class="form-control" type="date" name="date" id="date" value="{{ request('date') }}"></div>@endif
    @if(isset($attendanceClasses))
    <div class="{{ $attendanceThemeClass }}"><label for="attendance-class" class="form-label">{{ __('Class') }}</label><select class="form-select" id="attendance-class" name="class"><option value="">{{ __('All classes') }}</option>@foreach($attendanceClasses->when(request('session'), fn ($classes, $session) => $classes->where('session', $session)) as $class)<option value="{{ $class->id }}" data-session="{{ $class->session }}" @selected(request('class') == $class->id)>{{ $class->label }}</option>@endforeach</select></div>
    <div class="{{ $attendanceThemeClass }}"><label for="attendance-session" class="form-label">{{ __('Session') }}</label><select class="form-select" id="attendance-session" name="session"><option value="">{{ __('All sessions') }}</option>@foreach($attendanceClasses->pluck('session')->filter()->unique() as $session)<option value="{{ $session }}" @selected(request('session') === $session)>{{ __($session) }}</option>@endforeach</select></div>
    <div><label for="filter" class="form-label">@if($module === 'parents')<i class="bi bi-funnel" aria-hidden="true"></i>@endif{{ __('Status') }}</label><select class="form-select" id="filter" name="filter"><option value="">{{ __('All statuses') }}</option>@foreach($filters as $filter)<option value="{{ $filter }}" @selected(request('filter') === $filter)>{{ __(ucfirst($filter)) }}</option>@endforeach</select></div>
    @endif
    @if(isset($attendanceClasses))
    <details class="student-attendance-extra student-attendance-extra--windy" open>
        <summary class="btn btn-light"><i class="bi bi-funnel" aria-hidden="true"></i> {{ __('More filters') }}</summary>
        <div class="student-attendance-extra-fields">
            <div><label class="form-label" for="date">{{ __('Date') }}</label><input class="form-control" type="date" name="date" id="date" value="{{ request('date') }}"></div>
    @endif
    <div class="{{ $module === 'subjects' ? 'subject-filter-sort' : '' }}"><label for="sort" class="form-label">@if($module === 'parents')<i class="bi bi-arrow-down-up" aria-hidden="true"></i>@endif{{ __('Sort by') }}</label><select class="form-select" name="sort" id="sort">@foreach(['id' => 'number'] + $columns as $field => $type)<option value="{{ $field }}" @selected(request('sort', 'id') === $field)>{{ \Illuminate\Support\Str::headline(str_replace('_id', '', $field)) }}</option>@endforeach</select></div>
    <div class="{{ $module === 'subjects' ? 'subject-filter-direction' : '' }}"><label for="direction" class="form-label">@if($module === 'parents')<i class="bi bi-list-ul" aria-hidden="true"></i>@endif{{ __('Order') }}</label><select class="form-select" id="direction" name="direction"><option value="desc" @selected(request('direction', 'desc') === 'desc')>{{ __('Descending') }}</option><option value="asc" @selected(request('direction') === 'asc')>{{ __('Ascending') }}</option></select></div>
    @if(isset($attendanceClasses))
        </div>
    </details>
    @endif
    @unless($module === 'parents')
        <div class="d-flex align-items-end gap-2 {{ $module === 'subjects' ? 'subject-filter-actions' : '' }}">@unless($teacherAttendance || $module === 'subjects')<button class="btn btn-outline-secondary {{ isset($attendanceClasses) ? 'windy-original' : '' }}">{{ $module === 'teachers' ? 'Filter' : 'Apply' }}</button>@endunless<a class="btn btn-light" href="{{ route('modules.index', $module === 'examinations' && auth()->user()->role === 'administrator' ? [$module,'records'=>1] : $module) }}">@if(isset($attendanceClasses))<i class="bi bi-arrow-clockwise me-1 {{ $attendanceThemeClass }}" aria-hidden="true"></i>@endif{{ __('Reset') }}</a></div>
    @endunless
    @endif
</form>
@if($module === 'parents')
    @include('school.modules._parent-cards')
@else
<div class="table-responsive"><table class="table table-hover"><thead><tr>
@if($module === 'grades')<th><input type="checkbox" data-grade-all aria-label="Select all records on this page"></th>@endif
@if($recordIsPerson = $module === 'teachers')<th>{{ __('Profile') }}</th>@endif
<th>@if($module === 'announcements')<i class="bi bi-hash" aria-hidden="true"></i>@else{{ __('ID') }}@endif</th>
@if($module === 'announcements')
    <th><i class="bi bi-file-earmark-text" aria-hidden="true"></i> {{ __('Title') }}</th>
    <th><i class="bi bi-list-task" aria-hidden="true"></i> {{ __('Body') }}</th>
    <th><i class="bi bi-people-fill" aria-hidden="true"></i> {{ __('Audience') }}</th>
    <th><i class="bi bi-calendar3" aria-hidden="true"></i> {{ __('Published at') }}</th>
@else
@foreach($columns as $field => $type)
<th>{{ \Illuminate\Support\Str::headline(str_replace('_id', '', $field)) }}</th>
@if($module === 'attendance' && $field === 'student_id')<th>{{ __('Gender') }}</th>@endif
@endforeach
@endif
@if(isset($attendanceClasses))<th class="{{ $attendanceThemeClass }}">{{ __('Class') }} / {{ __('Session') }}</th>@endif
@if($module === 'subjects')<th>{{ __('Assignment') }}</th>@endif
@if($module === 'classes')<th>{{ __('Students') }}</th>@endif
@if($module === 'teachers')<th>{{ __('Subjects') }}</th>@endif
@if($module === 'fees')<th>Balance &middot; USD</th><th>Payment status</th>@endif
@if($module === 'grades')
    <th>Class / Session</th>
    <th>Exam rank</th><th>Percentage<br>{{ __('Grade') }}</th>
@endif
<th>{{ __('Actions') }}</th></tr></thead><tbody>
@forelse($records as $record)
@php
    $subjectTeachers = $module === 'subjects'
        ? collect([$record->teacher])->merge($record->schedules->pluck('teacher'))->filter()->unique('id')->values()
        : collect();
    $gender = $module === 'attendance' ? $record->student?->gender : null;
@endphp
<tr>
@if($module === 'grades')<td><input type="checkbox" data-grade-row aria-label="Select record {{ $record->id }}"></td>@endif
@if($recordIsPerson)<td>@include('school.partials.avatar', ['person' => $record])</td>@endif<td>{{ $record->id }}</td>
@foreach($columns as $field => $type)<td class="field-{{ $field }}" style="min-width:100px;max-width:350px">@if($module === 'announcements' && $field === 'title')
    <span class="announcement-row-title"><span class="announcement-row-dot" aria-hidden="true"></span>{{ $record->$field }}</span>
@elseif($module === 'announcements' && $field === 'audience')
    @php
    [$audienceLabel, $audienceIcon] = match ($record->$field) {
        'student' => [__('Student'), 'mortarboard-fill'],
        'parent' => [__('Parent'), 'people-fill'],
        'teacher' => [__('Teacher'), 'person-workspace'],
        default => [__('All'), 'people-fill'],
    };
    @endphp
    <span class="announcement-audience announcement-audience-{{ $record->$field }}"><i class="bi bi-{{ $audienceIcon }}" aria-hidden="true"></i>{{ $audienceLabel }}</span>
@elseif($module === 'announcements' && $field === 'published_at' && $record->$field instanceof \DateTimeInterface)
    <span class="announcement-published-date"><i class="bi bi-calendar3" aria-hidden="true"></i>{{ $record->$field->format('M d, Y') }}</span>
@elseif($module === 'grades')
    @include('school.modules._grade-value')
@elseif($module === 'subjects' && $field === 'teacher_id')
    @if($subjectTeachers->isNotEmpty())
        <div class="subject-teacher-list">
            @foreach($subjectTeachers as $subjectTeacher)
                <a class="subject-teacher-link" href="{{ route('modules.show', ['teachers', $subjectTeacher->id]) }}" aria-label="{{ __('View teacher profile: :name', ['name' => $subjectTeacher->name]) }}">
                    @include('school.partials.avatar', ['person' => $subjectTeacher, 'teacherIcon' => true, 'size' => 28, 'avatarClass' => 'subject-teacher-avatar'])
                    <span>{{ $subjectTeacher->name }}</span>
                </a>
            @endforeach
        </div>
    @else
        <span class="text-secondary">{{ __('Unassigned') }}</span>
    @endif
@elseif($module === 'classes' && $field === 'name')<a href="{{ route('classes.timetable', $record->id) }}">{{ $record->name }}</a>@elseif($module === 'teachers' && $field === 'name')<a href="{{ route('teachers.schedule', $record) }}">{{ $record->name }}</a>@else @include('school.modules.value') @endif</td>
@if($module === 'attendance' && $field === 'student_id')
<td class="text-nowrap">
    @if(in_array($gender, ['male', 'female'], true))
        <span class="attendance-gender attendance-gender--{{ $gender }}">
            <i class="bi bi-gender-{{ $gender }}" aria-hidden="true"></i>
            <span class="visually-hidden">{{ __(ucfirst($gender)) }}</span>
        </span>
    @else
        {{ $gender ? __(ucfirst($gender)) : __('Not provided') }}
    @endif
</td>
@endif
@endforeach
@if($module === 'subjects')<td><span class="status-badge {{ $subjectTeachers->isNotEmpty() ? 'active' : 'pending' }}"><i class="bi bi-{{ $subjectTeachers->isNotEmpty() ? 'check-circle-fill' : 'clock' }} me-1" aria-hidden="true"></i>{{ $subjectTeachers->isNotEmpty() ? __('Assigned') : __('Unassigned') }}</span></td>@endif
@if($module === 'classes')<td>{{ $record->students_count }} / {{ $record->capacity }} @if($record->capacity > 0)<meter class="class-capacity" min="0" max="{{ $record->capacity }}" value="{{ $record->students_count }}" aria-label="{{ $record->students_count }} students; capacity {{ $record->capacity }}"></meter>@endif</td>@endif
@if($module === 'teachers')<td>{{ $record->subjects->pluck('name')->unique()->join(', ') ?: 'Not assigned' }}</td>@endif
@if($module === 'fees')<td>${{ number_format($record->balance, 2) }}</td><td>@include('school.partials.status', ['status' => $record->payment_status])</td>@endif
@if(isset($attendanceClasses))
<td class="{{ $attendanceThemeClass }}">
    @foreach($record->student->studyClasses as $class)
        <div>{{ $class->name }} {{ $class->section }} <span class="text-secondary">&middot; {{ __($class->session ?: 'Not specified') }}</span></div>
    @endforeach
</td>
@endif
@if($module === 'grades')
    @php($resultRoom = $gradeFilters['rooms']->get($record->result_room))
    <td>
        <div class="grade-detail">
            <i class="bi bi-people-fill" aria-hidden="true"></i>
            <div><strong>{{ $resultRoom?->grade_section ?? '–' }}</strong>
                <small>{{ collect([$resultRoom?->program, $resultRoom?->session])->filter()->join(' · ') }}</small>
            </div>
        </div>
    </td>
    <td><span @class(['grade-pill', 'top-rank' => in_array($record->exam_rank, [1, 2, 3])])><i class="bi bi-award-fill" aria-hidden="true"></i> No. {{ $record->exam_rank }}</span></td>
    <td><strong class="me-2">{{ round($record->percentage, 1) }}%</strong>
        @include('school.partials.status', ['status' => $record->letter_grade, 'prefix' => 'grade-'])</td>
@endif
<td>@include('school.modules._record-actions')</td></tr>
@empty<tr><td colspan="{{ ($recordIsPerson ? 1 : 0) + count($columns) + ($module === 'grades' ? 6 : 5) }}"><div class="empty-state">No records found. Try another filter.</div></td></tr>@endforelse
</tbody></table></div>
@endif
<div class="p-3">
@if($module === 'grades' && auth()->user()->role === 'administrator')
    <a class="grade-monthly-link" href="{{ route('modules.index',['grades','month'=>today(config('classrooms.timezone'))->format('Y-m')]) }}">Monthly results</a>
@endif
{{ $records->links() }}</div></section>
@if($module === 'announcements')</div>@endif
@endsection

@if($module === 'subjects')
@push('scripts')
<script>
    document.addEventListener('change', (event) => {
        const subjectFilters = event.target.closest('#subject-filters');
        if (!subjectFilters) return;
        if (!event.target.matches('select')) return;
        if (event.target.name === 'program') {
            subjectFilters.elements.namedItem('class').value = '';
            subjectFilters.elements.namedItem('subject').value = '';
        }
        subjectFilters.requestSubmit();
    });
    document.addEventListener('submit', async (event) => {
        const form = event.target.closest('#subject-filters');
        if (!form) return;
        event.preventDefault();
        const panel = document.getElementById('subject-directory-panel');
        const params = new URLSearchParams(new FormData(form));
        params.delete('page');
        const destination = new URL(form.action, window.location.href);
        destination.search = params.toString();
        const url = destination.toString();
        panel?.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } });
            if (!response.ok) throw new Error('Could not load subjects');
            const html = await response.text();
            const nextDocument = new DOMParser().parseFromString(html, 'text/html');
            const nextPanel = nextDocument.getElementById('subject-directory-panel');
            if (!nextPanel || !panel) throw new Error('Subject results were unavailable');
            panel.replaceWith(nextPanel);
            history.replaceState({}, '', url);
        } catch (error) {
            form.submit();
        }
    });
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-subject-view]');
        if (!button) return;
        const panel = button.closest('.directory-panel');
        panel.dataset.subjectLayout = button.dataset.subjectView;
        panel.querySelectorAll('[data-subject-view]').forEach((option) => option.setAttribute('aria-pressed', option === button));
    });
</script>
@endpush
@endif

@if(isset($attendanceClasses))
@push('scripts')
<script>
    const attendanceFilters = document.getElementById('attendance-filters');
    const themeRoot = document.documentElement;
    const windyExtraFilters = attendanceFilters.querySelector('.student-attendance-extra--windy');
    if (windyExtraFilters) {
        const syncExtraFilters = () => {
            windyExtraFilters.open = themeRoot.dataset.theme !== 'windy-breeze'
                || Boolean(attendanceFilters.elements.date.value)
                || attendanceFilters.elements.sort.value !== 'id'
                || attendanceFilters.elements.direction.value === 'asc';
        };
        syncExtraFilters();
        new MutationObserver(syncExtraFilters).observe(themeRoot, { attributes: true, attributeFilter: ['data-theme'] });
    }
    attendanceFilters.addEventListener('change', (event) => {
        if (!@json($teacherAttendance) && themeRoot.dataset.theme !== 'windy-breeze') return;
        const classFilter = attendanceFilters.elements.namedItem('class');
        if (event.target.name === 'session' && event.target.value && classFilter.value
            && classFilter.selectedOptions[0]?.dataset.session !== event.target.value) {
            classFilter.value = '';
        }
        if (event.target.matches('select, input[type="date"]')) {
            attendanceFilters.requestSubmit();
        }
    });
    attendanceFilters.elements.search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            attendanceFilters.requestSubmit();
        }
    });
</script>
@endpush
@endif
@if($module === 'teachers')
@push('scripts')
<script src="{{ asset('js/teacher-filters.js') }}?v={{ filemtime(public_path('js/teacher-filters.js')) }}"></script>
@endpush
@endif
@if($module === 'parents')
@push('scripts')
<script src="{{ asset('js/parent-filters.js') }}?v={{ filemtime(public_path('js/parent-filters.js')) }}"></script>
@endpush
@endif
@if($module === 'classes')
@push('scripts')
<script src="{{ asset('js/class-filters.js') }}?v={{ filemtime(public_path('js/class-filters.js')) }}"></script>
@endpush
@endif
