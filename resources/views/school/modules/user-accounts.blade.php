@extends('school.layout')
@section('title', __('User Accounts'))

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/user-accounts.css') }}?v={{ filemtime(public_path('css/user-accounts.css')) }}">
@endpush

@section('content')
@php
    $canWrite = \App\Support\SchoolModules::canWrite(auth()->user(), $module);
    $showProgram = in_array(request('filter'), ['student', 'teacher'], true);
    $showHomeroom = request('filter') === 'teacher';
    $showGrade = request('filter') === 'student';
    $roleIcons = ['student' => 'mortarboard-fill', 'teacher' => 'person-video3', 'parent' => 'people-fill', 'administrator' => 'briefcase-fill'];
@endphp
<div class="user-accounts">
    <header class="accounts-hero">
        <nav aria-label="{{ __('Breadcrumb') }}" class="accounts-breadcrumb">
            <a href="{{ route('dashboard') }}">{{ __('School workspace') }}</a>
            <i class="bi bi-chevron-right" aria-hidden="true"></i>
            <span aria-current="page">{{ __('User Accounts') }}</span>
        </nav>
        <div class="accounts-heading">
            <span class="accounts-icon" aria-hidden="true"><i class="bi bi-people-fill"></i></span>
            <div>
                <h1>{{ __('User Accounts') }}</h1>
                <p>{{ __('Manage school community accounts.') }}</p>
            </div>
        </div>
    </header>

    <div class="accounts-summary" aria-label="{{ __('Account summary') }}">
        @foreach(['total' => ['Total Accounts', 'people-fill'], 'student' => ['Students', 'mortarboard-fill'], 'teacher' => ['Teachers', 'person-video3'], 'parent' => ['Parents', 'people-fill'], 'staff' => ['Staff', 'briefcase-fill']] as $key => [$label, $icon])
            <article class="accounts-metric accounts-tone-{{ $key }}">
                <span class="accounts-icon" aria-hidden="true"><i class="bi bi-{{ $icon }}"></i></span>
                <div>
                    <h2>{{ __($label) }}</h2>
                    <strong>{{ number_format($accountSummary[$key]) }}</strong>
                </div>
                @if($key === 'total' && $accountSummary['growth'] !== null)
                    <span class="accounts-growth" title="{{ __('Account growth over the last 30 days') }}">
                        <i class="bi bi-arrow-up" aria-hidden="true"></i>+{{ number_format($accountSummary['growth'], 1) }}%
                    </span>
                @endif
            </article>
        @endforeach
    </div>

    <section class="directory-panel panel" id="user-account-directory" aria-labelledby="user-account-results">
        <div class="panel-header visually-hidden"><h2 id="user-account-results">{{ __('Account results') }}</h2></div>
        <form class="accounts-filters" method="get" action="{{ route('modules.index', 'users') }}" data-live-filters>
            <label class="accounts-search">
                <span class="visually-hidden">{{ __('Search accounts') }}</span>
                <i class="bi bi-search" aria-hidden="true"></i>
                <input class="form-control" type="search" name="search" value="{{ request('search') }}" placeholder="{{ __('Search name, email, or ID…') }}">
            </label>
            <select class="form-select" name="filter" aria-label="{{ __('Role') }}">
                <option value="">{{ __('All roles') }}</option>
                @foreach($meta['fields']['role'] as $role)
                    <option value="{{ $role }}" @selected(request('filter') === $role)>{{ __(ucfirst($role)) }}</option>
                @endforeach
            </select>
            <div data-account-program-filter @unless($showProgram) hidden @endunless>
                <select class="form-select" name="program" aria-label="{{ __('Program') }}" @disabled(!$showProgram)>
                    <option value="">{{ __('All programs') }}</option>
                    @foreach($accountPrograms as $program)
                        <option value="{{ $program }}" @selected($showProgram && request('program') === $program)>{{ __($program === 'Japan' ? 'Japanese' : $program) }}</option>
                    @endforeach
                </select>
            </div>
            <div data-account-session-filter @unless($showProgram) hidden @endunless>
                <select class="form-select" name="session" aria-label="{{ __('Session') }}" @disabled(!$showProgram)>
                    <option value="">{{ __('All sessions') }}</option>
                    @foreach(['Morning', 'Afternoon', 'Evening'] as $session)
                        <option value="{{ $session }}" @selected($showProgram && request('session') === $session)>{{ __($session) }}</option>
                    @endforeach
                </select>
            </div>
            <div data-account-grade-filter @unless($showGrade) hidden @endunless>
                <select class="form-select" name="grade" aria-label="{{ __('Grade') }}" @disabled(!$showGrade)>
                    <option value="">{{ __('All grades') }}</option>
                    @foreach($accountGrades as $grade => $classes)
                        <option value="{{ $grade }}" data-classes="{{ $classes->toJson() }}" @selected($showGrade && request('grade') === (string) $grade)>{{ $grade }}</option>
                    @endforeach
                </select>
            </div>
            <select class="form-select" name="status" aria-label="{{ __('Status') }}">
                <option value="">{{ __('All statuses') }}</option>
                <option value="active" @selected(request('status') === 'active')>{{ __('Active') }}</option>
                <option value="inactive" @selected(request('status') === 'inactive')>{{ __('Inactive') }}</option>
            </select>
            <select class="form-select" name="order" aria-label="{{ __('Sort by') }}">
                @foreach($sortable as $field)
                    @foreach(['desc' => __('Desc'), 'asc' => __('Asc')] as $direction => $label)
                        <option value="{{ $field }}:{{ $direction }}" @selected($sortChoice === $field.':'.$direction)>
                            {{ __('Sort by: :field (:direction)', ['field' => $field === 'id' ? 'ID' : __(ucfirst($field)), 'direction' => $label]) }}
                        </option>
                    @endforeach
                @endforeach
            </select>
            <input type="hidden" name="per_page" value="{{ $records->perPage() }}" data-account-page-size>
            <button type="submit" class="btn btn-primary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>{{ __('Apply') }}</button>
            <a class="btn btn-light" href="{{ route('modules.index', 'users') }}"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>{{ __('Reset') }}</a>
            <div data-account-homeroom-filter @unless($showHomeroom) hidden @endunless>
                <input type="checkbox" class="btn-check" id="accounts-homeroom" name="homeroom" value="1" @if($canWrite) aria-keyshortcuts="Shift+Enter" aria-describedby="homeroom-manager-shortcut" @endif @checked($showHomeroom && request()->boolean('homeroom')) @disabled(!$showHomeroom)>
                <label class="btn btn-outline-primary" for="accounts-homeroom" @if($canWrite) title="Double-click to manage homeroom teachers" @endif><i class="bi bi-person-video3 me-1" aria-hidden="true"></i>{{ __('Homeroom teacher') }}</label>
            </div>
            @if($canWrite)
                <a class="btn btn-primary" href="{{ route('modules.create', 'users') }}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>{{ __('Add record') }}</a>
            @endif
        </form>

        <div class="table-responsive" role="region" aria-labelledby="user-account-results" tabindex="0">
            <table class="table accounts-table">
                <thead><tr>
                    <th scope="col"><input class="form-check-input" type="checkbox" data-account-select-all aria-label="{{ __('Select all accounts on this page') }}" @disabled($records->isEmpty())></th>
                    <th scope="col">{{ __('Profile') }}</th>
                    <th scope="col">ID</th>
                    <th scope="col">{{ __('Name') }}</th>
                    @if($showGrade)<th scope="col">{{ __('Grade') }}</th>@endif
                    <th scope="col">{{ __('Email') }}</th>
                    @if($canWrite)<th scope="col">{{ __('Password') }}</th>@endif
                    <th scope="col">{{ __('Phone') }}</th>
                    <th scope="col">{{ __('Role') }}</th>
                    <th scope="col">{{ __('Actions') }}</th>
                </tr></thead>
                <tbody>
                    @forelse($records as $record)
                        <tr>
                            <td><input class="form-check-input" type="checkbox" data-account-select aria-label="{{ __('Select :name', ['name' => $record->name]) }}"></td>
                            <td>@include('school.partials.avatar', ['person' => $record, 'avatarClass' => 'accounts-avatar', 'size' => 32])</td>
                            <td class="accounts-id">{{ $record->id }}</td>
                            <th scope="row">
                                {{ $record->name }}
                                @foreach($homerooms->get($record->id, []) as $classroom)
                                    <div class="mt-1"><span class="badge rounded-pill text-bg-info"><i class="bi bi-building me-1" aria-hidden="true"></i>{{ $classroom->display_name }}</span></div>
                                @endforeach
                            </th>
                            @if($showGrade)
                                <td>{{ $record->student?->studyClasses->pluck('grade_section')->unique()->sort(SORT_NATURAL)->join(', ') ?: __('Not enrolled') }}</td>
                            @endif
                            <td><span class="accounts-email"><i class="bi bi-envelope" aria-hidden="true"></i>{{ $record->email }}</span></td>
                            @if($canWrite)
                                <td><a class="btn btn-sm btn-light accounts-password" href="{{ route('modules.edit', ['users', $record->id]) }}#password"><i class="bi bi-lock me-1" aria-hidden="true"></i>{{ __('Change password') }}</a></td>
                            @endif
                            <td>{{ $record->phone ?: __('Not provided') }}</td>
                            <td><span class="accounts-role accounts-tone-{{ $record->role === 'administrator' ? 'staff' : $record->role }}">
                                <i class="bi bi-{{ $roleIcons[$record->role] ?? 'person' }}" aria-hidden="true"></i>{{ __(ucfirst($record->role)) }}
                            </span></td>
                            <td class="accounts-row-actions">@include('school.modules._record-actions')</td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ ($canWrite ? 9 : 8) + (int) $showGrade }}"><p class="empty-state mb-0">{{ __('No records found. Try another filter.') }}</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="p-3 accounts-footer">
            <div class="accounts-result-count">
                <i class="bi bi-list-check" aria-hidden="true"></i>
                <span>{{ __('Showing :first–:last of :total accounts', ['first' => $records->firstItem() ?? 0, 'last' => $records->lastItem() ?? 0, 'total' => number_format($records->total())]) }}</span>
                <span data-account-selection-count data-label="{{ __(':count selected') }}" class="small text-secondary" role="status" hidden></span>
            </div>
            @if($records->hasPages())
                <div class="accounts-pagination">
                    @if(!$records->onFirstPage())
                        <a class="page-link" href="{{ $records->url(1) }}" aria-label="{{ __('First page') }}">&laquo;</a>
                    @endif
                    {{ $records->onEachSide(1)->links() }}
                    @if($records->hasMorePages())
                        <a class="page-link" href="{{ $records->url($records->lastPage()) }}" aria-label="{{ __('Last page') }}">&raquo;</a>
                    @endif
                </div>
            @endif
            <form method="get" action="{{ route('modules.index', 'users') }}" class="accounts-page-size">
                @foreach(request()->only(['search', 'filter', 'program', 'session', 'grade', 'status', 'order', 'sort', 'direction', 'homeroom']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <label for="accounts-per-page">{{ __('Rows per page') }}</label>
                <select id="accounts-per-page" class="form-select" name="per_page" data-account-page-limit>
                    @foreach([50, 100] as $limit)
                        <option value="{{ $limit }}" @selected($records->perPage() === $limit)>{{ $limit }}</option>
                    @endforeach
                </select>
                <noscript><button type="submit" class="btn btn-sm btn-light">{{ __('Apply') }}</button></noscript>
            </form>
        </div>
    </section>
</div>
@if($canWrite)
    <span id="homeroom-manager-shortcut" class="visually-hidden">Double-click or press Shift+Enter to manage homeroom teachers.</span>
    <dialog id="homeroom-manager" class="panel p-4" aria-labelledby="homeroom-manager-title" data-url="{{ route('homeroom-teachers.index', request()->filled('manage_homeroom') ? ['vacancy' => request('manage_homeroom')] : []) }}" @if(request()->filled('manage_homeroom')) data-open-on-load @endif>
        <div class="d-flex justify-content-between align-items-center gap-3 mb-3">
            <h2 class="h5 mb-0" id="homeroom-manager-title">Manage Khmer homeroom teachers</h2>
            <form method="dialog"><button class="btn btn-light">Close</button></form>
        </div>
        <p class="small mb-2 homeroom-manager-status" role="status"></p>
        <div data-homeroom-content></div>
    </dialog>
    @push('scripts')
        <script src="{{ asset('js/homeroom-manager.js') }}?v={{ filemtime(public_path('js/homeroom-manager.js')) }}" defer></script>
    @endpush
@endif
@endsection
