<!doctype html>
<html lang="{{ app()->getLocale() }}" data-hover-menus="off" data-hover-session="{{ hash('sha256', csrf_token()) }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Overview') · Scholar School</title>
    @if($myChildren ?? false)<link href="{{ asset('css/family-dashboard.css') }}?v={{ filemtime(public_path('css/family-dashboard.css')) }}" rel="stylesheet">@endif
    <link href="{{ asset('vendor/bootstrap/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('vendor/bootstrap-icons/bootstrap-icons.min.css') }}" rel="stylesheet">
    <link href="{{ asset('css/school.css') }}?v={{ filemtime(public_path('css/school.css')) }}" rel="stylesheet">
    <link href="{{ asset('css/school-day-off-announcements.css') }}?v={{ filemtime(public_path('css/school-day-off-announcements.css')) }}" rel="stylesheet">
    @include('school.partials.school-fonts')
    <link href="{{ asset('css/dashboard-breakdowns.css') }}?v={{ filemtime(public_path('css/dashboard-breakdowns.css')) }}" rel="stylesheet">
@include('school.partials.theme-head')
@if(request()->routeIs('teacher-management.*', 'teachers.schedule') || request()->route('module') === 'teachers')<link href="{{ asset('css/teacher-management.css') }}?v={{ filemtime(public_path('css/teacher-management.css')) }}" rel="stylesheet">@endif
@if(request()->routeIs('modules.index') && request()->route('module') === 'parents')<link href="{{ asset('css/parent-directory.css') }}?v={{ filemtime(public_path('css/parent-directory.css')) }}" rel="stylesheet">@endif
    @if(request()->routeIs('students.index'))<link href="{{ asset('css/student-directory.css') }}?v={{ filemtime(public_path('css/student-directory.css')) }}" rel="stylesheet">@endif
    @if(request()->routeIs('classes.timetable*') || (request()->routeIs('modules.show') && request()->route('module') === 'classes'))<link href="{{ asset('css/timetable.css') }}?v={{ filemtime(public_path('css/timetable.css')) }}" rel="stylesheet">@endif
    @if(request()->routeIs('class-groups.*', 'classrooms.*', 'classroom-bookings.*'))<link href="{{ asset('css/classrooms.css') }}?v={{ filemtime(public_path('css/classrooms.css')) }}" rel="stylesheet">@endif

@if(request()->routeIs('modules.index') && in_array(request()->route('module'), ['teachers', 'classes', 'subjects']))<link href="{{ asset('css/teacher-directory.css') }}?v={{ filemtime(public_path('css/teacher-directory.css')) }}" rel="stylesheet">@endif
    <link href="{{ asset('css/workspace-polish.css') }}?v={{ filemtime(public_path('css/workspace-polish.css')) }}" rel="stylesheet">
    @if(request()->routeIs('class-groups.index'))<link href="{{ asset('css/class-groups-directory.css') }}?v={{ filemtime(public_path('css/class-groups-directory.css')) }}" rel="stylesheet">@endif
    @if(request()->routeIs('finance.*', 'reports') || request()->route('module') === 'fees')<link href="{{ asset('css/finance.css') }}?v={{ filemtime(public_path('css/finance.css')) }}" rel="stylesheet">@endif
    @if(request()->routeIs('employee-salaries.*'))<link href="{{ asset('css/employee-salaries.css') }}?v={{ filemtime(public_path('css/employee-salaries.css')) }}" rel="stylesheet">@endif
    <link href="{{ asset('css/workspace-refresh.css') }}?v={{ filemtime(public_path('css/workspace-refresh.css')) }}" rel="stylesheet">
    @if(request()->routeIs('modules.index') && request()->route('module') === 'subjects')<link href="{{ asset('css/subject-refresh.css') }}?v={{ filemtime(public_path('css/subject-refresh.css')) }}" rel="stylesheet">@endif
    <link href="{{ asset('css/scholar-hero.css') }}?v={{ filemtime(public_path('css/scholar-hero.css')) }}" rel="stylesheet">
    @if(auth()->user()->role === 'administrator' || request()->routeIs('students.index'))
        <link rel="stylesheet" href="{{ asset('css/student-excuses.css') }}?v={{ filemtime(public_path('css/student-excuses.css')) }}">
    @endif
    @stack('styles')
    <link rel="stylesheet" href="{{ asset('css/school-undo.css') }}?v={{ filemtime(public_path('css/school-undo.css')) }}">
    @if(auth()->user()->role === 'teacher')
        <link rel="stylesheet" href="{{ asset('css/teacher-excuse-review.css') }}?v={{ filemtime(public_path('css/teacher-excuse-review.css')) }}">
    @endif
    @if(request()->routeIs('classrooms.show'))<link href="{{ asset('css/room-detail-refresh.css') }}?v={{ filemtime(public_path('css/room-detail-refresh.css')) }}" rel="stylesheet">@endif
    @if(request()->routeIs('classrooms.index'))<link href="{{ asset('css/classroom-refresh.css') }}?v={{ filemtime(public_path('css/classroom-refresh.css')) }}" rel="stylesheet">@endif
