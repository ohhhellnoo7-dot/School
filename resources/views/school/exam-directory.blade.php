@push('styles')
<link rel="stylesheet" href="{{ asset('css/exam-directory.css') }}?v={{ filemtime(public_path('css/exam-directory.css')) }}">
@if(isset($profiles))
<link rel="stylesheet" href="{{ asset('css/sample-scores.css') }}?v={{ filemtime(public_path('css/sample-scores.css')) }}">
@endif
@endpush
@push('scripts')
<script src="{{ asset('js/exam-directory.js') }}?v={{ filemtime(public_path('js/exam-directory.js')) }}"></script>
@endpush
@section('exam-notifications')
<a href="{{ route('modules.index','announcements') }}" class="ex-bell" aria-label="Announcements this week ({{ $recentNotices }})" title="Announcements this week ({{ $recentNotices }})">
    <i class="bi bi-bell"></i>@if($recentNotices)<span></span>@endif
</a>
@endsection
@section('exam-sidebar-art')
<svg class="exam-landscape" aria-hidden="true" viewBox="0 0 265 204" preserveAspectRatio="xMidYMax slice">
    <defs>
        <linearGradient id="ex-sky" x2="0" y2="1">
            <stop stop-color="var(--sb-sky)" stop-opacity="0"/><stop offset=".63" stop-color="var(--sb-sky)"/>
            <stop offset="1" stop-color="var(--surface)"/>
        </linearGradient>
    </defs>
    <path fill="url(#ex-sky)" d="M0 0h265v204H0z"/>
    <g transform="translate(-207,50)">
        <path stroke="#d5eaff" stroke-width="2" d="M340 25v-44"/>
        <path fill="#194bb2" d="M341-19q17-4 33 2V3q-16-6-33-2z"/>
        <path stroke="#f12941" stroke-width="10" d="M341-9q17-4 33 2"/>
        <path fill="white" d="M351-7v-3l3-3 2 2 2-5 2 5 2-2 3 4v3z"/>
        <use href="#sb-campus"/>
        <use href="#sb-tree" transform="translate(233,107) scale(1.18)"/>
        <use href="#sb-tree" transform="translate(458,110) scale(.92)"/>
    </g>
    <path fill="#85bd47" d="M0 172h265v32H0z"/>
    <path fill="#d9edff" d="M92 168h82q-40 11 54 36H61q112-20 31-36"/>
    <path fill="#489fef" opacity=".5" d="M105 170h59q-42 16 22 34H86q91-18 19-34"/>
</svg>
@endsection
@php
    $admin = isset($profiles);
    $programs = $classes->pluck('program')->filter()->unique()->sort();
    $gradeLevels = $classes->map(fn($item) => \App\Services\KhmerScoreScale::grade($item))->filter()->unique()->sort();
    $sessions = $classes->pluck('session')->filter()->unique();
    $modes = $admin ? [] : ['cards'=>['mortarboard','My Classes']];
    $modes += ['list'=>['grid','All Classes'], 'settings'=>['gear','Exam Setup'], 'summary'=>['bar-chart-line','Score Summary']];
    $initial = $admin ? (request()->has('profile') || request()->boolean('setup') || $errors->any() ? 'settings' : 'list') : 'cards';
