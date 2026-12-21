@extends('school.layout')
@section('title', 'School Timetables')
@section('content')
<link href="{{ asset('css/unified-timetable.css') }}?v={{ filemtime(public_path('css/unified-timetable.css')) }}" rel="stylesheet">
@php($isParentTimetable = auth()->user()->role === 'parent')
<div class="timetable-workspace {{ $isParentTimetable ? 'parent-timetable' : 'compact-timetable' }}">
<header class="{{ $isParentTimetable ? 'scholar-hero unified-timetable-hero' : 'timetable-page-header d-print-none' }}">
    <div class="timetable-hero-copy">
        <div class="timetable-hero-heading">
            <span class="timetable-hero-icon">
                @if(auth()->user()->role === 'parent')
                    <img src="{{ asset('images/student-timetable-calendar.png') }}" alt="">
                @else
                    <i class="bi bi-calendar-week" aria-hidden="true"></i>
                @endif
            </span>
            <div>
                <h1>{{ __('School Timetables') }}</h1>
                @unless($isParentTimetable)
                    <span class="timetable-page-timezone"><i class="bi bi-geo-alt" aria-hidden="true"></i> Asia/Phnom_Penh</span>
                @endunless
            </div>
        </div>
        @if($isParentTimetable)
            <p>{{ __('View the weekly class schedules for your linked children.') }} <span class="timetable-timezone"><i class="bi bi-geo-alt" aria-hidden="true"></i> Asia/Phnom_Penh</span></p>
        @endif
        @if($selectedChild)
            <div class="parent-timetable-child">
                @include('school.partials.avatar', ['person' => $selectedChild, 'size' => 42])
                @if($parentChildren->count() > 1)
                    <form method="get" action="{{ route('timetables.index') }}">
                        <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                        <label class="visually-hidden" for="timetable-child">{{ __('Choose a child') }}</label>
                        <select id="timetable-child" name="child" class="form-select" onchange="this.form.requestSubmit()">
                            @foreach($parentChildren as $child)
                                <option value="{{ $child->id }}" @selected($selectedChild->is($child))>{{ $child->name }}</option>
                            @endforeach
                        </select>
                        <noscript><button type="submit" class="btn btn-sm btn-outline-primary">{{ __('View schedule') }}</button></noscript>
                    </form>
                @else
                    <strong>{{ $selectedChild->name }}</strong>
                @endif
                <a class="btn btn-outline-secondary" href="{{ route('students.show', $selectedChild) }}">{{ __('View student profile') }}</a>
            </div>
        @endif
    </div>
    @if(auth()->user()->role === 'administrator')
        <div class="timetable-header-actions">
            <details class="timetable-tools-menu">
                <summary class="btn btn-outline-secondary">{{ __('Timetable tools') }}</summary>
                <div class="timetable-tools-links">
                    <a href="{{ route('timetables.diagnostics') }}">{{ __('Diagnostics & Khmer replacement') }}</a>
                    <a href="{{ route('timetables.rooms.review') }}">{{ __('Review physical room assignments') }}</a>
                    <a href="{{ route('khmer-curriculum.index') }}">{{ __('Khmer subjects and study streams') }}</a>
                </div>
            </details>
            <a class="btn btn-primary" href="{{ route('timetables.lessons.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i> {{ __('Add lesson') }}</a>
        </div>
    @endif
</header>
<div id="timetable-schedule" data-schedule-display="weekly">
    @include('school.timetables._schedule')