@if(request()->routeIs('dashboard', 'teacher-attendance.*') || request()->route('module') === 'teachers')
<link href="{{ asset('css/teacher-attendance.css') }}?v={{ filemtime(public_path('css/teacher-attendance.css')) }}" rel="stylesheet">
@endif
@if(request()->routeIs('students.index'))<link href="{{ asset('css/student-attendance-workspace.css') }}?v={{ filemtime(public_path('css/student-attendance-workspace.css')) }}" rel="stylesheet">@endif
@if(isset($paymentCoverage) || (request()->routeIs('dashboard') && auth()->user()->role === 'parent'))
    <link href="{{ asset('css/family-payment-coverage.css') }}?v={{ filemtime(public_path('css/family-payment-coverage.css')) }}" rel="stylesheet">
@endif
@if(request()->routeIs('dashboard'))
    <link href="{{ asset('css/dashboard-report.css') }}?v={{ filemtime(public_path('css/dashboard-report.css')) }}" rel="stylesheet">
    <link href="{{ asset('css/dashboard-campus.css') }}?v={{ filemtime(public_path('css/dashboard-campus.css')) }}" rel="stylesheet">
    @if(auth()->user()->role === 'student')
        <link href="{{ asset('css/student-workspace.css') }}?v={{ filemtime(public_path('css/student-workspace.css')) }}" rel="stylesheet">
    @endif
@endif
@php
    $studentAttendancePage = request()->routeIs('modules.index') && request()->route('module') === 'attendance';
    $parentChildAttendance = auth()->user()->role === 'parent' && request()->routeIs('students.family.show') && request('tab') === 'attendance';
    $teacherWorkspaceDesign = auth()->user()->role === 'teacher'
        && (request()->routeIs('dashboard') || $studentAttendancePage);
@endphp
@if($teacherWorkspaceDesign || $studentAttendancePage || request()->routeIs('dashboard'))
    <link href="{{ asset('css/student-attendance.css') }}?v={{ filemtime(public_path('css/student-attendance.css')) }}" rel="stylesheet">
@endif
@if($teacherWorkspaceDesign && request()->routeIs('dashboard'))
    <link href="{{ asset('css/teacher-dashboard.css') }}?v={{ filemtime(public_path('css/teacher-dashboard.css')) }}" rel="stylesheet">
    <link href="{{ asset('css/teacher-overview.css') }}?v={{ filemtime(public_path('css/teacher-overview.css')) }}" rel="stylesheet">
@endif
@if(request()->routeIs('dashboard') && in_array(auth()->user()->role, ['student', 'teacher'], true))
    <link href="{{ asset('css/teaching-day.css') }}?v={{ filemtime(public_path('css/teaching-day.css')) }}" rel="stylesheet">
