<form method="get" action="{{ route('homeroom-teachers.index') }}" class="d-flex flex-wrap gap-2 mb-3">
    <label class="visually-hidden" for="homeroom-search">Search Khmer teachers by name</label>
    <input class="form-control w-auto flex-grow-1" type="search" id="homeroom-search" name="search" value="{{ request('search') }}" maxlength="100" placeholder="Search Khmer teachers by name">
    <button class="btn btn-primary">Search</button>
    <a class="btn btn-outline-primary text-nowrap" href="{{ route('homeroom-teachers.index') }}">All Khmer teachers</a>
    <a class="btn btn-outline-primary text-nowrap" href="{{ route('homeroom-teachers.index', ['view' => 'classes']) }}" @if($showClasses) aria-current="page" @endif>All Khmer classes</a>
</form>

@if(!$showClasses && $vacancies->isNotEmpty())
    <div class="alert alert-warning">
        <strong>Find homeroom teacher</strong>
        <div class="d-flex flex-wrap gap-2 mt-2">
            @foreach($vacancies as $openClass)
                <a class="btn btn-sm btn-light" href="{{ route('homeroom-teachers.index', request()->only('search', 'teacher') + ['vacancy' => $openClass->id]) }}">{{ $openClass->display_name }}</a>
            @endforeach
        </div>
    </div>
@endif

@if($vacancy)
    <section class="panel p-3 mb-3" aria-label="Fill homeroom vacancy">
        <h3 class="h6">Find homeroom teacher · {{ $vacancy->display_name }}</h3>
        <p class="small text-secondary">Select a Khmer teacher who teaches this class and has no homeroom.</p>
        <form class="d-flex flex-wrap gap-2" method="post" action="{{ route('homeroom-teachers.update', $vacancy) }}">
            @csrf
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="expected_teacher" value="0">
            <input type="hidden" name="expected_sessions" value="0">
            @forelse($candidates as $candidate)
                <button class="btn btn-outline-primary" name="teacher_id" value="{{ $candidate->id }}" aria-label="Assign homeroom to {{ $candidate->name }}">{{ $candidate->name }}</button>
            @empty
                <p class="mb-0">No available Khmer teachers.</p>
            @endforelse
        </form>
    </section>
@endif

@if($showClasses)
    <div class="table-responsive">
        <table class="table mb-0">
            <thead><tr><th scope="col">Khmer class</th><th scope="col">Homeroom teacher</th><th scope="col">Assignment</th></tr></thead>
            <tbody>
                @forelse($allGroups as $classGroup)
                    @php
                        $classTeachers = $classGroup->homeroomTeachers();
                    @endphp
                    <tr>
                        <th scope="row">
                            {{ $classGroup->display_name }}
                            @if($classGroup->status !== 'active') <small class="text-secondary">(Inactive)</small> @endif
                        </th>
                        <td>{{ $classTeachers->pluck('name')->join(', ') ?: 'Unassigned' }}</td>
                        <td>
                            @if($classTeachers->isNotEmpty())
                                <span class="badge text-bg-success">Assigned</span>
                            @else
                                <span class="badge text-bg-danger">Unassigned</span>
                                @if($classGroup->status === 'active')
                                    <a class="btn btn-sm btn-outline-danger ms-1" href="{{ route('homeroom-teachers.index', ['view' => 'classes', 'vacancy' => $classGroup->id]) }}">Find teacher</a>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3">No Khmer classes found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@else
