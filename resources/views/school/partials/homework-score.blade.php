@php
    $summary = $report['students'][$studentId] ?? ['eligible'=>0,'graded'=>0,'missing'=>0,'pending'=>0,'subjects'=>[]];
    $value = $report['marks'][$studentId] ?? null;
    $gradedMarks = collect($summary['subjects'])->pluck('items')->flatten(1)
        ->where('state', 'graded')->pluck('score');
@endphp
<button type="button" class="hw-score" data-hw="{{ json_encode($summary) }}" data-name="{{ $studentName }}"
        data-month="{{ $report['month'] }}" data-revision="{{ $report['revision'] }}"
        title="{{ $summary['graded'] }} graded · {{ $summary['missing'] }} missing · {{ $summary['pending'] }} pending grades. View details for {{ $studentName }}">
    <strong>{{ $value > 0 ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'/10' : '' }}</strong>
    <small class="hw-marks" @if(!$value || $gradedMarks->isEmpty()) hidden @endif>Marks<br>{{ $gradedMarks->take(3)->join(' · ') }}{{ $gradedMarks->count() > 3 ? ' +'.($gradedMarks->count() - 3) : '' }}</small>
    <small class="hw-missing text-danger" @if(!$summary['missing']) hidden @endif>{{ $summary['missing'] }} missing</small>
    <small class="hw-pending" @if(!$summary['pending']) hidden @endif>{{ $summary['pending'] }} pending</small>
</button>
