<section class="class-record-hours schedule-settings-hours" aria-labelledby="schedule-settings-subjects">
    <div class="d-flex align-items-center flex-wrap gap-2">
        <h3 id="schedule-settings-subjects" tabindex="-1">{{ __('All subjects') }} <span>({{ $subjectNames->count() }})</span></h3>
        @if($editable)
        <details class="schedule-subject-add" name="khmer-catalog">
            <summary class="btn btn-sm btn-outline-secondary">{{ __('Add subject') }}</summary>
            <form method="post" action="{{ route('timetables.schedule-settings.subjects.store', [], false) }}"
                data-schedule-subject-form data-error="{{ __('Could not add the subject. Try again.') }}">
                @csrf
                <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                <label for="schedule-subject-name" class="form-label">{{ __('Subject name') }}</label>
                <div class="d-flex flex-wrap gap-2">
                    <input id="schedule-subject-name" name="name" class="form-control form-control-sm w-auto" maxlength="100" required>
                    <button type="submit" class="btn btn-sm btn-primary">{{ __('Save subject') }}</button>
                </div>
                <p class="text-danger mb-0" role="alert" data-subject-error></p>
            </form>
        </details>
        <details class="schedule-subject-add" name="khmer-catalog">
            <summary class="btn btn-sm btn-outline-danger">{{ __('Remove subject') }}</summary>
            <form method="post" action="{{ route('timetables.schedule-settings.subjects.remove', [], false) }}"
                data-schedule-subject-form data-remove-catalog data-error="{{ __('Could not remove subjects. Try again.') }}"
                data-success="{{ __('Selected subjects removed from the Khmer catalog.') }}">
                @csrf
                <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                <fieldset class="evening-stop-list">
                    <legend class="fs-6 mb-1">{{ __('Khmer subjects') }}</legend>
                    <label><input type="checkbox" data-select-unused @disabled($subjectNames->count() <= $assignedKeys->count())> {{ __('Select all unused subjects') }}</label>
                    <div>
                        @forelse($subjectNames as $name)
                            @php
                                $inUse = $assignedKeys->has(\Illuminate\Support\Str::lower(\Illuminate\Support\Str::squish($name)));
                            @endphp
                            <label><input type="checkbox" name="names[]" value="{{ $name }}" @disabled($inUse)>
                                {{ $name }} @if($inUse)<small class="text-secondary">{{ __('In use') }}</small>@endif
                            </label>
                        @empty
                            <span>{{ __('No subjects available.') }}</span>
                        @endforelse
                    </div>
                    <small>{{ __('Subjects assigned to grades are protected. Removing unused subjects affects the catalog across academic years.') }}</small>
                </fieldset>
                <p class="text-danger mb-0" role="alert" data-subject-error></p>
                <button type="submit" class="btn btn-sm btn-danger mt-2" disabled>{{ __('Remove selected') }} (<span>0</span>)</button>
            </form>
        </details>
        @elseif($program !== 'Khmer' && $groups)
            @php
                $subjectScopes = collect($groups)
                    ->flatMap(fn ($group) => $group['catalog']->map(fn ($name) => ['name' => $name, 'grade' => $group['grade'], 'session' => $group['session']]))
                    ->groupBy('name');
            @endphp
            @foreach(['add', 'stop'] as $operation)
                @php($bulkStop = $operation === 'stop' && $subjectScopes->isNotEmpty())
                @continue($operation === 'stop' && $subjectNames->isEmpty())
                <details class="schedule-subject-add" name="program-subject-action">
                    <summary class="btn btn-sm {{ $operation === 'stop' ? 'btn-outline-danger' : 'btn-primary' }}">
                        {{ $operation === 'add' ? __('Add subject') : __('Stop subject') }}
                    </summary>
                    <form method="post" action="{{ route('timetables.schedule-settings.program-subject', [], false) }}"
                        data-program-subject data-error="{{ __('Could not update the subject. Try again.') }}"
                        data-success="{{ $operation === 'add' ? __('Subject added. Drag it to a lesson or Weekly hours.') : __('Selected subjects stopped. Previous records are preserved.') }}">
                        @csrf
                        <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                        <input type="hidden" name="program" value="{{ $program }}">
                        <input type="hidden" name="class_days" value="{{ $week }}">
                        <input type="hidden" name="operation" value="{{ $operation }}">
                        <p class="small fw-semibold mb-2">{{ __($program) }} &middot; {{ __(ucfirst($week)) }} &middot; {{ $academicYear }}</p>
                        <div class="row g-2 align-items-end">
                            <label class="col-md-4" @if($bulkStop) hidden @endif>{{ __('Subject name') }}
                                @if($operation === 'add')
                                    <input name="name" class="form-control" maxlength="100" required>
                                @else
                                    <select class="form-select" name="name" required @disabled($bulkStop)>
                                        <option value="">{{ __('Select a subject') }}</option>
                                        @foreach($subjectNames as $name)<option>{{ $name }}</option>@endforeach
                                    </select>
                                @endif
                            </label>
                            @if($operation === 'add')
                                <input type="hidden" name="grade" value="all">
                                <input type="hidden" name="session" value="all">
                                <small>{{ __('Available to all grades and sessions. Drag to schedule lessons.') }}</small>
                            @else
                            <label class="col-md-3">{{ __('Grade') }}
                                <select class="form-select" name="grade" required>
                                    <option value="">{{ __('Choose grade') }}</option>
                                    <option value="all">{{ __('All grades') }}</option>
                                    @foreach(collect($groups)->pluck('grade')->filter()->unique()->sort() as $grade)
                                        <option value="{{ $grade }}">{{ __('Grade :grade', ['grade' => $grade]) }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <input type="hidden" name="session" value="all">
                            <strong class="col-auto">{{ __('All sessions') }}</strong>
                            @endif
                        </div>
                        @if($operation === 'stop')
                            @if($bulkStop)
                                <fieldset class="evening-stop-list mt-2" data-evening-stop>
                                    <legend class="fs-6 mb-1">{{ __('Subjects') }}</legend>
                                    <label><input type="checkbox" data-check-all> {{ __('Select all') }}</label>
                                    <div>
                                        @foreach($subjectScopes->sortKeys(SORT_NATURAL) as $name => $entries)
                                            <label><input type="checkbox" name="names[]" value="{{ $name }}"
                                                data-grades="{{ $entries->groupBy('session')->map(fn ($rows) => $rows->pluck('grade')->unique()->values())->toJson() }}"> {{ $name }}</label>
                                        @endforeach
                                    </div>
                                </fieldset>
                            @endif
                            <label class="small mt-2"><input type="checkbox" name="confirm" value="1" required>
                                {{ __('Cancel matching lessons in all sessions for the selected grade, program, academic year and week. Keep the lesson history.') }}
                            </label>
                        @endif
                        <p class="text-danger mb-0" role="alert" data-subject-error></p>
                        <button type="submit" data-single-label="{{ __('Stop subject') }}" data-bulk-label="{{ __('Stop selected') }}" @disabled($bulkStop) class="btn btn-sm mt-2 {{ $operation === 'add' ? 'btn-primary' : 'btn-danger' }}">
                            {{ $bulkStop ? __('Stop selected').' (0)' : ($operation === 'add' ? __('Create subject') : __('Stop subject')) }}
                        </button>
                    </form>
                </details>
            @endforeach
        @endif
    </div>
    @if($subjectNames->isNotEmpty())
        <ul>
            @foreach($subjectNames as $name)
                <li data-settings-subject="{{ $name }}">
                    <span class="visually-hidden" data-missing-label hidden>{{ __('Missing from weekly hours') }}</span>
                    @if($program !== 'Khmer')
                        <button type="button" class="catalog-hour-source" draggable="true" data-catalog-subject="{{ $name }}"
                            data-program="{{ $program }}" data-week="{{ $week }}" data-unavailable="{{ __('Choose a matching class with available hours or drag onto an empty period.') }}"
                            data-url="{{ route('timetables.class-records.catalog', [], false) }}" data-saving="{{ __('Saving…') }}" data-success="{{ __('Lesson scheduled.') }}"
                            title="{{ __('Drag to Weekly hours, an empty period or a weekday lesson to replace it.') }}">{{ $name }}</button>
                    @else
                        {{ $name }}
                    @endif
                </li>
            @endforeach
        </ul>
    @else
        <p class="text-secondary mb-0">{{ __('No subjects configured') }}</p>
    @endif
</section>
<p class="small text-secondary mb-2">{{ __($program) }} &middot; {{ __(ucfirst($week)) }} &middot; {{ __('Weekly hours per subject') }}</p>
@if(!$groups)
    <p class="text-secondary">{{ __('No classes for this program and week.') }}</p>
@endif
@foreach($groups as $group)
    @php($weeklyHours = $group['classHours'] ?? $group['allocations'])
    @php($headingId = 'schedule-settings-grade-'.$loop->index)
    <section class="class-record-hours schedule-settings-hours" aria-labelledby="{{ $headingId }}"
        data-period-index="{{ $group['periodIndex'] ?? '' }}"
        data-settings-owners="{{ implode(',', $group['ownerIds'] ?? [$group['owner']]) }}" data-settings-order="{{ $loop->index }}">
        <div class="d-flex align-items-center flex-wrap gap-2">
        <h3 id="{{ $headingId }}" tabindex="-1">
            @if(isset($group['heading']))
                {{ $group['heading'] }}
            @else
            {{ __('Grade :grade', ['grade' => $group['grade']]) }}
            @if($group['stream']) &middot; {{ __($group['stream']) }} @endif
            @endif
            <span class="text-secondary fw-normal">&middot; {{ __(':hours h study', ['hours' => $weeklyHours->sum()]) }}</span>
        </h3>
        @if(isset($group['owner']) && $weeklyHours->isNotEmpty())
            <a class="btn btn-sm btn-outline-secondary ms-auto" href="{{ route('timetables.lessons.create', [
                'single' => 1, 'school_class_id' => $group['owner'], 'academic_year' => $academicYear,
                'day' => $week === 'weekend' ? 'Saturday' : 'Monday',
            ]) }}">{{ __('Add lesson') }}</a>
        @endif
        @if($program !== 'Khmer' && !empty($group['catalog']) && isset($group['owner']))
            <form method="post" action="{{ route('timetables.schedule-settings.program-subject', [], false) }}"
                data-program-subject data-error="{{ __('Could not remove the class subjects. Try again.') }}"
                data-success="{{ __('All subjects removed from this class. Previous lesson records are preserved.') }}">
                @csrf
                <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                <input type="hidden" name="program" value="{{ $program }}">
                <input type="hidden" name="class_days" value="{{ $week }}">
                <input type="hidden" name="operation" value="stop">
                <input type="hidden" name="grade" value="{{ $group['grade'] }}">
                <input type="hidden" name="session" value="{{ $group['session'] }}">
                @foreach($group['catalog'] as $subjectName)
                    <input type="hidden" name="names[]" value="{{ $subjectName }}">
                @endforeach
                <input type="hidden" name="confirm" value="1">
                <button type="submit" class="btn btn-sm btn-outline-danger"
                    data-confirm="{{ __('Remove every subject and cancel its matching lessons in this class? Previous lesson records will be kept.') }}">
                    {{ __('Remove all subjects') }}
                </button>
            </form>
        @endif
        @if($group['configured'])
            <details class="schedule-subject-add">
                <summary class="btn btn-sm btn-outline-secondary">{{ __('Add subject') }}</summary>
                <form method="post" data-schedule-subject-form data-stage-transfer="{{ $group['grade'] }}:{{ $group['stream_key'] }}"
                    data-allocations="{{ $group['allocations']->toJson() }}">
                    @csrf
                    <input type="hidden" name="academic_year" value="{{ $academicYear }}">
                    <input type="hidden" name="grade" value="{{ $group['grade'] }}">
                    <input type="hidden" name="stream" value="{{ $group['stream_key'] }}">
                    <div class="d-flex align-items-end flex-wrap gap-2">
                        <label>{{ __('Take 1 hour from') }}
                            <select name="donor" class="form-select form-select-sm" required>
                                <option value="">{{ __('Choose subject') }}</option>
                                @foreach($group['allocations'] as $name => $hours)
                                    <option value="{{ $name }}">{{ $name }} ({{ $hours }})</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <p class="small mt-2 mb-1">{{ __('Click a subject to move 1 hour. Choose Save when you finish.') }}
                        <span class="text-danger">{{ __('Red: already in this grade.') }}</span>
                        <span class="schedule-subject-available">{{ __('Blue: available to add.') }}</span>
                    </p>
                    <div class="d-flex flex-wrap gap-1" aria-label="{{ __('Catalog subjects') }}">
                        @foreach($subjectNames as $name)
                            @php($assigned = $group['allocations']->keys()->contains(fn ($subject) => mb_strtolower($subject) === mb_strtolower($name)))
                            <button type="submit" name="name" value="{{ $name }}"
                                class="btn btn-sm {{ $assigned ? 'btn-outline-danger' : 'schedule-subject-available btn-outline-primary' }}"
                                data-assigned="{{ __(':subject, already in this grade', ['subject' => $name]) }}"
                                data-available="{{ __(':subject, available to add', ['subject' => $name]) }}"
                                aria-label="{{ $assigned ? __(':subject, already in this grade', ['subject' => $name]) : __(':subject, available to add', ['subject' => $name]) }}"
                                disabled>{{ $name }}</button>
                        @endforeach
                    </div>
                    <p class="text-danger mb-0" role="alert" data-subject-error></p>
                </form>
            </details>
        @endif
        </div>
        @if($weeklyHours->isNotEmpty())
            <div class="d-grid gap-1" data-allocation-rows data-hour-label="{{ __(':hours h', ['hours' => ':hours']) }}">
            @foreach($weeklyHours->groupBy(fn ($hours) => (string) $hours, preserveKeys: true)->sortKeys(SORT_NUMERIC) as $hours => $subjects)
                <div class="schedule-subject-hour-row">
                    <strong>{{ __(':hours h', ['hours' => $hours]) }}</strong>
                    <ul>
                        @foreach($subjects as $name => $allocation)
                            <li>{{ $name }}</li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
            </div>
        @else
            <p class="text-secondary mb-0">{{ __('No subject hours configured') }}</p>
        @endif
    </section>
@endforeach