@if($teacher)
    <section class="panel p-3 mb-3" aria-label="Selected teacher" data-homeroom-teacher-details>
        <h3 class="h5">{{ $teacher->name }}</h3>
        @php
            $filterClasses = $assignments->has($teacher->id) && $swapTargets->isNotEmpty();
        @endphp
        <h4 class="h6">Classes taught <small class="text-secondary" data-homeroom-session-label>{{ $filterClasses ? '· 1 session' : '' }}</small></h4>
        <ul class="mb-3">
            @forelse($classes as $class)
                @php
                    $teachingCount = $classSessions[$class->class_group_id ?? $class->program.':'.$class->grade_section];
                @endphp
                <li data-teaching-sessions="{{ $teachingCount }}" @if($filterClasses && $teachingCount !== 1) hidden @endif>
                    {{ $class->label }}
                    @if($group = $groups->get($class->class_group_id))
                        <span class="text-secondary">· Homeroom: {{ $group->homeroomTeachers()->pluck('name')->join(', ') ?: 'Unassigned' }}</span>
                        @if(isset($group->homeroomAssignments()[$teacher->id]))
                            <span class="badge text-bg-primary ms-1">Current homeroom</span>
                        @endif
                    @endif
                </li>
            @empty
                <li>No teaching classes found.</li>
            @endforelse
            @if($classes->isNotEmpty())
                <li data-homeroom-no-matches @if(!$filterClasses || $classSessions->contains(1)) hidden @endif>No classes taught in the selected number of sessions.</li>
            @endif
        </ul>
        <h4 class="h6">Homeroom assignments</h4>
        @forelse($assignments->get($teacher->id, collect()) as $group)
            @php
                $ownedSessions = $group->homeroomAssignments()[$teacher->id];
                $options = $swapTargets->reject(fn ($target) => $target['group']->is($group)
                    || $target['teaching_sessions'] > $ownedSessions
                    || !$teachersByHomeroom->get($group->id)->has($target['teacher']->id));
            @endphp
            <div class="border-top py-2">
                <strong>{{ $group->display_name }}</strong>
                <span class="text-secondary ms-1">{{ $ownedSessions }} paid {{ Str::plural('session', $ownedSessions) }} · ${{ \App\Support\Money::decimal($ownedSessions * \App\Services\KhmerHomerooms::CENTS_PER_SESSION) }} this month</span>
                @if($options->isNotEmpty())
                    <p class="small text-secondary mb-1">Swap from {{ $group->display_name }} to another class.</p>
                    <form class="d-flex flex-wrap gap-2 mt-2" method="post" action="{{ route('homeroom-teachers.update', $group) }}">
                        @csrf
                        <input type="hidden" name="action" value="swap">
                        <input type="hidden" name="expected_teacher" value="{{ $teacher->id }}">
                        <input type="hidden" name="expected_sessions" value="{{ $ownedSessions }}">
                        <select class="form-select w-auto" name="sessions_to_swap" aria-label="Sessions to swap">
                            <option value="1">Swap 1 session</option>
                            <option value="2" @disabled($ownedSessions < 2)>Swap 2 sessions</option>
                        </select>
                        <select class="form-select w-auto mw-100" name="target" aria-label="Class and homeroom teacher to swap with" required>
                            <option value="" data-homeroom-target-placeholder>{{ $options->contains('teaching_sessions', 1) ? 'Choose another class taught by this teacher' : 'No eligible classes for 1 session' }}</option>
                            @foreach($options as $target)
                                <option value="{{ $target['group']->id }}:{{ $target['teacher']->id }}:{{ $target['sessions'] }}" data-swap-sessions="{{ $target['teaching_sessions'] }}" @if($target['teaching_sessions'] !== 1) hidden disabled @endif>{{ $target['group']->display_name }} · {{ $target['teacher']->name }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-outline-primary">Swap teachers</button>
                    </form>
                @else
                    <p class="small text-secondary mb-0">A swap is available when both teachers teach a subject in the class they would take over.</p>
                @endif
                <form class="d-flex flex-wrap gap-2 mt-2" method="post" action="{{ route('homeroom-teachers.update', $group) }}" data-homeroom-confirm="Stop the selected sessions and update this month's allowance?">
                    @csrf
                    <input type="hidden" name="action" value="stop">
                    <input type="hidden" name="expected_teacher" value="{{ $teacher->id }}">
                    <input type="hidden" name="expected_sessions" value="{{ $ownedSessions }}">
                    <select class="form-select w-auto" name="sessions_to_stop" aria-label="Sessions to stop" required>
                        @for($sessions = 1; $sessions <= $ownedSessions; $sessions++)
                            <option value="{{ $sessions }}">Stop {{ $sessions }} {{ Str::plural('session', $sessions) }}{{ $sessions === $ownedSessions ? ' (end assignment)' : '' }}</option>
                        @endfor
                    </select>
                    <button class="btn btn-outline-danger">Stop sessions</button>
                </form>
            </div>
        @empty
            <p class="mb-0">This teacher has no homeroom assignment.</p>
        @endforelse
    </section>
@endif

<div class="table-responsive">
    <table class="table mb-0">
        <thead><tr><th scope="col">Khmer teacher</th><th scope="col">Homeroom classes</th><th scope="col">Availability</th></tr></thead>
        <tbody>
            @forelse($teachers as $person)
                @php($teacherAssignments = $assignments->get($person->id, collect()))
                <tr>
                    <th scope="row"><a href="{{ route('homeroom-teachers.index', request()->only('search', 'vacancy') + ['teacher' => $person->id]) }}">{{ $person->name }}</a></th>
                    <td>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <span>{{ $teacherAssignments->pluck('display_name')->join(', ') ?: 'Unassigned' }}</span>
                            @if($teacherAssignments->isNotEmpty())
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('homeroom-teachers.index', request()->only('search') + ['teacher' => $person->id]) }}" aria-label="Swap homeroom for {{ $person->name }}"><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>Swap</a>
                            @endif
                        </div>
                    </td>
                    <td>
                        @if($teacherAssignments->isNotEmpty())
                            <span class="badge text-bg-warning">Busy</span>
                        @else
                            <span class="badge text-bg-success">Free</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="3">No Khmer teachers matched your search.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endif
