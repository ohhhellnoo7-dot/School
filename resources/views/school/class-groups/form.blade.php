@extends('school.layout')
@section('title', $classGroup->exists ? 'Edit class group' : 'Add class group')

@section('content')
<div class="page-heading">
    <div><div class="eyebrow">Class management</div><h1>{{ $classGroup->exists ? 'Edit '.$classGroup->name : 'Create class group' }}</h1><p>Class identity stays the same when students attend at different times.</p></div>
    <a class="btn btn-outline-secondary" href="{{ $classGroup->exists ? route('class-groups.show', $classGroup) : route('class-groups.index') }}">Cancel</a>
</div>

<form class="panel entity-form" method="post" action="{{ $classGroup->exists ? route('class-groups.update', $classGroup) : route('class-groups.store') }}">
    @csrf
    @if($classGroup->exists) @method('PUT') @endif
    <div class="panel-header"><div><h2>Class group details</h2><p>Create the class first. Teachers, classrooms and lessons can be assigned later. Study sessions are added automatically for the selected program.</p></div></div>
    <div class="panel-body form-section-grid">
        <div>
            <label class="form-label" for="name">Class name <span aria-hidden="true">*</span></label>
            <input class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name', $classGroup->name) }}" maxlength="100" required>
            @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div>
            <label class="form-label" for="program">Academic program <span aria-hidden="true">*</span></label>
            <select class="form-select @error('program') is-invalid @enderror" id="program" name="program" required data-program-select>
                <option value="">Choose a program</option>
                @foreach(array_keys($programSessions) as $program)<option value="{{ $program }}" @selected(old('program', $classGroup->program) === $program)>{{ $program }}</option>@endforeach
            </select>
            @error('program')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        @unless($classGroup->exists)
            @include('school.class-groups._class-days', ['prefix' => 'class-days'])
        @endunless
        <div>
            <label class="form-label" for="grade">Grade / Level <span aria-hidden="true">*</span></label>
            <select class="form-select @error('grade') is-invalid @enderror" id="grade" name="grade" required>
                <option value="">Choose a grade</option>
                @for($grade = 1; $grade <= 12; $grade++)<option value="{{ $grade }}" @selected((string) old('grade', $classGroup->grade) === (string) $grade)>Grade {{ $grade }}</option>@endfor
            </select>
            @error('grade')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div data-group-stream-field @if((int) old('grade', $classGroup->grade) < 11) hidden @endif>
            <label class="form-label" for="group-stream">Study stream</label>
            <select class="form-select" name="stream" id="group-stream">
                <option value="">Choose a stream</option>
                @foreach(\App\Models\ClassGroup::STREAMS as $value => $label)
                    <option value="{{ $value }}" @selected(old('stream', $classGroup->stream) === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @error('stream')<div class="text-danger">{{ $message }}</div>@enderror
        </div>
        <div>
            <label class="form-label" for="section">Section</label>
            <select class="form-select @error('section') is-invalid @enderror" id="section" name="section">
                <option value="">No section</option>
                @foreach(range('A', 'Z') as $section)<option value="{{ $section }}" @selected(old('section', $classGroup->section) === $section)>{{ $section }}</option>@endforeach
            </select>
            <div class="form-text">Khmer uses sections A–E. English and Chinese have one identity per grade.</div>
            @error('section')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div>
            @if($classGroup->exists && $classGroup->program === 'Khmer')
            <label class="form-label" for="khmer-subject">Subject</label>
            <select id="khmer-subject" class="form-select"><option value="">Choose a subject</option></select>
            <p class="form-text" id="khmer-subject-teacher" aria-live="polite"></p>
            <button type="button" class="btn btn-outline-primary" id="open-subject-swap" disabled>Swap subject teacher</button>
            @endif
            <div @if($classGroup->exists && $classGroup->program === 'Khmer') hidden @endif>
            <label class="form-label" for="teacher_id">Class teacher</label>
            <select class="form-select @error('teacher_id') is-invalid @enderror" id="teacher_id" name="teacher_id">
                <option value="">Unassigned</option>
                @foreach($teachers as $teacher)
                    @php($otherAssignments = $teacher->class_assignments->filter(fn ($assignment) => $assignment['class_group_id'] !== $classGroup->id))
                    @php($assignmentLabel = $otherAssignments->isNotEmpty() ? 'Busy — '.$otherAssignments->pluck('name')->unique()->join(', ') : ($teacher->class_assignments->isNotEmpty() ? 'Assigned to this class' : 'No classroom yet'))
                    <option value="{{ $teacher->id }}" data-programs="{{ json_encode($teacher->teachingPrograms()) }}" @selected((string) old('teacher_id', $classGroup->teacher_id) === (string) $teacher->id)>{{ $teacher->name }}{{ $teacher->program ? ' · '.$teacher->program : '' }} — {{ $assignmentLabel }}</option>
                @endforeach
            </select>
            @error('teacher_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            @if($classGroup->exists && $classGroup->teacher_id && $classGroup->program !== 'Khmer')
            <button type="button" class="btn btn-outline-primary mt-3" data-open-teacher-swap aria-haspopup="dialog" aria-controls="teacher-swap-dialog"><i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>Swap teacher with another classroom</button>
            @endif
            </div>
        </div>
        <div>
            <label class="form-label" for="capacity">Student capacity <span aria-hidden="true">*</span></label>
            <input class="form-control @error('capacity') is-invalid @enderror" id="capacity" type="number" name="capacity" min="1" max="500" value="{{ old('capacity', $classGroup->capacity ?: 30) }}" required>
            @error('capacity')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div>
            <label class="form-label" for="status">{{ __('Status') }} <span aria-hidden="true">*</span></label>
            <select class="form-select @error('status') is-invalid @enderror" id="status" name="status" required>
                <option value="active" @selected(old('status', $classGroup->status ?: 'active') === 'active')>{{ __('Active') }}</option>
                <option value="inactive" @selected(old('status', $classGroup->status) === 'inactive')>{{ __('Inactive') }}</option>
            </select>
            @error('status')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        @unless($classGroup->exists)
        <div>
            <label class="form-label" for="curriculum">Subjects to study</label>
            <textarea class="form-control" id="curriculum" name="curriculum" rows="5" maxlength="5000" placeholder="Enter one subject per line">{{ old('curriculum') }}</textarea>
            <script type="application/json" data-program-subjects>@json($programSubjects)</script>
            <div class="form-text">Enter one subject per line. The class starts with zero students; students can enroll after registration. These subjects will appear in the weekday lesson planner.</div>
            @error('curriculum')<div class="text-danger">{{ $message }}</div>@enderror
        </div>
        @endunless
        <aside class="session-preview" aria-live="polite">
            <strong>Program sessions</strong>
            @foreach($programSessions as $program => $sessions)
                <div data-session-preview="{{ $program }}" @if(old('program', $classGroup->program) !== $program) hidden @endif>
                    @foreach($sessions as $session => [$start, $end])
                        @if($classGroup->exists && $classGroup->program === 'Khmer')
                        <button type="button" class="session-filter" data-subject-session="{{ $session }}" aria-pressed="false"><i class="bi bi-clock" aria-hidden="true"></i> {{ $session }} &middot; {{ $start }}&ndash;{{ $end }}</button>
                        @else
                        <span><i class="bi bi-clock" aria-hidden="true"></i> {{ $session }} &middot; {{ $start }}&ndash;{{ $end }}</span>
                        @endif
                    @endforeach
                </div>
            @endforeach
            <div data-session-empty @if(old('program', $classGroup->program)) hidden @endif>Select a program to see its sessions.</div>
        </aside>
    </div>
    <div class="form-footer"><a class="btn btn-light" href="{{ route('class-groups.index') }}">Cancel</a><button class="btn btn-primary" type="submit">{{ $classGroup->exists ? 'Save changes' : 'Create class group' }}</button></div>
</form>
@if($classGroup->exists && $classGroup->teacher_id && $classGroup->program !== 'Khmer')
<dialog id="teacher-swap-dialog" aria-labelledby="teacher-swap-heading" style="width:min(640px,calc(100vw - 32px));max-height:85vh;overflow:auto;padding:0;border:1px solid var(--border-color);border-radius:24px;background:var(--surface);color:var(--text-primary)">
<form class="p-4" method="post" action="{{ route('class-groups.swap-teacher', $classGroup) }}">
    @csrf
    <h2 class="h5" id="teacher-swap-heading">Swap class teachers</h2>
    <p><strong>{{ $classGroup->display_name }}</strong> &middot; {{ $teachers->firstWhere('id', $classGroup->teacher_id)?->name }}</p>
    <p>Exchange this class teacher with another class in {{ $classGroup->program }}. Their assigned subjects, lessons and reservations move with them; rooms and lesson times stay the same.</p>
    <p class="small text-secondary">Save any changes above before swapping. The entire swap is cancelled if a timetable conflict is found.</p>
    <input type="hidden" name="source_teacher_id" value="{{ $classGroup->teacher_id }}">
    <input type="hidden" name="target_teacher_id" data-swap-target-teacher>
    <label class="form-label" for="swap-class">Swap with class / room</label>
    <select class="form-select mb-3" id="swap-class" name="swap_class_group_id" required>
        <option value="">Choose a class</option>
        @foreach($swapClasses as $other)
            @php($rooms = $other->bookings->pluck('classroom.name')->merge($other->schoolClasses->flatMap(fn ($class) => $class->schedules->pluck('classroom.name')))->filter()->unique())
            @if($other->teacher_id !== $classGroup->teacher_id)
            <option value="{{ $other->id }}" data-teacher="{{ $other->teacher_id }}" @selected((string) old('swap_class_group_id') === (string) $other->id)>{{ $other->display_name }} · {{ $other->teacher?->name }}{{ $rooms->isNotEmpty() ? ' · Room '.$rooms->join(', ') : '' }}</option>
            @endif
        @endforeach
    </select>
    @error('swap_class_group_id')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
    @error('source_teacher_id')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
    @error('target_teacher_id')<p class="text-danger" role="alert">{{ $message }}</p>@enderror
    <div class="d-flex justify-content-end gap-2"><button class="btn btn-light" type="button" data-close-teacher-swap>Cancel</button><button class="btn btn-primary" type="submit"><i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>Swap teachers</button></div>
</form>
</dialog>
@endif
@if($classGroup->exists && $classGroup->program === 'Khmer')
@include('school.class-groups._subject-swap')
@endif
@endsection

@push('scripts')
<script>
const streamGrade = document.getElementById('grade');
const streamSelect = document.getElementById('group-stream');
const syncGroupStream = () => {
    const senior = Number(streamGrade.value) >= 11;
    document.querySelector('[data-group-stream-field]').hidden = !senior;
    const mapped = senior && document.querySelector('[data-program-select]').value === 'Khmer' ? ({A: 'social_science', B: 'social_science', C: 'social_science', D: 'science', E: 'science'}[document.getElementById('section').value] || '') : '';
    if (mapped && !streamSelect.value) streamSelect.value = mapped;
    [...streamSelect.options].forEach(option => option.disabled = false);
    streamSelect.disabled = !senior;
    streamSelect.required = senior;
    if (!senior) streamSelect.value = '';
};
streamGrade.addEventListener('change', syncGroupStream);
document.getElementById('section').addEventListener('change', syncGroupStream);
document.querySelector('[data-program-select]').addEventListener('change', syncGroupStream);
syncGroupStream();

const swapClass = document.querySelector('#swap-class');
const swapDialog = document.querySelector('#teacher-swap-dialog');
document.querySelector('[data-open-teacher-swap]')?.addEventListener('click', () => swapDialog.showModal());
document.querySelector('[data-close-teacher-swap]')?.addEventListener('click', () => swapDialog.close());
@if($errors->hasAny(['swap_class_group_id', 'source_teacher_id', 'target_teacher_id']))
swapDialog?.showModal();
@endif
const syncSwapTeacher = () => {
    const target = document.querySelector('[data-swap-target-teacher]');
    if (target) target.value = swapClass?.selectedOptions[0]?.dataset.teacher || '';
};
swapClass?.addEventListener('change', syncSwapTeacher);
syncSwapTeacher();
const programSelect = document.querySelector('[data-program-select]');
const daysPicker = document.querySelector('[data-class-day-picker]');
if (daysPicker) {
    const syncDays = () => {
        const weekend = daysPicker.querySelector('[value="weekend"]');
        weekend.disabled = programSelect.value === 'Khmer';
        if (weekend.disabled) daysPicker.querySelector('[value="weekday"]').checked = true;
    };
    programSelect.addEventListener('change', syncDays);
    syncDays();
}
const classTeacher = document.querySelector('#teacher_id');
const teacherOptions = [...classTeacher.options].filter(option => option.value).map(option => ({value: option.value, text: option.textContent, programs: JSON.parse(option.dataset.programs)}));
const filterTeachers = () => {
    const selected = classTeacher.value;
    classTeacher.replaceChildren(new Option('Unassigned', ''), ...teacherOptions.filter(option => option.programs.includes(programSelect.value)).map(option => new Option(option.text, option.value)));
    if ([...classTeacher.options].some(option => option.value === selected)) classTeacher.value = selected;
};
filterTeachers();
const curriculum = document.querySelector('#curriculum');
const programSubjects = JSON.parse(document.querySelector('[data-program-subjects]')?.textContent || '{}');
const curriculumDrafts = new Map();
let previousProgram = programSelect?.value || '';
if (curriculum?.value) curriculumDrafts.set(previousProgram, curriculum.value);
const fillCurriculum = () => {
    if (!curriculum) return;
    curriculum.value = curriculumDrafts.get(programSelect.value) ?? (programSubjects[programSelect.value] || []).join('\n');
};
fillCurriculum();
programSelect?.addEventListener('change', event => {
    filterTeachers();
    if (curriculum) curriculumDrafts.set(previousProgram, curriculum.value);
    fillCurriculum();
    previousProgram = event.target.value;
    document.querySelectorAll('[data-session-preview]').forEach(item => item.hidden = item.dataset.sessionPreview !== event.target.value);
    const empty = document.querySelector('[data-session-empty]');
    if (empty) empty.hidden = Boolean(event.target.value);
});
</script>
@endpush
