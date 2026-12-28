@push('styles')
<link rel="stylesheet" href="{{ asset('css/score-sheet.css') }}?v={{ filemtime(public_path('css/score-sheet.css')) }}">
@endpush
@push('scripts')
<script src="{{ asset('js/score-sheet.js') }}?v={{ filemtime(public_path('js/score-sheet.js')) }}"></script>
@endpush
@php
    $scoreDisplay = fn ($value) => $value === null || $value === '' ? $value : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    $columns = collect($columns);
    $columns = $columns->except(['homework', 'attendance'])->sortByDesc('editable')
        ->union($columns->only(['homework', 'attendance']));
    $rawMaximum = array_sum($limits);
    $totalMaximum = $rawMaximum;
    $monthly = $columns->only(array_keys($limits));
    $editable = $columns->where('editable',true);
    $canSave = $students->isNotEmpty() && $editable->isNotEmpty();
    $calendarYears = collect(\App\Support\AcademicYear::scoreYears())->push((int) substr($month, 0, 4))
        ->merge($historyMonths->map(fn ($date) => (int) substr($date, 0, 4)))->unique()->sortDesc();
@endphp
<section id="scorebook" data-month="{{ $month }}" data-room="{{ $room->id }}" data-maximum="{{ $rawMaximum }}" data-total-maximum="{{ $totalMaximum }}" data-required="{{ count($limits) }}"
    @if(in_array($room->program, ['English', 'Chinese', 'Japan'], true)) data-quick-entry @endif>
<header class="sb-hero">
    @include('school.score-campus')
    <i class="bi bi-clipboard2-check-fill"></i>
    <div><h1>{{ $room->label }}</h1>
        <a href="{{ route('modules.index',['examinations','scores'=>1,'month'=>$month,'year'=>substr($month,0,4)]) }}"><i class="bi bi-house-door"></i> ScoreExamination</a>
        <i class="bi bi-chevron-right mx-2"></i>{{ $room->label }}
    </div>
    <div class="sb-period">
        @include('school.score-calendar', ['periodValue'=>$month, 'periodYears'=>$calendarYears, 'optional'=>false])
        <small role="status"></small>
    </div>
</header>
<div class="sb-stats">
    <div><i class="bi bi-people-fill"></i><span><b>{{ $students->count() }}</b>Students</span></div>
    <div><i class="bi bi-file-earmark-text"></i><span><b>{{ $monthly->except(['attendance','homework'])->count() }}</b>Subjects</span></div>
    <div title="Students with all required marks"><i class="bi bi-award-fill"></i><span><b id="sb-done">{{ $summary['completed'] }}</b>Completed</span></div>
    <aside><b id="sb-average" style="--progress:{{ $summary['average'] ?? 0 }}%">{{ $summary['average'] === null ? '–' : $summary['average'].'%' }}</b>Class Average</aside>
</div>
@if($homeworkReport !== null && auth()->user()->role === 'administrator')
<details class="panel p-3 my-2">
    <summary>Homework settings · {{ $month }} · {{ $homeworkReport['revision'] ? 'Finalized' : 'Live' }}</summary>
    <form class="d-flex flex-wrap align-items-center gap-2 my-3" method="post" action="{{ route('scores.homework', $room) }}">
        @csrf
        <input type="hidden" name="month" value="{{ $month }}">
        <label>Scoring month for all open results
            <select name="policy">
                <option value="deadline">Assignment deadline</option>
                <option value="created" @selected($room->homework_month_policy === 'created')>Assignment creation</option>
            </select>
        </label>
        <button name="action" value="policy">Save policy</button>
    </form>
    <form method="post" action="{{ route('scores.homework', $room) }}" data-confirm="Save the current homework results for {{ $month }}? Future grade changes will require an administrator correction.">
        @csrf
        <input type="hidden" name="month" value="{{ $month }}">
        <input type="hidden" name="revision" value="{{ $homeworkReport['revision'] }}">
        @if($homeworkReport['revision'])
            <label>Reason for recalculating from current assignments and class policy<input required maxlength="500" name="reason"></label>
            <button name="action" value="correct">Recalculate finalized homework</button>
        @else
            <button name="action" value="finalize">Finalize homework for {{ $month }}</button>
        @endif
    </form>
