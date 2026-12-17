@php
    $summary = $report['students'][$studentId] ?? ['eligible'=>0,'graded'=>0,'missing'=>0,'pending'=>0,'subjects'=>[]];
    $value = $report['marks'][$studentId] ?? null;
@endphp
<button type="button" class="hw-score" data-hw="{{ json_encode($summary) }}" data-name="{{ $studentName }}"
        data-month="{{ $report['month'] }}" data-revision="{{ $report['revision'] }}"
        title="View monthly homework details for {{ $studentName }}">
    <strong>{{ $value === null ? 'Not graded' : number_format($value, 2).'/10' }}</strong>
    <small>{{ $summary['eligible'] }} subjects</small>
    <small><span title="Graded">✓ {{ $summary['graded'] }}</span> <span title="Missing">! {{ $summary['missing'] }}</span> <span title="Pending grades">◷ {{ $summary['pending'] }}</span></small>
</button>
