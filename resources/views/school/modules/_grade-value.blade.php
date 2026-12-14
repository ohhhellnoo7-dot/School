@if($type === 'student' && $record->student)
    <div class="grade-detail">
        @include('school.partials.avatar', ['person' => $record->student, 'size' => 48])
        <div>{{ $record->student->name }} ·<small>{{ $record->student->student_number }}</small></div>
    </div>
@elseif($type === 'exam')
    <div class="grade-detail">
        <i class="bi bi-clipboard-check" aria-hidden="true"></i>
        <span>{{ $options['exam'][$record->examination_id] ?? '–' }}</span>
    </div>
@elseif($field === 'marks')
    <span class="grade-pill">{{ $record->marks === null ? '–' : number_format($record->marks, 2) }}</span>
@elseif($field === 'remarks' && $record->remarks)
    <span @class(['grade-note', 'positive' => str_starts_with(strtolower($record->remarks), 'excellent')])>
        <i class="bi bi-{{ str_starts_with(strtolower($record->remarks), 'excellent') ? 'check-circle' : 'chat-left-text' }}" aria-hidden="true"></i>
        {{ $record->remarks }}
    </span>
@else
    @include('school.modules.value')
@endif