</details>
@endif
<div class="sb-panel">
    <div class="sb-bar">
        <div class="sb-tabs">
            <button class="sb-primary" data-view="scores"><i class="bi bi-journal-text"></i>Class Scores</button>
            <button data-view="settings"><i class="bi bi-gear"></i>Subject Settings</button>
            <button data-view="summary"><i class="bi bi-bar-chart-line"></i>Score Summary</button>
        </div>
        <div>
            @if($canSave)
            <input type="file" accept=".csv" id="sb-file" hidden>
            <button id="sb-import" title="Import edited scores from an exported CSV"><i class="bi bi-upload"></i>Import</button>
            @endif
            <button id="sb-export"><i class="bi bi-download"></i>Export</button>
            @if($canSave)
            <button id="sb-bulk"><i class="bi bi-stack"></i>Bulk Actions <i class="bi bi-chevron-down"></i></button>
            @endif
        </div>
    </div>
    <div id="sb-status" role="status"></div>
    <div id="sb-unsaved" class="small" role="status" hidden>Totals and ranks reflect saved marks. Save scores to recalculate.</div>
    <div id="sb-sync" role="status" class="small text-secondary"></div>
    <details class="mb-3" id="sb-history" data-follow="{{ (int) ($month === $currentMonth) }}" @if(request()->boolean('archive')) open @endif>
        <summary class="fw-semibold">Monthly score history</summary>
        @include('school.score-history')
    </details>
    <div id="sb-settings" hidden>
        <strong>Choose columns to display</strong>
        <p>Hiding a column does not change the total. @if(auth()->user()->role === 'teacher')Only your assigned scores can be edited.@endif</p>
        @foreach($columns as $key=>$col)
            <label><input type="checkbox" checked data-column="{{ $key }}"> {{ $col['name'] }} · {{ $col['teacher'] }} · {{ $col['label'] }} / {{ $col['max'] }}</label>
        @endforeach
    </div>
    <div id="sb-summary" hidden>
        <strong>Monthly subject averages</strong>
        <p>Monthly totals include required academic marks{{ $homeworkReport !== null ? ', homework out of 10' : '' }} and attendance out of 10. Additional subjects and dated exams are excluded.</p>
        <strong>Minimum average for each grade</strong>
        <p>@foreach(\App\Services\MonthlyStandings::MINIMUMS as $letter=>$minimum)
            {{ $letter }} ≥ {{ $minimum }}% @unless($loop->last) · @endunless
        @endforeach</p>
        <p>Students with missing marks are pending and unranked. Equal totals share a rank. Standings remain provisional while {{ $homeworkReport !== null ? 'homework is open or ' : '' }}results are incomplete.</p>
        @foreach($monthly as $key=>$col)
            <div>{{ $col['name'] }} <b data-average="{{ $key }}">{{ $summary['averages'][$key] }}</b></div>
        @endforeach
    </div>
    <form id="sb-form" data-preview="{{ route('teacher.scores.preview',$room->id) }}" method="post" action="{{ route('teacher.scores.store',$room->id) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $version }}">
        <input type="hidden" name="follow_month" value="{{ (int) ($month === $currentMonth) }}">
        <input type="hidden" name="month" value="{{ $month }}">
        @if($holds !== null)
            <div class="small mb-2" role="status" id="sb-hold-status" data-url="{{ route('teacher.scores.hold', $room->id) }}" data-year="{{ $promotionYear }}">
                {{ $promotionYear }} · Tick “Do not pass” to keep a student in this grade during auto pass. Changes save immediately.
            </div>
        @endif
        <div class="sb-scroll">
        <table>
            <thead>
            @unless($room->singleTeacher)
            <tr class="sb-teachers">
                <th aria-hidden="true"></th><th scope="row">Teacher</th>
                @foreach($columns as $key=>$col)
                    <th scope="col" data-col="{{ $key }}">{{ $col['teacher'] }}</th>
                @endforeach
                <th aria-hidden="true"></th><th aria-hidden="true"></th>
                <th aria-hidden="true"></th><th aria-hidden="true"></th>
            </tr>
            @endunless
            <tr><th>{{ $holds !== null ? 'Do not pass' : '#' }}</th><th>Student</th>
            @foreach($columns as $key=>$col)
                <th scope="col" data-col="{{ $key }}" data-max="{{ $col['max'] }}" data-required="{{ isset($limits[$key]) ? 1 : 0 }}" data-label="{{ $col['name'] }} · {{ $col['label'] }}" title="{{ $col['label'] }} / {{ $col['max'] }}">
                    <span @class(['sb-subject', 'sb-homework-label' => $key === 'homework', 'sb-attendance-label' => $key === 'attendance'])>{{ $col['name'] }}</span>
                    <small>/ {{ $col['max'] }}</small>
                    @if(isset($col['type']))<small>{{ $col['label'] }}</small>
                    @elseif(isset($col['subject']) && !isset($limits[$key]))<small>Additional</small>@endif
                </th>
            @endforeach
            <th>Total<small>/ {{ $totalMaximum }}</small></th><th>Average<small>/ 100</small></th>
            <th>Rank<small id="sb-provisional" @if(!$summary['provisional']) hidden @endif>Provisional</small></th>
            <th>Grade</th>
            </tr></thead>
            <tbody>
            @forelse($students as $student)
                <tr data-student="{{ $student->id }}" data-number="{{ $student->student_number }}" data-name="{{ $student->name }}">
                    @if($holds !== null)
                        <td class="sb-hold" data-caption="Do not pass">
                            @if($holds->has($student->id))
                                <input type="checkbox" data-hold="{{ $student->id }}" @checked($holds[$student->id])
                                    aria-label="Do not pass {{ $student->name }}" autocomplete="off">
                            @else
                                <span aria-label="Unavailable">—</span>
                            @endif
                        </td>
                    @else
                        <td>{{ $loop->iteration }}</td>
                    @endif
                    <th scope="row"><div><img src="{{ $student->profile_photo_url }}" alt="" loading="lazy">
                        <span>{{ $student->name }}<small>{{ $student->student_number }}</small></span>
                    </div></th>
                    @foreach($columns as $key=>$col)
                        @php($mark = $key === 'attendance' ? ($attendance[$student->id] ?? null) : ($marks[$student->id][$key] ?? null))
                        <td data-col="{{ $key }}" data-mark="{{ $mark }}" data-caption="{{ $col['name'] }}" data-teacher="{{ $col['teacher'] }}" data-scale=" / {{ $col['max'] }}{{ isset($col['type']) ? ' · '.$col['label'] : '' }}" title="{{ $col['label'] }} / {{ $col['max'] }}">
                            @if($key === 'homework' && !$col['editable'])
                                @include('school.partials.homework-score', ['report'=>$homeworkReport, 'studentId'=>$student->id, 'studentName'=>$student->name])
                            @elseif($col['editable'])
                                @php($displayMark = $key === 'homework' && (float) $mark === 0.0 ? '' : $mark)
                                <input type="number" min="0" max="{{ $col['max'] }}" step=".01" placeholder="{{ $key === 'homework' ? '' : '–' }}"
                                    aria-label="{{ $student->name }} · {{ $col['name'] }} · {{ $col['label'] }}"
                                    name="scores[{{ $key }}][{{ $student->id }}]" value="{{ $scoreDisplay(old('month') === $month ? old('scores.'.$key.'.'.$student->id, $displayMark) : $displayMark) }}">
                            @else
                                <span class="sb-locked" title="Read only · {{ $col['teacher'] }}">{{ $mark === null ? '–' : $scoreDisplay($mark) }}</span>
                            @endif
                        </td>
                    @endforeach
                @php($total = $results[$student->id]['total'] ?? null)
                <td data-caption="Total / {{ $totalMaximum }}" class="sb-total">{{ $total === null ? '–' : $scoreDisplay($total) }}</td>
                    <td data-caption="Average / 100" class="sb-mean">{{ $results[$student->id]['average'] === null ? 'Pending' : $scoreDisplay($results[$student->id]['average']) }}</td>
                    <td data-caption="Rank" @class(['sb-rank', 'text-danger' => in_array($results[$student->id]['rank'] ?? null, [1, 2, 3])])>{{ $results[$student->id]['rank'] ?? '–' }}</td>
                    <td data-caption="Grade" class="sb-grade">{{ $results[$student->id]['grade'] ?? '–' }}</td>
                </tr>
            @empty
                <tr><td colspan="{{ $columns->count()+6 }}">No students enrolled.</td></tr>
            @endforelse
            </tbody>
        </table>
        </div>
        <footer><span>Showing {{ $students->count() ? '1 – '.$students->count().' of ' : '' }}{{ $students->count() }} students</span>
            @if($canSave)
            <button type="reset">Cancel</button><button class="sb-primary"><i class="bi bi-check-lg"></i>Save Scores</button>
            @endif
        </footer>
    </form>
</div>
<dialog id="sb-dialog">
    <form method="dialog">
        <h3>Fill blank scores</h3>
        <label>Subject<select>@foreach($editable as $key=>$col)<option value="{{ $key }}">{{ $col['name'] }} · {{ $col['label'] }} / {{ $col['max'] }}</option>@endforeach</select></label>
        <label>Score<input required type="number" min="0" step=".01"></label>
        <button formnovalidate value="cancel">Cancel</button> <button value="fill" class="sb-primary">Apply</button>
    </form>
</dialog>
</section>
