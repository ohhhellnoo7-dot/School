@php
    $edit = $editing?->exists;
    $scoreYears = \App\Support\AcademicYear::scoreYears();
    $scoreYear = old('score_year', $editing?->score_month?->year ?? now(config('classrooms.timezone'))->year);
    $scoreNumber = old('score_number', $editing?->score_month?->format('m'));
    if ($editing?->score_month && !in_array($editing->score_month->year, $scoreYears)) {
        $scoreYears[] = $editing->score_month->year;
        sort($scoreYears);
    }
    $options = $subjects->flatten(1)->sortBy('name');
    $programs = $options->pluck('schoolClass.program')->concat(auth()->user()->teachingPrograms())->unique()->sort();
    $selected = $options->firstWhere('id', old('subject_id', $editing?->subject_id)) ?? $options->first();
    $options = $options->sortByDesc(fn ($item) => $item->is($selected))
        ->unique(fn ($item) => $item->school_class_id.'|'.($item->schoolClass->program === 'Khmer' ? $item->name : ''))->sortBy('name');
    $multipleClasses = $subjects->count() > 1 || $programs->count() > 1;
    $allClasses = old('subject_id') === 'all';
    if ($allClasses) {
        $selected = $options->where('schoolClass.program', old('program', $programs->first()))
            ->when(old('subject_name'), fn ($items) => $items->where('name', old('subject_name')))->first() ?? $selected;
    }
    $khmer = $selected?->schoolClass->program === 'Khmer';
    $team = old('mode', $editing?->team_size ? 'team' : 'individual') === 'team';
@endphp
<dialog id="aw-dialog" class="aw" aria-labelledby="aw-title" data-open="{{ $editing || old('mode') ? 1 : 0 }}" data-return="{{ $editing ? route('modules.index', 'assignments') : '' }}">
    <form method="post" action="{{ $edit ? route('modules.update', ['assignments', $editing]) : route('modules.store', 'assignments') }}">
        @csrf
        @if($edit) @method('PUT') @endif
        <div class="aw-bar">
            <h2 id="aw-title">{{ $edit ? 'Edit assignment' : 'Create assignment' }}</h2>
            <button type="button" data-close class="btn btn-light" aria-label="Close"><i class="bi bi-x-lg"></i></button>
        </div>
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
        @if($programs->count() > 1)
            <label>Program
                <select id="aw-program" class="form-select" name="program" required>
                    @foreach($programs as $program)
                        <option value="{{ $program }}" @selected(($selected?->schoolClass->program ?? auth()->user()->program) === $program)>{{ $program }}</option>
                    @endforeach
                </select>
            </label>
            <p id="aw-unavailable" class="alert alert-info mb-0" role="status" hidden></p>
        @endif
        <div class="aw-fields" id="aw-targets">
            @if($multipleClasses || $khmer)
            <label id="aw-subject-label" @if(!$khmer) hidden @endif>Subject
                <select id="aw-subject" class="form-select" name="{{ $multipleClasses ? 'subject_name' : 'subject_id' }}" @disabled(!$khmer) required>
                    @foreach($options->where('schoolClass.program', 'Khmer')->uniqueStrict('name') as $subject)
                        <option value="{{ $multipleClasses ? $subject->name : $subject->id }}" @selected($selected->name === $subject->name)>{{ $subject->name }}</option>
                    @endforeach
                </select>
            </label>
            @else
                <input type="hidden" name="subject_id" value="{{ $selected->id }}">
            @endif
            @if($multipleClasses)
                <label id="aw-class-label">Class
                    <select id="aw-class" class="form-select" name="subject_id" required>
                        <option value="all" @selected($allClasses)>All classes</option>
                        @foreach($options as $subject)
                            <option value="{{ $subject->id }}" data-program="{{ $subject->schoolClass->program }}" data-subject="{{ $subject->schoolClass->program === 'Khmer' ? $subject->name : '' }}" data-class="{{ $subject->school_class_id }}" @selected(!$allClasses && $selected->is($subject)) @disabled(!$selected->is($subject))>{{ $subject->schoolClass->label }}</option>
                        @endforeach
                    </select>
                    <strong id="aw-single-class" class="mt-2" hidden></strong>
                </label>
            @else
                <div>Class<strong class="d-block mt-2">{{ $selected->schoolClass->label }}</strong></div>
            @endif
        </div>
        <label>Assignment title
            <input class="form-control" name="title" value="{{ old('title', $editing?->title) }}" maxlength="255" required placeholder="e.g. A story about our community">
        </label>
        <label>Requirements
            <textarea class="form-control" rows="5" name="description" required maxlength="10000" placeholder="Explain what to do, what to submit and how you will assess it.">{{ old('description', $editing?->description) }}</textarea>
        </label>
        <div class="aw-fields">
            <label>Due date<input type="date" class="form-control" name="due_date" required value="{{ old('due_date', $editing?->due_date?->toDateString()) }}"></label>
            <label>Due time<input type="time" class="form-control" name="due_time" required value="{{ old('due_time', $editing?->due_time ? substr($editing->due_time, 0, 5) : '23:59') }}"></label>
        </div>
        <div class="aw-fields">
            <label>Score month (optional)
                <select class="form-select" name="score_number">
                    <option value="">Use class rules</option>
                    @foreach(range(1, 12) as $number)
                        <option value="{{ sprintf('%02d', $number) }}" @selected($scoreNumber == $number)>{{ date('F', mktime(0, 0, 0, $number, 1)) }}</option>
                    @endforeach
                </select>
            </label>
            <label>Score year
                <select class="form-select" name="score_year">
                    @foreach($scoreYears as $choice)
                        <option value="{{ $choice }}" @selected($scoreYear == $choice)>{{ $choice }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <label>Term (optional)<input class="form-control" name="term" maxlength="50" value="{{ old('term', $editing?->term) }}"></label>
        <fieldset>
            <legend class="fs-6 fw-bold">Work format</legend>
            <div class="aw-fields">
                <label class="aw-choice"><input type="radio" name="mode" value="individual" @checked(!$team)> <i class="bi bi-person"></i> Individual</label>
                <label class="aw-choice"><input type="radio" name="mode" value="team" @checked($team)> <i class="bi bi-people"></i> Team</label>
            </div>
        </fieldset>
        <label id="aw-limit" @if(!$team) hidden @endif>Maximum members per team
            <input type="number" class="form-control" min="2" max="32767" name="team_size" value="{{ old('team_size', $editing?->team_size ?? 3) }}" required @disabled(!$team)>
        </label>
        <div class="d-flex gap-2 justify-content-end">
            <button type="button" data-close class="btn btn-light">Cancel</button>
            @unless($edit)
                <button class="btn btn-outline-primary" name="publication_state" value="draft">Save draft</button>
            @endunless
            <button id="aw-publish" class="btn btn-primary">{{ $edit ? 'Save changes' : 'Publish assignment' }}</button>
        </div>
    </form>
</dialog>
