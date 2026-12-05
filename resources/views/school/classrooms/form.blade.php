@extends('school.layout')
@section('title', $classroom->exists ? 'Edit classroom' : 'Add classroom')

@section('content')
<div class="page-heading room-editor-heading"><div><a class="room-back-link" href="{{ route('classrooms.index') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Classrooms</a><h1>{{ $classroom->exists ? 'Edit room '.$classroom->room_number : 'Add a classroom' }}</h1><p>Set up your room, then add a teaching schedule when you are ready.</p></div><a class="btn btn-outline-secondary" href="{{ $classroom->exists ? route('classrooms.show', $classroom) : route('classrooms.index') }}">Cancel</a></div>

<form id="room-editor-form" class="room-editor" data-room-editor method="post" action="{{ $classroom->exists ? route('classrooms.update', $classroom) : route('classrooms.store') }}">
    @csrf @if($classroom->exists) @method('PUT') @endif
    <div class="room-editor-layout">
    <div class="room-editor-main">
    <section class="room-editor-card" aria-labelledby="room-details-heading" @if(!$classroom->exists) hidden data-room-dialog-only @endif>
    <div class="room-section-heading"><span class="room-step">01</span><div><h2 id="room-details-heading">Room details</h2><p>Give your classroom a name and a place.</p></div><span class="room-section-tag">Required</span></div>
    <div class="room-fields form-section-grid">
        <div><label class="form-label" for="room_number">Room number <span aria-hidden="true">*</span></label><input class="form-control @error('room_number') is-invalid @enderror" id="room_number" name="room_number" value="{{ old('room_number', $classroom->room_number) }}" maxlength="30" placeholder="e.g. 7A" required aria-describedby="room-number-help"><small id="room-number-help" class="room-field-help">A unique number or code for this room.</small>@error('room_number')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div><label class="form-label" for="name">Room name <span aria-hidden="true">*</span></label><input class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name', $classroom->name) }}" maxlength="100" placeholder="e.g. Grade 7 classroom" required>@error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div><label class="form-label" for="building">Building <span aria-hidden="true">*</span></label><select class="form-select @error('building') is-invalid @enderror" id="building" name="building" required>@foreach($buildings as $building)<option value="{{ $building->code }}" @selected(old('building', $classroom->building ?: 'A') === $building->code)>{{ $building->name }}</option>@endforeach<option value="__new" @selected(old('building') === '__new')>+ Create another building</option></select>@error('building')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="mt-3" data-new-building @if(old('building') !== '__new') hidden @endif><label class="form-label" for="new_building_name">New building name</label><input class="form-control" id="new_building_name" name="new_building_name" maxlength="100" placeholder="Building C" value="{{ old('new_building_name') }}">@error('new_building_name')<div class="text-danger">{{ $message }}</div>@enderror</div>
        </div>
        <div><label class="form-label" for="capacity">Student capacity <span aria-hidden="true">*</span></label><input class="form-control @error('capacity') is-invalid @enderror" id="capacity" type="number" name="capacity" min="1" max="500" value="{{ old('capacity', $classroom->capacity ?: 30) }}" required>@error('capacity')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div><label class="form-label" for="status">Room status <span aria-hidden="true">*</span></label><select class="form-select @error('status') is-invalid @enderror" id="status" name="status" required><option value="active" @selected(old('status', $classroom->status ?: 'active') === 'active')>{{ __('Active') }}</option><option value="out_of_service" @selected(old('status', $classroom->status) === 'out_of_service')>Out of service</option></select>@error('status')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <details class="room-notes form-wide" @if(old('notes', $classroom->notes) || $errors->has('notes')) open @endif><summary><i class="bi bi-card-text" aria-hidden="true"></i> Add notes <span>Optional</span></summary><div><div><label class="form-label" for="notes">Notes</label><textarea class="form-control @error('notes') is-invalid @enderror" id="notes" name="notes" rows="3" maxlength="1000" placeholder="Accessibility, equipment, or maintenance information">{{ old('notes', $classroom->notes) }}</textarea>@error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror</div></div></details>
    </div>
    </section>
    @include('school.classrooms._class-levels')
    @include('school.classrooms._setup-planner')
    </div>
    <aside class="room-editor-summary" aria-label="Room summary">
        <div class="room-summary-icon"><i class="bi bi-door-open" aria-hidden="true"></i></div>
        <span class="room-summary-eyebrow">Your classroom</span>
        <h2 data-room-summary-name>{{ old('name', $classroom->name) ?: 'New classroom' }}</h2>
        <p data-room-summary-number>{{ old('room_number', $classroom->room_number) ?: 'Room number not set' }}</p>
        @if(!$classroom->exists)<button type="button" class="btn btn-sm btn-outline-secondary mb-3" data-open-room-details>Edit room details</button>@endif
        <dl><div><dt>Building</dt><dd data-room-summary-building></dd></div><div><dt>Capacity</dt><dd data-room-summary-capacity></dd></div><div><dt>Status</dt><dd data-room-summary-status></dd></div><div><dt>Lesson setup</dt><dd data-room-summary-plan>Room only</dd></div></dl>
        <div class="room-summary-tip"><i class="bi bi-info-circle" aria-hidden="true"></i><p>One room, multiple programs. Add lessons for different classes whenever their times do not overlap.</p></div>
    </aside>
    </div>
    <div class="room-editor-actions"><span><i class="bi bi-check2-circle" aria-hidden="true"></i> You can update these details anytime.</span><div><a class="btn btn-light" href="{{ route('classrooms.index') }}">Cancel</a><button class="btn btn-primary" type="submit">{{ $classroom->exists ? 'Save changes' : 'Create classroom' }} <i class="bi bi-arrow-right ms-2" aria-hidden="true"></i></button></div></div>
