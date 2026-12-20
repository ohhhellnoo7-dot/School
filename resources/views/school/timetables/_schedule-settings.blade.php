<section class="class-record-hours schedule-settings-hours" aria-labelledby="schedule-settings-subjects">
    <div class="d-flex align-items-center flex-wrap gap-2">
        <h3 id="schedule-settings-subjects" tabindex="-1">{{ __('All subjects') }} <span>({{ $subjectNames->count() }})</span></h3>
        @if($editable)
        <details class="schedule-subject-add">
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
        @endif
    </div>
    @if($subjectNames->isNotEmpty())
        <ul>
            @foreach($subjectNames as $name)
                <li>{{ $name }}</li>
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
    @php($headingId = 'schedule-settings-grade-'.$loop->index)
    <section class="class-record-hours schedule-settings-hours" aria-labelledby="{{ $headingId }}">
        <div class="d-flex align-items-center flex-wrap gap-2">
        <h3 id="{{ $headingId }}" tabindex="-1">
            @if(isset($group['heading']))
                {{ $group['heading'] }}
            @else
            {{ __('Grade :grade', ['grade' => $group['grade']]) }}
            @if($group['stream']) &middot; {{ __($group['stream']) }} @endif
            @endif
            <span class="text-secondary fw-normal">&middot; {{ __(':hours h study', ['hours' => $group['allocations']->sum()]) }}</span>
        </h3>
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
        @if($group['allocations']->isNotEmpty())
            <div class="d-grid gap-1" data-allocation-rows data-hour-label="{{ __(':hours h', ['hours' => ':hours']) }}">
            @foreach($group['allocations']->groupBy(fn ($hours) => (string) $hours, preserveKeys: true)->sortKeys(SORT_NUMERIC) as $hours => $subjects)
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