</div>
<p id="timetable-filter-status" class="text-danger" role="status"></p>
@if($parentSchedule)<p id="parent-timetable-action-status" class="small mb-0" role="status"></p>@endif
@if(auth()->user()->role === 'administrator')
    <div class="modal fade" id="edit-teacher-sessions" tabindex="-1" aria-labelledby="edit-teacher-sessions-title" aria-hidden="true"
        data-url="{{ route('timetables.teacher-sessions', [], false) }}" data-csrf="{{ csrf_token() }}"
        data-loading="{{ __('Loading teachers…') }}" data-error="{{ __('Could not load teachers. Close and reopen the window to try again.') }}"
        data-save-error="{{ __('Could not save the assignment. Try again.') }}" data-saved="{{ __('Teacher assignments saved.') }}">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="edit-teacher-sessions-title">{{ __('Edit teacher') }}</h2>
                    <button type="button" class="btn btn-outline-secondary teacher-sessions-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="modal-body">
                    <p class="small" data-teacher-session-status role="status"></p>
                    <div data-teacher-session-content></div>
                </div>
            </div>
        </div>
    </div>
    @include('school.timetables._reset-dialogs')
    <dialog id="class-records-dialog" class="class-records-dialog" data-url="{{ route('timetables.class-records') }}" data-loading="{{ __('Loading schedule records…') }}" data-error="{{ __('Could not load schedule records. Try again.') }}" aria-labelledby="class-records-title">
        <header>
            <div class="class-records-header-actions">
                <h2 id="class-records-title">{{ __('Class schedule records') }}</h2>
                <details class="timetable-calendar-actions">
                    <summary><i class="bi bi-gear" aria-hidden="true"></i> {{ __('Schedule actions') }} <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                    <div class="timetable-calendar-action-panel">
                        @include('school.timetables._reset-controls', ['selected' => null, 'allowClassReset' => true])
                    </div>
                </details>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-open-schedule-settings aria-haspopup="dialog">
                    <i class="bi bi-clock" aria-hidden="true"></i> {{ __('Schedule settings') }}
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-open-subject-teachers aria-haspopup="dialog" aria-controls="class-subject-teachers" aria-expanded="false">
                    <i class="bi bi-people" aria-hidden="true"></i> {{ __('Subject teachers') }}
                </button>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-undo-class-step disabled hidden
                    aria-label="{{ __('Undo last lesson change') }}" title="{{ __('Undo last lesson change') }}">
                    <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                </button>
                <form method="dialog"><button class="btn-close" aria-label="{{ __('Close') }}"></button></form>
            </div>
        </header>
        <p class="small mb-0" data-record-status role="status" data-action-error="{{ __('Could not confirm the schedule change. Check the schedule before trying again.') }}"></p>
        <div data-record-content></div>
        <dialog id="class-subject-teachers" class="class-records-dialog class-subject-teachers" aria-labelledby="class-subject-teachers-title"
            data-url="{{ route('timetables.teacher-sessions', [], false) }}" data-csrf="{{ csrf_token() }}"
            data-lesson-assigned="{{ __('Teacher assigned to this lesson.') }}"
            data-choose-lesson="{{ __('Click an unassigned lesson in Class schedule records to choose its time.') }}"
            data-loading="{{ __('Loading teachers…') }}" data-error="{{ __('Could not load teachers. Try again.') }}"
            data-save-error="{{ __('Could not save the assignment. Try again.') }}" data-saved="{{ __('Teacher assignments saved.') }}">
            <header>
                <div class="class-records-header-actions">
                    <h2 id="class-subject-teachers-title">{{ __('Subject teachers') }}</h2>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-edit-subject-teachers
                            aria-controls="edit-teacher-sessions" aria-haspopup="dialog" aria-expanded="false">
                        <i class="bi bi-pencil-square me-1" aria-hidden="true"></i>{{ __('Edit teacher') }}
                    </button>
                </div>
                <form method="dialog"><button class="btn-close" aria-label="{{ __('Close') }}"></button></form>
            </header>
            <div data-record-content>
                <label class="form-label w-100">{{ __('Subject') }}
                    <select class="form-select" data-subject-teacher-choice data-placeholder="{{ __('Choose subject') }}"></select>
                </label>
                <p class="small" data-teacher-session-status role="status"></p>
                <div data-teacher-session-content></div>
            </div>
        </dialog>
    <dialog id="class-draft-teacher-picker" class="class-records-dialog class-draft-teacher-picker" aria-labelledby="class-draft-teacher-title"
        data-loading="{{ __('Finding teachers…') }}" data-empty="{{ __('No teachers match these filters.') }}"
        data-free="{{ __('Free time') }}" data-busy="{{ __('Busy') }}" data-unavailable="{{ __('Unavailable') }}"
        data-select="{{ __('Assign') }}" data-current="{{ __('Assigned') }}">
        <header>
            <h2 id="class-draft-teacher-title">{{ __('Choose teacher') }}</h2>
            <form method="dialog"><button class="btn-close" aria-label="{{ __('Close') }}"></button></form>
        </header>
        <div data-record-content>
            <p class="small text-secondary mb-2" data-teacher-slot-heading></p>
            <div class="row g-2 mb-3">
                <label class="col-sm">{{ __('Search teacher') }} <input type="search" class="form-control" data-draft-teacher-search></label>
                <label class="col-sm">{{ __('Program') }}
                    <select class="form-select" data-draft-teacher-program>
                        <option value="">{{ __('All programs') }}</option>
                        @foreach(\App\Models\Program::names() as $program)<option value="{{ $program }}">{{ __($program) }}</option>@endforeach
                    </select>
                </label>
                <label class="col-sm">{{ __('Session') }}
                    <select class="form-select" data-draft-teacher-session>
                        <option value="">{{ __('All sessions') }}</option>
                        @foreach(['Morning', 'Afternoon', 'Evening'] as $session)<option value="{{ $session }}">{{ __($session) }}</option>@endforeach
                    </select>
                </label>
            </div>
            <p class="small mb-2" data-draft-teacher-status role="status"></p>
            <ul class="list-group" data-draft-teachers></ul>
            <button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-clear-draft-teacher hidden>{{ __('Remove teacher') }}</button>
        </div>
    </dialog>
    </dialog>
    <dialog id="schedule-settings-dialog" class="class-records-dialog schedule-settings-dialog" aria-labelledby="schedule-settings-title"
        data-url="{{ route('timetables.schedule-settings', [], false) }}"
        data-loading="{{ __('Loading weekly subject hours…') }}"
        data-error="{{ __('Could not load weekly subject hours. Close and reopen the window to try again.') }}">
        <header>
            <h2 id="schedule-settings-title">{{ __('Schedule settings') }}</h2>
            <div class="d-flex align-items-center gap-2">
                <form method="post" action="{{ route('timetables.schedule-settings.restore-hours', [], false) }}" data-schedule-subject-form
                    data-restore-confirm="{{ __('Restore the original 20-hour subject allocations for every grade and stream? This replaces custom hour allocations.') }}"
                    data-error="{{ __('Could not restore the original hours. Try again.') }}"
                    data-success="{{ __('Original subject hours restored.') }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('Restore original hours') }}</button>
                </form>
                <form method="dialog"><button class="btn-close" aria-label="{{ __('Close') }}"></button></form>
            </div>
        </header>
        <div data-record-content>
            <fieldset class="d-flex gap-2 p-2 rounded-3 mb-2 bg-body-tertiary" data-settings-filters>
                <label class="flex-fill small fw-semibold">{{ __('Program') }}
                    <select class="form-select mt-1" name="program">
                        @foreach(\App\Models\Program::names() as $programName)
                            <option value="{{ $programName }}">{{ __($programName) }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="flex-fill small fw-semibold">{{ __('Week') }}
                    <select class="form-select mt-1" name="class_days">
                        <option value="weekday">{{ __('Weekday') }}</option>
                        <option value="weekend">{{ __('Weekend') }}</option>
                    </select>
                </label>
            </fieldset>
            <p class="small mb-0" data-schedule-settings-status role="status"></p>
            <div data-schedule-settings-content></div>
        </div>
        <footer class="d-flex justify-content-end align-items-center flex-wrap gap-2 pt-2">
            <p class="small mb-0 me-auto" role="status" data-pending-schedule-edits
                data-pending="{{ __('Unsaved subject hour changes') }}"></p>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-cancel-schedule-edits>{{ __('Cancel') }}</button>
            <form method="post" action="{{ route('timetables.schedule-settings.save-hours', [], false) }}" data-save-schedule-edits
                data-error="{{ __('Could not save subject hours. Try again.') }}">
                @csrf
                <button type="submit" class="btn btn-sm btn-primary" disabled>{{ __('Save') }}</button>
            </form>
        </footer>
    </dialog>
    <dialog id="teacher-slot-dialog" class="panel p-4 border" data-options-url="{{ route('timetables.teacher-slot-options') }}" data-csrf="{{ csrf_token() }}" aria-labelledby="teacher-slot-title">
        <header class="d-flex align-items-start justify-content-between gap-3">
            <div><h2 class="h5" id="teacher-slot-title">{{ __('Find classes for this slot') }}</h2><p class="text-secondary" data-slot-heading></p></div>
            <form method="dialog"><button type="submit" class="btn-close" aria-label="{{ __('Close') }}"></button></form>
        </header>
        <label for="teacher-slot-subject" class="form-label">{{ __('Teacher’s subject') }}</label>
        <select id="teacher-slot-subject" class="form-select"></select>
        <p class="small text-secondary mt-3" data-slot-status role="status"></p>
        <ul class="list-group" data-slot-results></ul>
    </dialog>
    <dialog id="teacher-replacement-dialog" class="teacher-replacement-dialog" aria-labelledby="teacher-replacement-title" aria-describedby="teacher-replacement-description">
        <form method="dialog">
            <header class="teacher-replacement-header">
                <span class="teacher-replacement-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="7" r="3"/><path d="M2 20v-2a4 4 0 0 1 4-4h4m5-8h7m-3-3 3 3-3 3m3 7h-7m3-3-3 3 3 3"/></svg>
                </span>
                <div>
                    <h2 id="teacher-replacement-title">{{ __('Replace Teacher') }}</h2>
                    <p id="teacher-replacement-description">{{ __('Review the new assignment before updating the timetable.') }}</p>
                </div>
                <button type="submit" value="cancel" class="teacher-replacement-close" data-replacement-close aria-label="{{ __('Close') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m18 6-12 12M6 6l12 12"/></svg>
                </button>
            </header>
            <dl class="teacher-replacement-details">
                <div><dt>{{ __('Current teacher(s)') }}</dt><dd data-replacement-current data-unassigned="{{ __('No teacher assigned') }}"></dd></div>
                <div><dt>{{ __('New teacher') }}</dt><dd data-replacement-teacher></dd></div>
                <div><dt>{{ __('Class') }}</dt><dd data-replacement-class></dd></div>
                <div><dt>{{ __('Subject') }}</dt><dd data-replacement-subject></dd></div>
                <div><dt>{{ __('Academic year') }}</dt><dd data-replacement-year></dd></div>
                <div><dt>{{ __('Weekday lessons to update') }}</dt><dd data-replacement-count></dd></div>
            </dl>
            <section class="teacher-replacement-progress" data-replacement-progress hidden>
                <div class="teacher-replacement-scene" aria-hidden="true">
                    <img src="{{ asset('images/teacher-replacement-desk.webp') }}" width="1200" height="800" decoding="async" alt="">
                    <div class="teacher-replacement-scene-motion"><span></span><span></span><span></span></div>
                    <div class="teacher-replacement-platform">
                        <svg class="teacher-replacement-ring" viewBox="0 0 260 260">
                            <defs><linearGradient id="teacher-replacement-ring-gradient"><stop offset="0"/><stop offset="1"/></linearGradient></defs>
                            <circle cx="130" cy="130" r="122"/>
                            <circle cx="130" cy="130" r="122" pathLength="100"/>
                        </svg>
                    </div>
                    <div class="teacher-replacement-swap">
                        <svg viewBox="0 0 180 104" fill="none" aria-hidden="true">
                            <path class="swap-arrow swap-from" d="M59 24c14-17 48-21 65-4m-4-13 4 13-14 1"/>
                            <path class="swap-arrow swap-to" d="M121 80c-14 17-48 21-65 4m4 13-4-13 14-1"/>
                            <g class="swap-from"><circle class="swap-disc" cx="38" cy="52" r="31"/><circle cx="38" cy="44" r="8"/><path d="M23 66c0-8 6-13 15-13s15 5 15 13v4H23Z"/></g>
                            <g class="swap-to"><circle class="swap-disc" cx="142" cy="52" r="31"/><circle cx="142" cy="44" r="8"/><path d="M127 66c0-8 6-13 15-13s15 5 15 13v4h-30Z"/></g>
                        </svg>
                    </div>
                    <div class="teacher-replacement-feedback"><i class="bi bi-check-lg"></i><i class="bi bi-exclamation-triangle"></i></div>
                </div>
                <div class="teacher-replacement-progress-copy">
                    <h3 data-replacement-progress-title tabindex="-1">{{ __('Updating Timetable…') }}</h3>
                    <p role="status" data-replacement-progress-message></p>
                    <div class="teacher-replacement-track" data-replacement-track role="progressbar" aria-label="{{ __('Updating timetable') }}"><span></span></div>
                </div>
            </section>
            <footer class="teacher-replacement-actions">
                <button type="submit" value="cancel" class="btn btn-outline-secondary" autofocus>{{ __('Cancel') }}</button>
                <button type="submit" value="replace" class="btn btn-primary">{{ __('Confirm replacement') }}</button>
            </footer>
            <footer class="teacher-replacement-actions" data-replacement-recovery hidden>
                <button type="submit" value="cancel" class="btn btn-outline-secondary">{{ __('Close') }}</button>
                <button type="submit" value="refresh" class="btn btn-primary">{{ __('Retry refresh') }}</button>
            </footer>
        </form>
    </dialog>
@endif
</div>
@endsection
@push('scripts')
@if(auth()->user()->role === 'administrator')
    <script src="{{ asset('js/timetable-teacher-sessions.js') }}?v={{ filemtime(public_path('js/timetable-teacher-sessions.js')) }}" defer></script>
    <script src="{{ asset('js/timetable-class-records.js') }}?v={{ filemtime(public_path('js/timetable-class-records.js')) }}" defer></script>
    <script src="{{ asset('js/teacher-slot-options.js') }}?v={{ filemtime(public_path('js/teacher-slot-options.js')) }}" defer></script>
@endif
<script>
(() => {
    const schedule = document.getElementById('timetable-schedule');
    const status = document.getElementById('timetable-filter-status');
    const dataUrl = @json(route('timetables.data'));
    let pending;
    let refresh;
    let nameSearchTimer;
    const teacherLists = new WeakMap();

    function displayedScheduleQuery() {
        const form = schedule.querySelector('.timetable-filters');
        return form ? new URLSearchParams(new FormData(form)).toString() : window.location.search.slice(1);
    }

    async function loadSchedule(url, field, timeoutMs) {
        window.clearTimeout(nameSearchTimer);
        nameSearchTimer = undefined;
        pending?.abort();
        refresh?.abort();
        const request = new AbortController();
        const timeout = timeoutMs && window.setTimeout(() => request.abort(), timeoutMs);
        pending = request;
        schedule.setAttribute('aria-busy', 'true');
        status.textContent = '';

        try {
            const endpoint = new URL(dataUrl);
            endpoint.search = url.search;
            endpoint.searchParams.set('fragment', '1');
            const response = await fetch(endpoint, {
                headers: { Accept: 'application/json' },
                signal: request.signal,
            });
            if (!response.ok) throw new Error();
            const { html } = await response.json();
            if (request.signal.aborted || !schedule.isConnected) return false;

            const restoreFocus = field && document.activeElement === field;
            const filterSelector = field?.form?.matches('[data-parent-cohort]') ? '[data-parent-cohort]' : '.timetable-filters';
            const searchInput = schedule.querySelector('.timetable-filters input[type="search"]');
            const preserveSearch = searchInput && url.searchParams.get(searchInput.name) === searchInput.value;
            const searchHadFocus = preserveSearch && document.activeElement === searchInput;
            const selection = searchHadFocus ? [searchInput.selectionStart, searchInput.selectionEnd, searchInput.selectionDirection] : null;
            schedule.innerHTML = html;
            const nextSearch = schedule.querySelector('.timetable-filters input[type="search"]');
            if (preserveSearch && nextSearch?.name === searchInput.name) {
                nextSearch.value = searchInput.value;
                if (field === searchInput && teacherLists.has(field)) {
                    teacherLists.set(nextSearch, teacherLists.get(field));
                }
            }
            history.replaceState(history.state, '', url);
            if (selection && nextSearch) {
                nextSearch.focus({ preventScroll: true });
                nextSearch.setSelectionRange(...selection);
            } else if (restoreFocus && field.matches('a')) {
                const replacement = [...schedule.querySelectorAll('.timetable-view-tabs a, [data-teacher-session-menu] a')]
                    .find(link => link.href === field.href);
                const sessionButton = field.closest('[data-teacher-session-menu]') && schedule.querySelector('#teacher-session-button');
                (sessionButton || replacement?.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]') || replacement)?.focus({ preventScroll: true });
            } else if (restoreFocus) {
                schedule.querySelector(filterSelector)?.elements.namedItem(field.name)?.focus();
            }
            syncDisplay();
            return true;
        } catch (error) {
            if (!request.signal.aborted) {
                status.textContent = @json(__('Could not load the schedule. Change a filter to try again.'));
            }
            return false;
        } finally {
            window.clearTimeout(timeout);
            if (pending === request) {
                pending = null;
                schedule.removeAttribute('aria-busy');
            }
        }
    }

    schedule.addEventListener('teacher-replacement-refresh', event => {
        event.detail.resolve(loadSchedule(new URL(window.location.href), null, 30000));
    });
    schedule.addEventListener('class-records-refresh', event => {
        loadSchedule(event.detail.url, null, 30000);
    });

    function applyFilters(form, field) {
        if (!form.reportValidity()) return;
        const filters = new URLSearchParams(new FormData(form));
        if (field?.name === 'class_days' && field.value === 'weekend') {
            filters.delete('subject');
        }
        if (field?.name === 'program') {
            for (const name of ['teacher', 'class', 'classroom', 'session', 'grade', 'subject']) filters.delete(name);
        }
        if (field?.name === 'subject') {
            filters.delete('teacher');
            @if($teacherId)
            filters.delete('classroom');
            @endif
        }

        const url = new URL(form.action);
        url.search = filters.toString();
        loadSchedule(url, field);
    }

    function filterUnassignedTeachers(event) {
        if (!event.target.matches('[data-unassigned-search], [data-unassigned-program], [data-unassigned-session]')) return;

        const modal = event.target.closest('#unassigned-teachers');
        const search = modal.querySelector('[data-unassigned-search]').value.trim().toLocaleLowerCase();
        const program = modal.querySelector('[data-unassigned-program]').value;
        const session = filterTimetableEveningOptions(modal.querySelector('[data-unassigned-session]'), program);
        let hasMatch = false;

        for (const row of modal.querySelectorAll('[data-unassigned-teacher]')) {
            const programs = JSON.parse(row.dataset.programs);
            const sessions = Object.entries(JSON.parse(row.dataset.sessions))
                .concat(Object.entries(JSON.parse(row.dataset.weekendSessions)));
            const matchesSession = session === 'unset' ? sessions.length === 0 : sessions.some(([slot, assignment]) => {
                const name = slot.startsWith('evening_') ? 'Evening' : slot;
                return (name === session || slot === session.toLowerCase().replace(' ', '_')) && (!program || assignment.program === program);
            });
            row.hidden = !row.cells[0].textContent.toLocaleLowerCase().includes(search)
                || (program !== '' && !programs.includes(program))
                || (session !== '' && !matchesSession);
            hasMatch ||= !row.hidden;
        }

        modal.querySelector('[data-unassigned-empty]').hidden = hasMatch;
    }

    schedule.addEventListener('input', filterUnassignedTeachers);
    schedule.addEventListener('change', filterUnassignedTeachers);

    function previewTeachers(field) {
        const select = field.form.elements.namedItem('teacher');
        if (!select) return false;
        const term = field.value.trim().toLowerCase();
        // A filtered deep link only has enough options for narrower searches.
        if (!teacherLists.has(field)) {
            teacherLists.set(field, {
                term: field.defaultValue.trim().toLowerCase(),
                options: [...select.querySelectorAll('option[data-name]')],
            });
        }
        const list = teacherLists.get(field);
        if (!term.includes(list.term)) {
            teacherLists.delete(field);
            select.selectedIndex = -1;
            return false;
        }
        const matches = list.options.filter(option => option.dataset.name.toLowerCase().includes(term));
        const chosen = matches.find(option => option.value === select.dataset.current)
            || matches.find(option => option.hasAttribute('data-scheduled')) || matches[0];
        if (!chosen) {
            const empty = new Option(@json(__('No matching teachers')), '');
            empty.disabled = true;
            select.replaceChildren(empty);
            return false;
        }
        select.replaceChildren(...matches);
        select.value = chosen.value;
        return chosen.value === select.dataset.current;
    }

    function queueNameSearch(event) {
        const field = event.target;
        if (!field.matches('.timetable-filters :is([name="teacher_search"], [name="student_search"])')) return;
        pending?.abort();
        refresh?.abort();
        window.clearTimeout(nameSearchTimer);
        nameSearchTimer = undefined;
        if (event.isComposing) return;
        if (field.name === 'student_search') {
            const matches = field.form.querySelector('#student-matches');
            matches.replaceChildren();
            matches.hidden = true;
        }
        const alreadyDisplayed = field.name === 'teacher_search' && previewTeachers(field);
        if (alreadyDisplayed && !pending && !status.textContent) {
            const url = new URL(field.form.action);
            url.search = displayedScheduleQuery();
            history.replaceState(history.state, '', url);
            return;
        }
        nameSearchTimer = window.setTimeout(() => {
            nameSearchTimer = undefined;
            if (field.form) applyFilters(field.form, field);
        }, 120);
    }
    schedule.addEventListener('input', queueNameSearch);
    schedule.addEventListener('compositionend', queueNameSearch);

    schedule.addEventListener('change', event => {
        const field = event.target;
        if (field.name === 'teacher_search' || field.name === 'student_search') return;
        if (field.form?.matches('.timetable-filters, [data-parent-cohort]')) applyFilters(field.form, field);
    });

    schedule.addEventListener('submit', event => {
        if (!event.target.matches('.timetable-filters, [data-parent-cohort]')) return;
        event.preventDefault();
        applyFilters(event.target, document.activeElement);
    });

    function syncDisplay() {
        schedule.querySelectorAll('[data-schedule-display-option]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.scheduleDisplayOption === schedule.dataset.scheduleDisplay));
        });
    }

    async function exportParentSchedule(download) {
        const actionStatus = document.getElementById('parent-timetable-action-status');
        const rows = [...schedule.querySelectorAll('[data-parent-export]')].map(lesson => JSON.parse(lesson.dataset.parentExport));
        if (!rows.length) {
            actionStatus.textContent = @json(__('There are no lessons to export.'));
            return;
        }
        rows.unshift({{ \Illuminate\Support\Js::from([__('Day'), __('Start'), __('End'), __('Subject'), __('Teacher'), __('Classroom')]) }});
        if (!download) {
            try {
                await navigator.clipboard.writeText(rows.map(row => row.join('\t')).join('\n'));
                actionStatus.textContent = @json(__('Schedule copied.'));
            } catch {
                actionStatus.textContent = @json(__('Could not copy the schedule. You can export it as CSV.'));
            }
            return;
        }
        const csvCell = value => {
            const cell = String(value ?? '');
            const safe = /^\s*[=+@-]|^[\t\r\n]/.test(cell) ? "'" + cell : cell;
            return '"' + safe.replaceAll('"', '""') + '"';
        };
        const csv = rows.map(row => row.map(csvCell).join(',')).join('\r\n');
        const url = URL.createObjectURL(new Blob(['\uFEFF', csv], {type: 'text/csv;charset=utf-8'}));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'school-timetable.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
        actionStatus.textContent = @json(__('Schedule exported.'));
    }

    schedule.addEventListener('click', event => {
        const exportButton = event.target.closest('[data-copy-parent-schedule], [data-download-parent-schedule]');
        if (exportButton) {
            exportParentSchedule(exportButton.hasAttribute('data-download-parent-schedule'));
            return;
        }
        const display = event.target.closest('[data-schedule-display-option]');
        if (display) {
            schedule.dataset.scheduleDisplay = display.dataset.scheduleDisplayOption;
            syncDisplay();
            return;
        }
        const link = event.target.closest('.timetable-view-tabs a, [data-teacher-session-menu] a');
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const url = new URL(link.href);
        const teacherSearch = link.closest('[data-teacher-session-menu]')?.closest('form')?.elements.namedItem('teacher_search');
        if (teacherSearch) url.searchParams.set('teacher_search', teacherSearch.value);
        loadSchedule(url, link);
    });

    setInterval(async () => {
        if (!schedule.isConnected || document.hidden || pending || refresh || nameSearchTimer) return;
        const request = new AbortController();
        refresh = request;
        try {
            const url = new URL(dataUrl);
            const query = displayedScheduleQuery();
            url.search = query;
            url.searchParams.set('fragment', '1');
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: request.signal,
            });
            if (!response.ok) return;
            const { html } = await response.json();
            if (request.signal.aborted || pending || query !== displayedScheduleQuery()) return;
            const shared = document.getElementById('shared-timetable');
            const fragment = document.createElement('template');
            fragment.innerHTML = html;
            const nextFilters = fragment.content.querySelector('.timetable-filters');
            if (nextFilters && new URLSearchParams(new FormData(nextFilters)).toString() !== query) return;
            const scrollLeft = shared.querySelector('.timetable-scroll')?.scrollLeft ?? 0;
            for (const selector of ['[data-parent-timetable-metrics]', '#shared-timetable', '[data-parent-timetable-side]', '[data-parent-timetable-updated]', '[data-parent-timetable-legend]']) {
                const next = fragment.content.querySelector(selector);
                if (next) schedule.querySelector(selector)?.replaceWith(next);
            }
            const scroller = schedule.querySelector('.timetable-scroll');
            if (scroller) scroller.scrollLeft = scrollLeft;
            const details = schedule.querySelector('.timetable-schedule-details');
            const nextDetails = fragment.content.querySelector('.timetable-schedule-details');
            if (details && nextDetails && !details.contains(document.activeElement)) details.replaceWith(nextDetails);
        } catch {
            // The next interval will retry.
        } finally {
            refresh = null;
        }
    }, 30000);
})();
</script>
@endpush