</form>
<dialog data-evening-period-dialog style="border:1px solid var(--border-color);border-radius:20px;padding:28px;width:min(520px,90vw)">
    <form data-evening-period-form action="{{ route('evening-study-periods.store') }}" method="post">
        @csrf
        <h2>Add evening study time</h2>
        <p>Save a reusable time for <strong data-evening-program-name></strong>. Existing classes and lessons keep their current times.</p>
        <label class="form-label" for="evening-period-label">Name</label>
        <input class="form-control mb-3" id="evening-period-label" name="label" maxlength="80" placeholder="e.g. Evening 3" required>
        <label class="form-label" for="evening-period-start">Start time</label>
        <input class="form-control mb-3" id="evening-period-start" name="starts_at" type="time" required>
        <label class="form-label" for="evening-period-end">End time</label>
        <input class="form-control mb-3" id="evening-period-end" name="ends_at" type="time" required>
        <p class="small text-muted">Use one or more complete hours. Times must not overlap another period for this program.</p>
        <p data-evening-period-error class="text-danger" role="alert"></p>
        <button type="button" class="btn btn-light" data-close-evening-period>Cancel</button>
        <button type="submit" class="btn btn-primary">Save study time</button>
    </form>
</dialog>
<dialog data-create-program-dialog style="border:1px solid var(--border-color);border-radius:20px;padding:28px;width:min(520px,90vw)">
    <form data-create-program-form data-update-url="{{ url('/school/programs') }}" action="{{ route('programs.store') }}" method="post">
        @csrf
        <h2>Create new program</h2>
        <p>Add a program without leaving your classroom setup.</p>
        <label class="form-label" for="inline-program-name">Program name</label>
        <input class="form-control mb-3" id="inline-program-name" name="name" maxlength="20" required>
        <fieldset><legend class="h5">Study sessions</legend>
            @foreach(['Morning' => 'Morning 7–11 AM', 'Afternoon' => 'Afternoon 1–5 PM', 'Evening' => 'Evening 5:30–6:30 PM'] as $value => $label)
                <label class="d-block mb-2"><input class="form-check-input" type="checkbox" name="sessions[]" value="{{ $value }}"> {{ $label }}</label>
            @endforeach
        </fieldset>
        <p data-create-program-error role="alert" class="text-danger"></p>
        <div class="d-flex gap-2 mt-3"><button type="button" class="btn btn-light" data-cancel-create-program>Cancel</button><button type="submit" class="btn btn-primary">Create program</button></div>
    </form>
