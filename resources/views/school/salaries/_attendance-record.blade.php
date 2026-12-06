<section class="panel salary-report-book">
    <h2 class="h5 mb-3" id="teacher-attendance-record-title">
        {{ __('Attendance record') }} &middot; {{ $month->translatedFormat('F Y') }}
    </h2>
    <div class="table-responsive attendance-record-scroll" role="region" aria-labelledby="teacher-attendance-record-title" tabindex="0">
        @foreach($teachers as $teacher)
            @php
                $teacherScans = $scans->get($teacher->id, collect());
            @endphp
            <table class="attendance-record-grid">
                <caption class="visually-hidden">{{ $teacher->name }} &middot; {{ $month->translatedFormat('F Y') }}</caption>
                <thead>
                    <tr>
                        <th colspan="{{ $month->daysInMonth }}">
                            <div class="attendance-record-identity">
                                <span>{{ __('ID') }}: <b>{{ $teacher->profile_number ?: $teacher->id }}</b></span>
                                <span>{{ __('Name') }}: <b>{{ $teacher->name }}</b></span>
                                <span>{{ __('Dept.') }}: <b>{{ $teacher->program ?: '—' }}</b></span>
                            </div>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        @for($day = 1; $day <= $month->daysInMonth; $day++)
                            @php
                                $date = $month->copy()->day($day);
                                $punches = collect($teacherScans->get($day))->flatMap(fn ($scan) => [
                                    ['time' => $scan->scanned_at, 'session' => $scan->session, 'action' => __('In')],
                                    ['time' => $scan->checked_out_at, 'session' => $scan->session, 'action' => __('Out')],
                                ])->filter(fn ($punch) => $punch['time'])->sortBy('time');
                            @endphp
                            <td @class(['attendance-record-blank' => $punches->isEmpty(), 'attendance-record-weekend' => $date->isWeekend()])
                                title="{{ $date->translatedFormat('l, j F') }}">
                                <span class="visually-hidden">{{ $date->translatedFormat('l, j F') }}</span>
                                @foreach($punches as $punch)
                                    <time datetime="{{ $punch['time']->toIso8601String() }}" title="{{ __($punch['session']) }} · {{ $punch['action'] }}">
                                        <span class="visually-hidden">{{ __($punch['session']) }} {{ $punch['action'] }}</span>
                                        {{ $punch['time']->format('H:i') }}
                                    </time>
                                @endforeach
                            </td>
                        @endfor
                    </tr>
                </tbody>
            </table>
        @endforeach
    </div>
</section>
