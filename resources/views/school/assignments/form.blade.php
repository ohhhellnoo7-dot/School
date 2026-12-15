@php
    $edit = $editing?->exists;
    $selected = $subjects->flatten(1)->firstWhere('id', old('subject_id', $editing?->subject_id)) ?? $subjects->first()->first();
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
        <div class="aw-fields">
            @if($subjects->count() > 1)
                <label>Class
                    <select id="aw-class" class="form-select">
                        @foreach($subjects as $id => $options)
                            <option value="{{ $id }}" @selected($selected->school_class_id == $id)>{{ $options->first()->schoolClass->label }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <div>Class<strong class="d-block mt-2">{{ $selected->schoolClass->label }}</strong></div>
            @endif
            <label>Subject
                <select class="form-select" name="subject_id" required>
                    @foreach($subjects as $id => $options)
                        @foreach($options as $subject)
                            <option value="{{ $subject->id }}" data-class="{{ $id }}" @selected($selected->is($subject)) @disabled($selected->school_class_id != $id)>{{ $subject->name }}</option>
                        @endforeach
                    @endforeach
                </select>
            </label>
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
            <button class="btn btn-primary">{{ $edit ? 'Save changes' : 'Publish assignment' }}</button>
        </div>
    </form>
</dialog>