@endphp
<section id="exam-directory" data-mode="{{ $initial }}" data-admin="{{ (int)$admin }}">
    @include('school.exam-illustrations')
    <header class="ex-hero">
        @include('school.score-campus')
        <span><i class="bi bi-clipboard2-check"></i></span>
        <div><h1>Examinations</h1><p>{{ $admin ? 'Class Scores · Choose a class to review results and enter scores.' : 'Choose a class to review results and enter scores.' }}</p></div>
    </header>
    <div class="ex-toolbar">
        <div class="ex-modes" role="group" aria-label="Examination views">
            @foreach($modes as $mode=>[$icon,$title])
                <button type="button" data-mode-button="{{ $mode }}" aria-pressed="{{ $mode === $initial ? 'true' : 'false' }}">
                    <i class="bi bi-{{ $icon }}"></i>{{ $title }}
                    @if($loop->first)<span id="ex-count">{{ $classes->count() }}</span>@endif
                </button>
            @endforeach
            @if($admin)
                <a href="{{ route('modules.index', ['examinations', 'records'=>1]) }}" class="text-decoration-none">
                    <i class="bi bi-journal-text"></i>Exam Records
                </a>
                <button type="button" id="ex-fill" aria-haspopup="dialog"><i class="bi bi-magic"></i>Auto Fill</button>
            @endif
        </div>
        <form class="ex-year">
            <input type="hidden" name="scores" value="1">
            <i class="bi bi-calendar2-week"></i>
            <select id="ex-month" name="month" aria-label="Score month">
                @foreach(range(1, 12) as $number)
                    @php
                        $period = sprintf('%04d-%02d', $year, $number);
                    @endphp
                    <option value="{{ $period }}" @selected($directoryMonth === $period)>{{ date('F', strtotime($period.'-01')) }}</option>
                @endforeach
            </select>
            <label for="ex-year">Score year</label>
            <select id="ex-year" name="year" aria-label="Score year">
                @foreach($years as $start=>$dates)
                    <option value="{{ $start }}" @selected($year === $start)>{{ $start }}</option>
                @endforeach
            </select>
        </form>
    </div>
    @if($admin)
        @include('school.sample-scores')
        <div id="ex-setup" @if($initial !== 'settings') hidden @endif>
            @include('school.score-maximums')
        </div>
    @endif
    <div id="ex-browse" @if($initial === 'settings' && $admin) hidden @endif>
        <div class="ex-filters">
            <label><i class="bi bi-layers"></i><span>Program
                <select data-filter="program">
                    <option value="">All Programs</option>
                    @foreach($programs as $program)
                        <option value="{{ $program }}" @selected($programs->count() === 1 && !$classes->contains('program',null))>{{ $program === 'Khmer' ? 'Khmer (National)' : $program }}</option>
                    @endforeach
                </select>
            </span></label>
            <label><i class="bi bi-mortarboard"></i><span>Grade
                <select data-filter="grade">
                    <option value="">All Grades</option>
                    @foreach($gradeLevels as $level)<option value="{{ $level }}">Grade {{ $level }}</option>@endforeach
                </select>
            </span></label>
            <label><i class="bi bi-calendar-week"></i><span>Session
                <select data-filter="session">
                    <option value="">All Sessions</option>
                    @foreach($sessions as $session)<option>{{ $session }}</option>@endforeach
                </select>
            </span></label>
            <label><i class="bi bi-book"></i><span>Subject
                <select id="ex-subject">
                    <option value="">All Subjects</option>
                    @foreach($classSubjects->flatten()->unique()->sort() as $subject)
                        <option value="{{ $subject }}">{{ $subject }}</option>
                    @endforeach
                </select>
            </span></label>
            <label class="ex-search"><i class="bi bi-search"></i><input type="search" placeholder="Class or subject..." aria-label="Search classes or subjects"></label>
        </div>
        @if($year < $current && $years[$year])<p>Showing classes with scores saved in {{ $year }}. Each opens in the selected month with the current roster.</p>@endif
        <div class="ex-grid">
        @foreach($classes as $item)
            @php
                $level = \App\Services\KhmerScoreScale::grade($item);
                $track = \App\Models\ClassGroup::STREAMS[\App\Services\KhmerScoreScale::stream($item)] ?? '';
                $illustration = $track === 'Social Science Stream' ? 7 : $loop->index % 8;
                $params = ['examinations','class'=>$item->id];
                $params['month'] = $directoryMonth;
            @endphp
            <a href="{{ route('modules.index',$params) }}" @class(['ex-class', 'ex-home'=>$item->isHome])
               data-subjects="{{ $classSubjects[$item->id]->toJson() }}"
               @if($admin) data-fill-url="{{ route('scores.samples', $item->id) }}" @endif
               data-grade="{{ $level }}" data-session="{{ $item->session }}" data-program="{{ $item->program }}"
               data-name="{{ $item->label }} {{ $item->grade_section }} {{ $level ? 'Grade '.$level : '' }} {{ $item->program === 'Japan' ? 'Japanese' : '' }} {{ $item->isHome ? 'Homeroom' : '' }}">
                <div class="ex-title">
                    <i class="bi {{ $item->isHome ? 'bi-house-door-fill' : 'bi-mortarboard-fill' }}"></i>
                    <div>
                        <h2>{{ $item->name }}@if($item->section && $item->grade_section !== trim($item->name)) · {{ $item->section }}@endif</h2>
                        <span>{{ collect([$item->program,$item->session])->filter()->join(' · ') }}</span>
                        @if($track)<small>{{ str_replace(' Stream','',$track) }}</small>@endif
                    </div>
                </div>
                <div class="ex-details">
                    <span class="ex-subject" hidden><i class="bi bi-book"></i><strong></strong></span>
                    <span><i class="bi bi-person"></i>{{ $item->students_count }} {{ $item->students_count === 1 ? 'Student' : 'Students' }}</span>
                    <span><i class="bi bi-person-fill"></i>{{ $item->isHome ? 'Homeroom teacher' : ($admin ? 'Administrator' : 'Me (Teacher)') }}</span>
                </div>
                <svg aria-hidden="true" class="ex-picture" viewBox="0 0 100 100"><use href="#ex-art-{{ $illustration }}"/></svg>
                <span class="ex-open"><span>{{ $item->isHome ? 'Scores & attendance' : 'Open scores' }}</span><i class="bi bi-arrow-right"></i></span>
            </a>
        @endforeach
        </div>
        <p id="ex-empty" role="status" @if($classes->count()) hidden @endif>
            {{ $classes->count() ? 'No classes match these filters.' : 'No classes assigned yet.' }}
            @if($classes->count())<button type="button">Clear filters</button>@endif
        </p>
    </div>
</section>
