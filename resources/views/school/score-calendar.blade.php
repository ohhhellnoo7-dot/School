@push('styles')
<link rel="stylesheet" href="{{ asset('css/score-calendar.css') }}?v={{ filemtime(public_path('css/score-calendar.css')) }}">
@endpush
@push('scripts')
<script defer src="{{ asset('js/score-calendar.js') }}?v={{ filemtime(public_path('js/score-calendar.js')) }}"></script>
@endpush
@php
    $initialYear = $periodValue ? (int) substr($periodValue, 0, 4) : now(config('classrooms.timezone'))->year;
@endphp
<div class="ex-period">
    @if($optional)
        <label for="score-period">Score month (optional)</label>
        <input type="hidden" name="score_month" value="{{ $periodValue }}">
    @endif
    <button type="button" id="score-period" class="ex-year" aria-expanded="false" aria-controls="ex-calendar" value="{{ $periodValue }}">
        <i class="bi bi-calendar2-week"></i>
        <span>{{ $periodValue ? date('F Y', strtotime($periodValue.'-01')) : 'Use class rules' }}</span>
        <i class="bi bi-chevron-down"></i>
    </button>
    <div id="ex-calendar" hidden role="group" aria-label="Choose score month and year">
        <div class="ex-calendar-year">
            <button type="button" aria-label="Previous year" data-step="1"><i class="bi bi-chevron-left"></i></button>
            <select data-initial-year="{{ $initialYear }}" aria-label="Score year">
                @foreach($periodYears as $start)
                    <option value="{{ $start }}" @selected($initialYear === $start)>{{ $start }}</option>
                @endforeach
            </select>
            <button type="button" aria-label="Next year" data-step="-1"><i class="bi bi-chevron-right"></i></button>
        </div>
        <div class="ex-months">
            @foreach(range(1,12) as $number)
                <button type="button" value="{{ sprintf('%02d', $number) }}" aria-label="{{ date('F', mktime(0,0,0,$number,1)) }}">{{ date('M', mktime(0,0,0,$number,1)) }}</button>
            @endforeach
        </div>
        @if($optional)
            <button type="button" data-clear-period>Use class rules</button>
        @endif
    </div>
</div>