</dialog>
<dialog data-create-class-dialog style="border:1px solid var(--border-color);border-radius:20px;padding:28px;width:min(640px,90vw);max-height:90vh;overflow:auto">
    <div data-inline-room-details></div>
    <button type="button" class="btn btn-primary my-3" data-done-room-details hidden>Done</button>
    <form data-create-class-form action="{{ route('class-groups.store') }}" method="post">
        @csrf
        <h2>Create student class</h2>
        <p>Program: <strong data-inline-class-program></strong>. Students can enroll later. Room details are kept in the classroom form; save them with Create classroom or Save changes after setting up the class.</p>
        <input type="hidden" name="program"><input type="hidden" name="status" value="active">
        @include('school.class-groups._class-days', ['prefix' => 'inline-class-days'])
        <label class="form-label" for="inline-class-name">Class name</label><input class="form-control mb-3" id="inline-class-name" name="name" maxlength="100" required>
        <fieldset class="section-picker mb-3" data-grade-picker>
            <legend class="form-label">Grade / Level <small class="text-muted">Required</small></legend>
            <div class="section-picker-grid grade-picker-grid">
                @foreach(range(1,12) as $grade)
                    <label class="section-choice"><input type="radio" name="grade" value="{{ $grade }}" required><span>Grade {{ $grade }}</span></label>
                @endforeach
            </div>
        </fieldset>
        <fieldset class="section-picker stream-picker mb-3" data-stream-picker hidden disabled>
            <legend class="form-label">Study stream <small class="text-muted">Required for Grade 11 and 12</small></legend>
            <div class="section-picker-grid stream-picker-grid">
                <label class="section-choice"><input type="radio" name="stream" value="science"><span>Science Stream</span></label>
                <label class="section-choice"><input type="radio" name="stream" value="social_science"><span>Social Science Stream</span></label>
            </div>
        </fieldset>
        <fieldset class="section-picker mb-3" data-section-picker>
            <legend class="form-label">Section <small class="text-muted" data-section-requirement>Optional</small></legend>
            <div class="section-picker-grid">
                <label class="section-choice section-choice-none"><input type="radio" name="section" value="" checked><span>No section</span></label>
                @foreach(range('A','Z') as $section)
                    <label class="section-choice"><input type="radio" name="section" value="{{ $section }}"><span>{{ $section }}</span></label>
                @endforeach
            </div>
        </fieldset>
        <label class="form-label" for="inline-class-teacher">Class teacher</label><select class="form-select mb-3" id="inline-class-teacher" name="teacher_id"><option value="">Unassigned</option>@foreach($classTeachers as $teacher)<option value="{{ $teacher->id }}" data-programs="{{ json_encode($teacher->teachingPrograms()) }}">{{ $teacher->name }}</option>@endforeach</select>
        <label class="form-label" for="inline-class-capacity">Student capacity</label><input class="form-control mb-3" id="inline-class-capacity" type="number" name="capacity" value="30" min="1" max="500" required>
        <label class="form-label" for="inline-class-curriculum">Subjects to study</label><textarea class="form-control mb-3" id="inline-class-curriculum" name="curriculum" rows="5" maxlength="5000"></textarea>
        <p data-create-class-error role="alert" class="text-danger"></p>
        <div class="d-flex gap-2"><button type="button" class="btn btn-light" data-cancel-create-class>Cancel</button><button type="submit" class="btn btn-primary">Create student class</button></div>
    </form>
</dialog>
@endsection

@push('scripts')
<script src="{{ asset('js/classroom-setup.js') }}?v={{ filemtime(public_path('js/classroom-setup.js')) }}"></script>
@endpush