@endif
<script src="{{ asset('js/hover-menus.js') }}?v={{ filemtime(public_path('js/hover-menus.js')) }}" defer></script>
<style>
html[data-hover-menus=off] .stat-breakdown:not(.is-open) .stat-breakdown-menu,
html[data-hover-menus=off] .building-picker:not(.is-open) .building-options,
html[data-hover-menus=off] .program-picker:not(.is-open) .program-options { display:none!important; }
.dashboard-metric .stat-breakdown.is-open .stat-breakdown-menu { display:block; }
a.attendance-status-tile { text-decoration:none; color:inherit; }
a.attendance-status-tile:hover, a.attendance-status-tile:focus-visible { outline:2px solid currentColor; outline-offset:2px; }
.topbar .teacher-scan-shortcut { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-width:42px; min-height:42px; flex-shrink:0; padding:9px 12px; border:1px solid var(--border-color); border-radius:12px; background:var(--primary); color:#fff; font-size:12px; font-weight:700; text-decoration:none; }
.topbar .teacher-scan-shortcut i { font-size:20px; }
.topbar .teacher-scan-shortcut:hover { background:var(--primary); color:#fff; filter:brightness(.92); border-color:var(--primary); }
.topbar .teacher-scan-shortcut:focus-visible { outline:3px solid var(--primary); outline-offset:3px; }
#attendance-check-in { scroll-margin-top:100px; }
.brand-wrap { position:relative; }
.school-brand-editor { position:fixed; z-index:1080; top:96px; left:calc(var(--sidebar-width, 304px) + 14px); width:min(360px, calc(100vw - var(--sidebar-width, 304px) - 28px)); max-height:calc(100vh - 112px); overflow:auto; padding:16px; border:1px solid #e0e8f4; border-radius:17px; background:linear-gradient(155deg,#fff 0%,#f9fbff 100%); box-shadow:0 18px 44px rgba(10,28,68,.18); color:#0d1b43; }
.school-brand-editor[hidden] { display:none; }
.school-brand-editor-heading { display:flex; align-items:center; gap:8px; margin-bottom:11px; }
.school-brand-editor-heading i { display:grid; place-items:center; width:29px; height:29px; border-radius:50%; background:#e9f1ff; color:#2861bd; font-size:14px; }
.school-brand-editor-heading strong { display:block; color:#2e62b3; font-size:12px; font-weight:800; }
.school-brand-editor-heading small { display:block; margin-top:3px; color:#74829d; font-size:12px; }
.school-brand-title { margin:0 0 11px; color:#0a1740; font-size:23px; font-weight:800; letter-spacing:-.5px; }
.school-brand-field-label { display:block; margin:0 0 5px; color:#4a5876; font-size:12px; font-weight:600; }
.school-brand-edit { display:block; margin:0; }
.school-brand-name-row { display:grid; grid-template-columns:minmax(0,1fr); align-items:center; gap:7px; }
.school-brand-edit input { min-width:0; width:100%; height:39px; padding:7px 10px; border:2px solid #d4deef; border-radius:10px; background:#fff; color:#0d1b43; font-size:15px; }
.school-brand-edit input:focus,.school-logo-edit input:focus-visible { outline:4px solid rgba(37,99,210,.14); border-color:#4b83df; }
.school-brand-editor .btn { min-height:34px; padding:7px 11px; border-radius:9px; font-size:11px; font-weight:700; }
.school-brand-editor .btn-primary { border-color:#2464d2; background:linear-gradient(135deg,#347be8,#1851b5); box-shadow:0 8px 18px rgba(37,99,210,.2); }
.school-brand-logo-section { margin-top:12px; padding:11px; border:2px dashed #a9c5fa; border-radius:13px; background:linear-gradient(145deg,#fff,#f7faff); text-align:center; }
.school-brand-logo-row { display:flex; flex-direction:column; align-items:center; gap:6px; margin-bottom:8px; }
.school-brand-logo-preview { display:grid; flex:0 0 52px; width:52px; height:52px; overflow:hidden; place-items:center; border:1px solid #e0eafd; border-radius:50%; background:#eef4ff; color:#2861bd; font-size:23px; }
.school-brand-logo-preview img { width:100%; height:100%; object-fit:cover; }
.school-brand-logo-copy strong { display:block; color:#0d1b43; font-size:15px; font-weight:800; }
.school-brand-logo-copy small { display:block; margin-top:3px; color:#596987; font-size:10px; }
.school-logo-edit { display:grid; justify-items:center; gap:6px; color:#527084; font-size:10px; }
.school-logo-edit input[type=file] { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }
.school-logo-edit .school-brand-file-name { max-width:100%; overflow:hidden; color:#637594; font-size:9px; text-overflow:ellipsis; white-space:nowrap; }
.school-logo-edit .btn { width:100%; }
.school-identity-save { width:100%; margin-top:10px; }
.school-brand-editor-actions { display:flex; justify-content:space-between; align-items:center; gap:7px; margin-top:9px; }
.school-logo-remove { margin:0; }
.school-brand-cancel { margin-left:auto; }
.school-brand-help { margin:0; color:#596987; font-size:9px; line-height:1.4; }
@media(max-width:700px) { .school-brand-editor { top:84px; left:12px; width:calc(100vw - 24px); max-height:calc(100vh - 96px); padding:20px; border-radius:20px; } .school-brand-title { font-size:26px; } .school-brand-edit input { height:46px; font-size:16px; } .school-brand-editor .btn { min-height:40px; } .school-brand-logo-section { padding:14px 12px; } .school-brand-logo-copy strong { font-size:17px; } .school-brand-logo-copy small,.school-brand-help { font-size:11px; } }
#sidebar .brand .brand-mark { width:54px; height:54px; flex:0 0 54px; padding:3px; border-radius:50%; }
#sidebar .brand .brand-mark img { width:100%; height:100%; object-fit:contain; border:0; border-radius:inherit; background:transparent; }
[data-school-brand] { cursor:text; }
</style>
@if(auth()->user()->role === 'administrator')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const brand = document.querySelector('[data-school-brand]');
    const editor = document.querySelector('.school-brand-editor');
    if (!brand || !editor) return;
    const input = editor.querySelector('#school-brand-input');
    brand.addEventListener('click', event => event.preventDefault());
    brand.addEventListener('dblclick', event => {
        event.preventDefault();
        editor.hidden = false;
        input.focus();
        input.select();
    });
    editor.querySelector('[data-school-brand-cancel]').addEventListener('click', () => {
        editor.hidden = true;
    });
    const fileInput = editor.querySelector('#school-logo-file');
    const logoPreview = editor.querySelector('[data-school-logo-preview]');
    let pendingPreviewUrl = null;
    fileInput.addEventListener('change', () => {
        const file = fileInput.files?.[0];
        editor.querySelector('[data-school-file-name]').textContent = file?.name || @json(__('No file chosen'));
        if (pendingPreviewUrl) URL.revokeObjectURL(pendingPreviewUrl);
        pendingPreviewUrl = null;
        if (file && file.type.startsWith('image/')) {
            pendingPreviewUrl = URL.createObjectURL(file);
            logoPreview.replaceChildren();
            const image = document.createElement('img');
            image.src = pendingPreviewUrl;
            image.alt = @json(__('Preview of selected school icon'));
            logoPreview.append(image);
            editor.querySelector('[data-school-logo-status]').textContent = @json(__('Preview ready'));
        } else if (!file) {
            logoPreview.innerHTML = editor.dataset.defaultSchoolLogo;
            editor.querySelector('[data-school-logo-status]').textContent = editor.dataset.currentSchoolLogoStatus;
        }
    });
});
</script>
@endif
</head>
<body class="scholar-workspace {{ auth()->user()->role === 'student' ? 'student-portal' : '' }} {{ $teacherWorkspaceDesign ? 'teacher-workspace-design' : '' }} {{ request()->routeIs('dashboard') ? 'dashboard-page' : '' }} {{ request()->routeIs('modules.index') && request()->route('module') === 'subjects' ? 'subjects-page' : '' }} {{ request()->routeIs('class-groups.*') ? 'classes-page' : '' }} {{ request()->routeIs('classrooms.*', 'classroom-bookings.*') ? 'classrooms-page' : '' }} {{ request()->routeIs('modules.index') && request()->route('module') === 'teachers' ? 'teachers-page' : '' }} {{ request()->routeIs('modules.index') && request()->route('module') === 'parents' ? 'parents-page' : '' }} {{ request()->routeIs('students.index') ? 'students-page' : '' }}">
<a href="#main-content" class="skip-link">{{ __('Skip to content') }}</a>
@include('school.partials.windy-breeze-air')
<aside class="sidebar offcanvas-lg offcanvas-start" tabindex="-1" id="sidebar" aria-label="{{ __('Main navigation') }}">
    <span class="windy-sidebar-sun windy-only" aria-hidden="true"></span>
    <span class="windy-sidebar-cloud windy-only" aria-hidden="true"></span>
    <span class="windy-sidebar-cloud windy-sidebar-cloud--far windy-only" aria-hidden="true"></span>
    <button class="btn sidebar-close d-lg-none" type="button" data-bs-dismiss="offcanvas" data-bs-target="#sidebar" aria-label="{{ __('Close navigation') }}"><i class="bi bi-x-lg"></i></button>
    @php($schoolBrandName = \Illuminate\Support\Facades\Schema::hasTable('school_profile_settings') ? (\Illuminate\Support\Facades\DB::table('school_profile_settings')->where('id', 1)->value('school_name') ?: 'Scholar') : 'Scholar')
    @php($schoolBrandLogo = \Illuminate\Support\Facades\Schema::hasTable('school_profile_settings') ? \Illuminate\Support\Facades\DB::table('school_profile_settings')->where('id', 1)->value('logo_path') : null)
    <div class="brand-wrap">
        <a class="brand" href="{{ route('dashboard') }}" @if(auth()->user()->role === 'administrator') data-school-brand aria-label="{{ $schoolBrandName }} — double-click to edit" @endif><span class="brand-mark">@if($schoolBrandLogo)<img src="{{ route('school-profile.logo') }}?v={{ urlencode($schoolBrandLogo) }}" alt="">@else<i class="bi bi-mortarboard-fill"></i>@endif</span><span class="brand-name" data-school-brand-name>{{ $schoolBrandName }}<small>{{ __('School Portal') }}</small></span><span class="brand-dot">.</span></a>
        @if(auth()->user()->role === 'administrator')
            <div class="school-brand-editor" hidden data-default-school-logo="&lt;i class=&quot;bi bi-mortarboard-fill&quot; aria-hidden=&quot;true&quot;&gt;&lt;/i&gt;" data-current-school-logo-status="{{ $schoolBrandLogo ? __('Icon saved') : __('Default icon') }}">
            <div class="school-brand-editor-heading"><i class="bi bi-gear-fill" aria-hidden="true"></i><div><strong>{{ __('Configuration') }}</strong></div></div>
            <h2 class="school-brand-title">{{ __('School Identity') }}</h2>
            <label class="school-brand-field-label" for="school-brand-input">{{ __('School name') }}</label>
            <form class="school-brand-edit" method="POST" action="{{ route('school-profile.name.update') }}" enctype="multipart/form-data">
                @csrf @method('PUT')
                <div class="school-brand-name-row">
                    <input id="school-brand-input" name="school_name" maxlength="120" required value="{{ $schoolBrandName }}">
                </div>
            <section class="school-brand-logo-section" aria-labelledby="school-logo-heading">
                <div class="school-brand-logo-row">
                    <span class="school-brand-logo-preview" data-school-logo-preview>@if($schoolBrandLogo)<img src="{{ route('school-profile.logo') }}?v={{ urlencode($schoolBrandLogo) }}" alt="">@else<i class="bi bi-mortarboard-fill" aria-hidden="true"></i>@endif</span>
                    <span class="school-brand-logo-copy"><strong id="school-logo-heading">{{ __('Upload School Icon') }}</strong><small data-school-logo-status>{{ $schoolBrandLogo ? __('Icon saved') : __('Default icon') }}</small></span>
                </div>
            <div class="school-logo-edit">
                <label class="btn btn-outline-primary" for="school-logo-file"><i class="bi bi-upload me-2" aria-hidden="true"></i>{{ __('Choose file') }}</label>
                <input id="school-logo-file" type="file" name="school_logo" accept=".jpg,.jpeg,.png,.gif,.bmp,.webp,.avif,.tif,.tiff,.ico,.heic,.heif,image/jpeg,image/png,image/gif,image/bmp,image/webp,image/avif,image/tiff,image/x-icon,image/heic,image/heif">
                <span class="school-brand-file-name" data-school-file-name>{{ __('No file chosen') }}</span>
                <p class="school-brand-help">{{ __('Image files · up to 8 MB') }}</p>
            </section>
                <button type="submit" class="btn btn-sm btn-primary school-identity-save"><i class="bi bi-check-lg me-2" aria-hidden="true"></i>{{ __('Save changes') }}</button>
            </form>
            <div class="school-brand-editor-actions">
            @if($schoolBrandLogo)
                <form method="POST" action="{{ route('school-profile.logo.destroy') }}" class="school-logo-remove" onsubmit="return confirm('{{ __('Remove the school icon and restore the default icon?') }}')">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3 me-1" aria-hidden="true"></i>{{ __('Remove icon') }}</button>
                </form>
            @endif
            <button type="button" class="btn btn-sm btn-outline-secondary school-brand-cancel" data-school-brand-cancel>{{ __('Cancel') }}</button>
            </div>
            </div>
        @endif
    </div>

    <div class="nav-caption">{{ __('Main menu') }}</div>
    <nav class="school-nav school-nav--pinned" aria-label="{{ __('Dashboard') }}">
        <a class="{{ request()->routeIs('dashboard') && !request()->filled('section') ? 'active' : '' }}" href="{{ route('dashboard') }}" @if(request()->routeIs('dashboard') && !request()->filled('section')) aria-current="page" @endif><i class="bi bi-grid-1x2" aria-hidden="true"></i><span class="nav-label">{{ __('Dashboard') }}</span></a>
    </nav>
    <nav class="school-nav" data-school-nav-scroll aria-label="{{ __('School navigation') }}">
        @if(auth()->user()->role === 'student')
            @foreach(\App\Http\Controllers\StudentWorkspaceController::SECTIONS as $studentSection => [$label, $icon])
                @if($studentSection === 'coursework')<div class="nav-group-caption">{{ __('Academics') }}</div>@endif
                @if($studentSection === 'coursework')
                    @php($unreadAssignments = \App\Models\Assignment::unreadCountFor(auth()->user()))
                    <a href="{{ route('assignments.inbox') }}" data-assignment-status="{{ route('assignments.status') }}" @if(request()->routeIs('assignments.inbox')) class="active" aria-current="page" @endif>
                        <i class="bi bi-clipboard-check" aria-hidden="true"></i><span class="nav-label">{{ __('Assignments') }}</span>
                        @if($unreadAssignments)
                            <span class="ms-auto badge rounded-pill bg-danger text-white" data-assignment-count aria-live="polite" aria-label="{{ $unreadAssignments }} unread assignments">{{ $unreadAssignments }}</span>
                        @endif
                    </a>
                @endif
                @php($activeSection = (request()->routeIs('dashboard') && request('section') === $studentSection)
                    || ($studentSection === 'timetable' && request()->routeIs('timetables.index', 'classes.timetable'))
                    || ($studentSection === 'fees' && request()->routeIs('fees.pay', 'finance.invoice', 'finance.receipt')))
                <a href="{{ route('dashboard', ['section' => $studentSection]) }}" @if($activeSection) class="active" aria-current="page" @endif>
                    <i class="bi bi-{{ $icon }}" aria-hidden="true"></i><span class="nav-label">{{ __($label) }}</span>
                    @if($studentSection === 'announcements' && !empty($announcementCount))
                        <span class="an-nav-count" aria-label="{{ __(':count announcements this week', ['count' => $announcementCount]) }}">{{ $announcementCount }}</span>
                    @endif
                </a>
            @endforeach
            <a href="{{ route('profile.edit') }}" @if(request()->routeIs('profile.edit')) class="active" aria-current="page" @endif>
                <i class="bi bi-gear" aria-hidden="true"></i><span class="nav-label">{{ __('Account settings') }}</span>
            </a>
        @else
        <a class="{{ request()->routeIs('timetables.*') ? 'active' : '' }}" href="{{ route('timetables.index') }}"><i class="bi bi-calendar-week"></i><span class="nav-label"> {{ auth()->user()->role === 'teacher' ? __('Teacher schedule') : __('School Timetables') }}</span></a>
        <a class="{{ !$parentChildAttendance && request()->routeIs('students.*') && (!($myChildren ?? false) || auth()->user()->role === 'parent') ? 'active' : '' }}" href="{{ route('students.index') }}"><i class="bi bi-people"></i><span class="nav-label"> {{ auth()->user()->role === 'parent' ? __('My children') : (auth()->user()->role === 'student' ? __('My profile') : __('Students')) }} @if(auth()->user()->role === 'administrator')<span class="student-excuse-badge" data-excuse-count data-count-url="{{ route('students.excuses.count') }}" title="{{ __('Unread excuse requests submitted today') }}" hidden></span>@endif</span></a>
        @if(in_array(auth()->user()->role, \App\Models\User::STAFF_ROLES, true) && auth()->user()->children()->exists())
            <a class="{{ ($myChildren ?? false) ? 'active' : '' }}" href="{{ route('students.index', ['my_children' => 1]) }}"><i class="bi bi-person-heart" aria-hidden="true"></i><span class="nav-label">{{ __('My children') }}</span></a>
        @endif
        @if(auth()->user()->role === 'administrator' || (auth()->user()->role === 'teacher' && \App\Models\ClassGroup::promotionGroupsFor(auth()->user())->exists()))
            <a class="{{ request()->routeIs('promotions.*') ? 'active' : '' }}" href="{{ route('promotions.index') }}"><i class="bi bi-mortarboard"></i><span class="nav-label">{{ __('Student promotion') }}</span></a>
        @endif
        <div class="nav-group-caption">{{ __('Academics') }}</div>
        @foreach(\App\Support\SchoolModules::all() as $key => $module)
            @continue($key === 'schedules' && auth()->user()->role === 'administrator')
            @continue($key === 'assignments' && auth()->user()->role === 'student')
            @if(\App\Support\SchoolModules::canView(auth()->user(), $key))
                <a class="{{ ($key === 'classes' ? request()->routeIs('class-groups.*') : (request()->route('module') === $key || ($key === 'attendance' && $parentChildAttendance) || ($key === 'fees' && request()->routeIs('finance.*')) || ($key === 'teachers' && request()->routeIs('teacher-management.*', 'teachers.schedule*', 'teacher-attendance.*', 'teacher-excuses.*')))) ? 'active' : '' }}" href="{{ $key === 'classes' ? route('class-groups.index') : route('modules.index', $key) }}">
                    <i class="bi bi-{{ $module['icon'] }}"></i><span class="nav-label">{{ __($module['title']) }}
                        @if($key === 'teachers' && auth()->user()->role === 'administrator')
                            @include('school.attendance._teacher-excuse-badge')
                        @endif
                    </span>
                </a>
            @endif
        @endforeach
        @if(in_array(auth()->user()->role, ['teacher', 'administrator'], true))
            <a class="{{ request()->routeIs('teacher.assignments*') ? 'active' : '' }}" href="{{ route('teacher.assignments') }}">
                <i class="bi bi-clipboard-check" aria-hidden="true"></i><span class="nav-label">{{ __('Assignments') }}</span>
                @if(auth()->user()->role === 'teacher')
                    @php($pendingReviews = \App\Models\Assignment::pendingReviewsFor(auth()->user()))
                    <span class="ms-auto badge rounded-pill bg-danger text-white" data-pending-reviews="{{ route('assignments.pending') }}" aria-live="polite" title="{{ __('Submissions awaiting grading') }}" aria-label="{{ $pendingReviews }} {{ __('submissions awaiting grading') }}" @if(!$pendingReviews) hidden @endif>{{ $pendingReviews }}</span>
                @endif
            </a>
        @endif
<div class="nav-group-caption">{{ __('Workspace') }}</div>
        @if(auth()->user()->role === 'parent')
            <a class="{{ request()->routeIs('classrooms.*', 'classroom-bookings.*') ? 'active' : '' }}" href="{{ route('classrooms.index') }}"><i class="bi bi-door-open"></i><span class="nav-label">{{ __('My Class') }}</span></a>
        @endif
        @unless(auth()->user()->role === 'parent')
            <a class="{{ request()->routeIs('school.map') ? 'active' : '' }}" href="{{ route('school.map') }}"><i class="bi bi-geo-alt" aria-hidden="true"></i><span class="nav-label">{{ __('School map') }}</span></a>
        @endunless
        @if(auth()->user()->role === 'administrator')
            @php($pendingAdvanceCount = $pendingAdvanceCount ?? \App\Models\TeacherAdvanceRequest::pending()->count())
            <a class="{{ request()->routeIs('employee-salaries.*') ? 'active' : '' }}" href="{{ route('employee-salaries.index') }}">
                <i class="bi bi-cash-stack" aria-hidden="true"></i>
                <span class="nav-label">{{ __('Employee salary') }}</span>
            </a>
            <a class="{{ request()->routeIs('reports') ? 'active' : '' }}" href="{{ route('reports') }}">
                <i class="bi bi-bar-chart-line" aria-hidden="true"></i>
                <span class="nav-label">{{ __('Reports') }}</span>
                <span class="badge rounded-pill text-bg-danger ms-auto flex-shrink-0" data-expense-live-count="sidebar" data-expense-live-url="{{ route('reports.expenses.index') }}" @if($pendingAdvanceCount > 0) data-pending-advance-count @else hidden @endif><span class="visually-hidden">{{ __('Pending salary advance requests') }} </span>{{ $pendingAdvanceCount }}</span>
            </a>
        @endif
        @endif
    </nav>
    @include('school.partials.windy-landscape', ['placement' => 'sidebar'])
    @yield('exam-sidebar-art')
    <div class="school-switch windy-original"><span class="school-icon"><i class="bi bi-buildings"></i></span><div><strong>Greenfield Academy</strong><small>{{ __('School management portal') }}</small></div></div>
    <div class="sidebar-footer"><span class="live-dot"></span> {{ __('Academic year') }} {{ now()->year }}–{{ now()->addYear()->format('y') }}<small>{{ __('Building brighter futures, together.') }}</small></div>
</aside>
<div class="workspace">
    <header class="topbar">
        <div class="d-flex align-items-center gap-3"><button type="button" class="btn sidebar-toggle sidebar-toggle-desktop d-none d-lg-inline-flex" data-sidebar-toggle aria-controls="sidebar" aria-expanded="true" aria-label="{{ __('Collapse navigation') }}" title="{{ __('Collapse navigation') }}"><i class="bi bi-layout-sidebar-inset" aria-hidden="true"></i></button><button type="button" class="btn btn-light d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#sidebar" aria-label="{{ __('Open navigation') }}"><i class="bi bi-list"></i></button>@if(auth()->user()->role !== 'student')@include('school.partials.portal-search')@elseif(auth()->user()->role === 'student' && (isset($studentSessions) || in_array(request('section'), ['coursework', 'record'], true)))
            <form class="portal-search sd-search {{ in_array(request('section'), ['coursework', 'record'], true) ? 'sd-search-wide' : '' }}" action="{{ route('dashboard') }}" method="get" role="search">
                <input type="hidden" name="section" value="coursework">
                @if(request()->filled('assignment_filter'))<input type="hidden" name="assignment_filter" value="{{ request('assignment_filter') }}">@endif
                <i class="bi bi-search" aria-hidden="true"></i>
                <input type="search" name="search" maxlength="100" aria-label="{{ __('Search assignments, exams, or results') }}" placeholder="{{ __('Search assignments, exams, or results...') }}" value="{{ request('section') === 'coursework' ? request('search') : '' }}">
            </form>
        @elseif(auth()->user()->role === 'student' && request('section') === 'announcements')
            <form class="portal-search sd-search sd-search-wide" action="{{ route('dashboard') }}" method="get" role="search">
                <input type="hidden" name="section" value="announcements">
                @if(request()->filled('announcement_view'))<input type="hidden" name="announcement_view" value="all">@endif
                <i class="bi bi-search" aria-hidden="true"></i>
                <input type="search" name="search" maxlength="100" aria-label="{{ __('Search announcements') }}" placeholder="{{ __('Search announcements...') }}" value="{{ request('search') }}">
            </form>
        @else
            @include('school.partials.portal-search')
        @endif<span class="breadcrumb-label">{{ __('Workspace') }} <i class="bi bi-chevron-right"></i> <strong>@yield('title', 'Overview')</strong></span></div>
        <div class="d-flex align-items-center gap-3"><button type="button" id="hover-menus-toggle" class="btn btn-outline-secondary" aria-pressed="false" title="Turn automatic menu opening on or off"><i class="bi bi-mouse me-1" aria-hidden="true"></i><span>Hover menus: Off</span></button>@include('school.partials.language-picker')@include('school.partials.theme-picker')
@if(isset($studentSessions))
    @if($studentSessions->isNotEmpty())
        <details class="sd-session">
            <summary><i class="bi bi-clock" aria-hidden="true"></i> {{ __('Session') }} · {{ $studentSessions->pluck('session')->filter()->unique()->map(fn ($session) => __($session))->join(', ') }} <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
            <div>
                @foreach($studentSessions as $class)
                    <a href="{{ route('timetables.index', ['class' => $class->id]) }}">{{ $class->label }}</a>
                @endforeach
            </div>
        </details>
    @endif
@endif
@if(isset($announcementCount))
    <a class="sd-notifications" href="{{ route('dashboard', ['section' => 'announcements']) }}" aria-label="{{ __('Announcements this week') }} ({{ $announcementCount }})">
        <i class="bi bi-bell" aria-hidden="true"></i>@if($announcementCount)<span aria-hidden="true">{{ $announcementCount }}</span>@endif
    </a>
@endif
@if(auth()->user()->role === 'administrator')<a class="btn btn-outline-primary" href="{{ route('attendance-settings.edit') }}" title="Edit check-in session times" aria-label="Edit check-in session times"><i class="bi bi-clock" aria-hidden="true"></i><span class="d-none d-xl-inline ms-1">Session times</span></a>@endif
@if(in_array(auth()->user()->role, ['administrator', 'teacher'], true))
@php($scanState = auth()->user()->role === 'teacher' ? app(\App\Services\TeacherScanAttendance::class)->scanState(auth()->user()) : ['action' => 'check_in', 'label' => __('Start scan location')])
<a class="btn btn-primary teacher-scan-shortcut" href="{{ route('school.map', ['scan' => 1]) }}#attendance-check-in" data-scan-action="{{ $scanState['action'] }}" @if(auth()->user()->role === 'teacher') data-scan-state-url="{{ route('school.map.scan-state') }}" @endif aria-label="{{ $scanState['label'] }}" title="{{ $scanState['label'] }}"><i class="{{ ($scanState['finished'] ?? false) ? 'bi bi-check-circle' : ($scanState['action'] === 'check_out' ? 'bi bi-box-arrow-right' : 'bi bi-crosshair') }}" aria-hidden="true"></i><span class="d-none d-xl-inline">{{ $scanState['label'] }}</span></a>
@endif
@yield('exam-notifications')
@php($accountPhotoUrl = auth()->user()->account_photo_url)
<span class="term-badge d-none d-md-inline"><span class="live-dot"></span> {{ __('School portal') }}</span><a href="{{ route('profile.edit') }}" class="profile-link d-flex align-items-center gap-3" aria-label="{{ __('Edit your profile') }}" title="{{ __('Edit profile') }}">@if($accountPhotoUrl)<img class="user-avatar" src="{{ $accountPhotoUrl }}" alt="{{ __('Your profile photo') }}">@else<span class="user-avatar">{{ mb_substr(auth()->user()->name, 0, 1) }}</span>@endif<div class="user-info d-none d-sm-block"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->role === 'teacher' && filled(auth()->user()->program) ? __('Teacher · :program', ['program' => __(auth()->user()->program)]) : __(ucfirst(auth()->user()->role)) }}</small></div></a>@include('school.undo')<form action="{{ route('logout') }}" method="post">@csrf<button class="btn icon-button" aria-label="{{ __('Sign out') }}" title="{{ __('Sign out') }}"><i class="bi bi-box-arrow-right"></i></button></form></div>
    </header>
    <main class="main-content" id="main-content" tabindex="-1">
        @if(session('success'))<div class="alert alert-success alert-dismissible fade show" role="status">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="{{ __('Close') }}"></button></div>@endif
        @if($errors->any())<div class="alert alert-danger" role="alert"><strong>{{ __('Please check the following:') }}</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
        @include('school.students.enrollment-accounts')
        @yield('content')
        @unless(request()->routeIs('dashboard'))
            <div class="d-print-none" data-school-day-off-announcements="{{ route('school.days-off.announcements') }}" aria-live="polite">
                @include('school.partials.school-day-off-announcements', ['showEmpty' => false])
            </div>
        @endunless
        @yield('after-announcements')
        <footer class="page-footer"><span>© {{ now()->year }} Scholar. Made for better school days.</span><span>Greenfield Academy <i class="bi bi-heart-fill text-success ms-1"></i></span></footer>
    </main>
</div>
@include('school.partials.confirm-dialog')
@if(in_array(auth()->user()->role, ['administrator', 'teacher'], true))
<link href="{{ asset('css/checkin-receipt.css') }}?v={{ filemtime(public_path('css/checkin-receipt.css')) }}" rel="stylesheet">
<dialog class="scan-dialog" data-scan-dialog data-timetable-url="{{ route('timetables.index') }}" aria-label="Attendance check-in">
    <button type="button" class="scan-dialog-close" data-close-scan aria-label="Close attendance result" autofocus>&times;</button>
    <button type="button" data-global-scan data-endpoint="{{ route('school.map.scan') }}" hidden></button>
    <div data-scan-dialog-result role="status" aria-live="polite"></div>
</dialog>
@include('school.partials.scan-loading')
<script src="{{ asset('js/school-map.js') }}?v={{ filemtime(public_path('js/school-map.js')) }}" defer></script>
@endif
<script src="{{ asset('vendor/bootstrap/bootstrap.bundle.min.js') }}"></script>
<script src="{{ asset('js/school-day-off-announcements.js') }}?v={{ filemtime(public_path('js/school-day-off-announcements.js')) }}" defer></script>

@if(auth()->user()->role !== 'student' || request()->routeIs('students.index'))
    <script src="{{ asset('js/student-excuses.js') }}?v={{ filemtime(public_path('js/student-excuses.js')) }}" defer></script>
@endif
@if(auth()->user()->role === 'teacher')
    <div data-excuse-review-notifications="{{ route('teacher-excuses.notification') }}"></div>
@endif
@if(in_array(auth()->user()->role, ['administrator', 'teacher'], true))
    <script src="{{ asset('js/teacher-excuses.js') }}?v={{ filemtime(public_path('js/teacher-excuses.js')) }}" defer></script>
@endif
@if(auth()->user()->role === 'administrator')
<script src="{{ asset('js/expense-live.js') }}?v={{ filemtime(public_path('js/expense-live.js')) }}" defer></script>
@endif
<script src="{{ asset('js/directory-search.js') }}?v={{ filemtime(public_path('js/directory-search.js')) }}" defer></script>
<script src="{{ asset('js/portal-search.js') }}?v={{ filemtime(public_path('js/portal-search.js')) }}" defer></script>
@if(in_array(auth()->user()->role, ['student', 'teacher'], true))
@if(request()->route('module') === 'grades' || request()->route('module') === 'examinations')
<link rel="stylesheet" href="{{ asset('css/homework.css') }}?v={{ filemtime(public_path('css/homework.css')) }}">
<script src="{{ asset('js/homework.js') }}?v={{ filemtime(public_path('js/homework.js')) }}" defer></script>
@endif
<script src="{{ asset('js/assignment-status.js') }}?v={{ filemtime(public_path('js/assignment-status.js')) }}" defer></script>
@endif
<template id="portal-page-scripts-start"></template>
@stack('scripts')
<template id="portal-page-scripts-end"></template>
@if(session()->has('student_draft_clear'))
<script>try { sessionStorage.removeItem(@json('student-draft-'.auth()->id().'-'.session('student_draft_clear'))); } catch (_) {}</script>
@endif
</body></html>
