<section class="panel salary-report-book">
    <h2 class="h5 mb-3" id="teacher-attendance-record-title">
        {{ __('Attendance record') }} &middot; {{ $month->translatedFormat('F Y') }}
    </h2>
    <ul class="attendance-record-legend list-unstyled">
        <li><span class="attendance-record-weekend" aria-hidden="true"></span>{{ __('Weekend') }}</li>
        <li><span class="attendance-record-holiday" aria-hidden="true"></span>{{ __('School holiday') }}</li>
        <li><span class="attendance-record-day-off" aria-hidden="true"></span>{{ __('School day off') }}</li>
        <li><span class="attendance-record-late" aria-hidden="true"></span>{{ __('Late scan-in') }}</li>
        <li><span class="attendance-record-excused" aria-hidden="true"></span>{{ __('Excused') }}</li>
    </ul>
    @if($scans->isEmpty())
        <p class="text-secondary mb-3">{{ __('No scan times were recorded for these teachers this month. Attendance checkmarks can also come from manual entries.') }}</p>
    @elseif($scans->flatten(2)->contains('from_present_mark', true))
        <p class="text-secondary mb-3">{{ __('Older administrator present marks show scheduled times where available.') }}</p>
    @endif
    <div class="table-responsive attendance-record-scroll" role="region" aria-labelledby="teacher-attendance-record-title" tabindex="0">
        @foreach($teachers as $teacher)
            @php
                $teacherScans = $scans->get($teacher->id, collect());
                $teacherExcusedDays = $excusedDays->get($teacher->id, collect());
            @endphp
            <table class="attendance-record-grid">
                <caption class="visually-hidden">{{ $teacher->name }} &middot; {{ $month->translatedFormat('F Y') }}</caption>
                <thead>
                    <tr>
                        <th colspan="{{ $calendarDays->count() }}">
                            <div class="attendance-record-identity">
                                <span>{{ __('ID') }}: <b>{{ $teacher->profile_number ?: $teacher->id }}</b></span>
                                <span>{{ __('Name') }}: <b>{{ $teacher->name }}</b></span>
                                <span>{{ __('Dept.') }}: <b>{{ $teacher->program ?: '—' }}</b></span>
                            </div>
                        </th>
                    </tr>
                    <tr class="attendance-record-dates">
                        @foreach($calendarDays as $date)
                            @php
                                $dayOff = $daysOff[$date->toDateString()] ?? null;
                                $holiday = $dayOff ?? $holidayNames->get($date->day);
                                $dateLabel = $date->translatedFormat('l, j F').($holiday ? ' · '.$holiday : '');
                            @endphp
                            <th scope="col" @class(['attendance-record-weekend' => $date->isWeekend(), 'attendance-record-holiday' => $holiday && !$dayOff, 'attendance-record-day-off' => $dayOff])
                                title="{{ $dateLabel }}" aria-label="{{ $dateLabel }}">{{ $date->day }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        @foreach($calendarDays as $date)
                            @php
                                $excused = $teacherExcusedDays->has($date->day);
                                $cellLabel = $date->translatedFormat('l, j F').($excused ? ' · '.__('Excused') : '');
                                $punches = collect($teacherScans->get($date->day))->flatMap(fn ($scan) => [
                                    ['time' => $scan->recordedStart(), 'session' => $scan->session, 'action' => __('In'), 'confirmed' => !$scan->scanned_at, 'scheduled' => $scan->from_present_mark, 'late' => $scan->scanned_at && $scan->status === 'late'],
                                    ['time' => $scan->recordedEnd(), 'session' => $scan->session, 'action' => __('Out'), 'confirmed' => !$scan->checked_out_at, 'scheduled' => $scan->from_present_mark, 'late' => false],
                                ])->filter(fn ($punch) => $punch['time'])->sortBy('time');
                            @endphp
                            <td @class([
                                'attendance-record-blank' => $punches->isEmpty(),
                                'attendance-record-weekend' => $date->isWeekend(),
                                'attendance-record-holiday' => $holidayNames->get($date->day) && !isset($daysOff[$date->toDateString()]),
                                'attendance-record-day-off' => isset($daysOff[$date->toDateString()]),
                                'attendance-record-excused' => $excused,
                            ])
                                title="{{ $cellLabel }}">
                                <span class="visually-hidden">{{ $cellLabel }}</span>
                                @foreach($punches as $punch)
                                    @php
                                        $source = match (true) {
                                            $punch['late'] => __('Late scan-in'),
                                            (bool) $punch['scheduled'] => __('Scheduled time from present mark'),
                                            $punch['confirmed'] => __('Confirmed by admin'),
                                            default => '',
                                        };
                                    @endphp
                                    <time @class(['attendance-record-late' => $punch['late']]) datetime="{{ $punch['time']->toIso8601String() }}" title="{{ __($punch['session']) }} · {{ $punch['action'] }}@if($source) · {{ $source }}@endif">
                                        <span class="visually-hidden">{{ __($punch['session']) }} {{ $punch['action'] }} {{ $source }}</span>
                                        {{ $punch['time']->format('H:i') }}
                                    </time>
                                @endforeach
                            </td>
                        @endforeach
                    </tr>
                </tbody>
            </table>
        @endforeach
    </div>
</section>
