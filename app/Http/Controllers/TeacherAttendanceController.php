<?php
namespace App\Http\Controllers;

use App\Models\Program;
use App\Services\SchoolHolidayClosure;
use App\Support\AttendanceSession;
use App\Models\TeacherAttendance;
use App\Models\TeacherExcuse;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class TeacherAttendanceController extends Controller
{
    public function monthly(Request $request)
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'teacher']), 403);
        $filters = $request->validate(['month' => 'nullable|date_format:Y-m', 'program' => ['nullable', Rule::in(Program::names())], 'session' => ['nullable', Rule::in(AttendanceSession::OPTIONS)], 'status' => ['nullable', Rule::in(['present', 'absent', 'late', 'excused'])]]);
        $filters += $request->validate(['date' => 'nullable|date_format:Y-m-d', 'search' => 'nullable|string|max:100']);
        $selectedDate = empty($filters['date']) ? null : \Carbon\Carbon::parse($filters['date']);
        $month = $selectedDate ? $selectedDate->copy()->startOfMonth() : \Carbon\Carbon::createFromFormat('!Y-m', $filters['month'] ?? today()->format('Y-m'));
        $teachers = User::where('role', 'teacher')->with(['classes', 'subjects.schoolClass'])
            ->when($request->user()->role === 'teacher', fn ($q) => $q->whereKey($request->user()->id))
            ->when($filters['program'] ?? null, fn ($q, $program) => $q->where('program', $program))
            ->when(filled($filters['search'] ?? null), function ($query) use ($filters) {
                $prefix = strtr(mb_strtolower($filters['search']), ['!' => '!!', '%' => '!%', '_' => '!_']);
                $query->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$prefix.'%']);
            })
            ->orderBy('program')->orderBy('name')->get();
        $until = $month->copy()->addMonth()->toDateString();
        $records = \App\Models\TeacherSessionAttendance::whereIn('teacher_id', $teachers->modelKeys())
            ->where('date', '>=', $month->toDateString())->where('date', '<', $until)->get();
        $dailyRecords = TeacherAttendance::whereIn('teacher_id', $teachers->modelKeys())
            ->where('date', '>=', $month->toDateString())->where('date', '<', $until)->get()->groupBy('teacher_id');
        $lessons = \App\Models\Schedule::with('schoolClass')->whereIn('teacher_id', $teachers->modelKeys())
            ->where(fn ($q) => $q->whereNull('entry_type')->orWhere('entry_type', \App\Models\Schedule::TYPE_ACADEMIC))->get()->groupBy('teacher_id');
        $rows = collect();
        $sessionOrder = array_flip(AttendanceSession::OPTIONS);
        foreach ($teachers as $teacher) {
            $plannedStarts = collect($teacher->teacher_session_programs ?? [])
                ->filter(fn (array $assignment) => ! empty($assignment['attendance_starts_on']) && $assignment['attendance_starts_on'] < $until)
                ->groupBy(fn (array $assignment, string $slot) => str_starts_with($slot, 'evening_') ? 'Evening' : $slot)
                ->map(fn ($assignments) => $assignments->min('attendance_starts_on'));
            $teacherLessons = $lessons[$teacher->id] ?? collect();
            $assigned = $teacher->classes->pluck('session')
                ->merge($teacher->subjects->map(fn ($subject) => $subject->schoolClass?->session))
                ->merge($teacherLessons->map(fn ($lesson) => $lesson->schoolClass?->session))
                ->merge($plannedStarts->keys())
                ->filter()->unique()->sortBy(fn ($session) => $sessionOrder[$session] ?? count($sessionOrder))->values();
            $teacherScans = $records->where('teacher_id', $teacher->id);
            $focusedSessions = $teacherScans->whereIn('session', ['Evening 1', 'Evening 2'])->pluck('session');
            $assignedRows = $focusedSessions->isNotEmpty() && !$teacherScans->contains('session', 'Evening')
                ? $assigned->reject(fn ($name) => $name === 'Evening') : $assigned;
            $sessions = $assignedRows->merge($teacherScans->pluck('session'))
                ->unique()->sortBy(fn ($session) => $sessionOrder[$session] ?? count($sessionOrder));
            // Keep a daily row for teachers without any session rows.
            if (empty($filters['session']) && $sessions->isEmpty()) {
                $rows->push(['teacher' => $teacher, 'session' => 'Daily summary', 'assigned' => $assigned,
                    'marks' => ($dailyRecords[$teacher->id] ?? collect())->keyBy(fn ($record) => $record->date->day)]);
            }
            foreach ($sessions as $session) {
                if (($filters['session'] ?? null) && !in_array($session, AttendanceSession::scanNames($filters['session']), true)) continue;
                $marks = $records->where('teacher_id', $teacher->id)->where('session', $session)->keyBy(fn ($record) => $record->date->day);
                $scanMarks = clone $marks;
                $baseSession = AttendanceSession::baseScanName($session);
                $sessionLessons = $teacherLessons->filter(fn ($lesson) => $lesson->schoolClass?->session === $baseSession);
                $startsOn = $plannedStarts->get($baseSession);
                if ($sessionLessons->contains(fn ($lesson) => $lesson->teacher_attendance_starts_on === null)) {
                    $startsOn = null;
                } elseif ($sessionLessons->isNotEmpty()) {
                    $lessonStart = $sessionLessons->min('teacher_attendance_starts_on');
                    $startsOn = $startsOn ? min($startsOn, $lessonStart) : $lessonStart;
                }
                // Match the overview: explicit administrator marks take precedence.
                foreach ($dailyRecords[$teacher->id] ?? collect() as $daily) {
                    if ($startsOn && $daily->date->toDateString() < $startsOn) continue;
                    if ($daily->recorded_by !== $teacher->id) $marks->put($daily->date->day, $daily);
                }
                $rows->push(['teacher' => $teacher, 'session' => $session, 'assigned' => $assigned, 'marks' => $marks, 'scan_marks' => $scanMarks, 'starts_on' => $startsOn]);
            }
        }
        if (! empty($filters['status'])) {
            $rows = $rows->filter(fn ($row) => $selectedDate
                ? $row['marks']->get($selectedDate->day)?->status === $filters['status']
                : $row['marks']->contains('status', $filters['status']));
        }
        $groups = $rows->groupBy(fn ($row) => $row['teacher']->program ?: 'Unassigned program');
        $summaryDate = $selectedDate ?? today();
        $summaryMarks = collect();
        if ($summaryDate->format('Y-m') === $month->format('Y-m')) {
            foreach ($rows->groupBy(fn ($row) => $row['teacher']->id) as $teacherId => $teacherRows) {
                $dailyMark = $teacherRows->count() > 1
                    ? $dailyRecords->get($teacherId, collect())->first(fn ($record) => $record->date->isSameDay($summaryDate))
                    : data_get($teacherRows->firstWhere('session', 'Daily summary'), 'marks')?->get($summaryDate->day);
                if ($dailyMark && (empty($filters['status']) || $dailyMark->status === $filters['status'])) {
                    $summaryMarks->push($dailyMark);
                    continue;
                }
                $dayMarks = $teacherRows->map(fn ($row) => $row['marks']->get($summaryDate->day))->filter();
                // A teacher belongs to one card, even when several sessions are recorded.
                foreach (['late', 'present', 'excused', 'absent'] as $status) {
                    if ($mark = $dayMarks->firstWhere('status', $status)) {
                        $summaryMarks->push($mark);
                        break;
                    }
                }
            }
        }
        $holidayDays = collect();
        if (app(SchoolHolidayClosure::class)->enabled()) {
            $holidayDays = collect(config('khmer-holidays.'.$month->year, []))
                ->filter(fn ($name, $date) => str_starts_with($date, $month->month.'-'))
                ->mapWithKeys(fn ($name, $date) => [(int) explode('-', $date)[1] => __('khmer-calendar.holidays.'.$name)])
                ->sortKeys();
        }
        foreach (app(SchoolHolidayClosure::class)->daysOff() as $date => $reason) {
            if (str_starts_with($date, $month->format('Y-m').'-')) {
                $holidayDays->put((int) substr($date, -2), $reason);
            }
        }
        $holidayDays = $holidayDays->sortKeys();

        $activeHoliday = $summaryDate->isSameMonth($month) ? $holidayDays->get($summaryDate->day) : null;
        $activeHolidayDays = $activeHoliday ? $holidayDays->filter(fn ($name) => $name === $activeHoliday)->keys() : collect();

        $printing = $request->boolean('print');

        $view = view('school.attendance.teacher-monthly', compact('groups', 'month', 'filters', 'summaryMarks', 'summaryDate', 'holidayDays', 'activeHoliday', 'activeHolidayDays', 'printing'));

        return $request->ajax()
            ? response($view->fragments(['attendance-summary', 'attendance-day-actions', 'attendance-results']))->header('Cache-Control', 'private, no-store')
            : $view;
    }

    public function bulk(Request $request, string $action) {
        abort_unless($request->user()->role === 'administrator', 403);
        abort_unless(in_array($action, ['all-present', 'random', 'scan-in', 'scan-out'], true), 404);
        $session = AttendanceSession::selected($request);
        app(SchoolHolidayClosure::class)->ensureOpen(today());
        if (in_array($action, ['scan-in', 'scan-out'], true)) {
            return $this->bulkScan($request, $action, $session);
        }
        $count = DB::transaction(function () use ($request, $action, $session) {
            $teachers = AttendanceSession::teachersForDate(User::where('role', 'teacher'), today(), $session)
                ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))
                ->lockForUpdate()->get()->shuffle()->values();
            $total = $teachers->count();
            $present = (int) round($total * .7);
            $late = min($total - $present, (int) round($total * .15));
            $absent = min($total - $present - $late, (int) round($total * .1));
            $scannedTeachers = \App\Models\TeacherSessionAttendance::whereDate('date', today())
                ->when($session, fn ($q) => $q->whereIn('session', AttendanceSession::scanNames($session)))
                ->whereNotNull('scanned_at')->pluck('teacher_id')->flip();
            $checkedInRecords = DB::table('school_location_check_ins')->whereIn('teacher_attendance_id',
                TeacherAttendance::whereDate('date', today())->select('id'))->pluck('teacher_attendance_id')->flip();
            $date = today()->toDateString();
            $approvedExcuses = TeacherExcuse::where('status', 'approved')->overlapping($date, $date)->pluck('teacher_id')->flip();
            $scans = app(\App\Services\TeacherScanAttendance::class);
            $saved = 0;
            foreach ($teachers as $index => $teacher) {
                $existing = TeacherAttendance::where('teacher_id', $teacher->id)->whereDate('date', today())->first();
                if ($existing?->status === 'excused' && $approvedExcuses->has($teacher->id)) continue;
                if ($action === 'all-present') {
                    $scans->confirmScheduledAttendance($teacher, today(), $session);
                }
                if ($action === 'all-present' && $existing && (
                    $scannedTeachers->has($teacher->id) || (! $session && $checkedInRecords->has($existing->id))
                )) continue;
                $status = $action === 'all-present' || $index < $present ? 'present'
                    : ($index < $present + $late ? 'late' : ($index < $present + $late + $absent ? 'absent' : 'excused'));
                if ($action === 'all-present') {
                    if ($session) {
                        $record = \App\Models\TeacherSessionAttendance::firstOrNew(
                            ['teacher_id' => $teacher->id, 'date' => today()->toDateString(), 'session' => $session],
                        );
                        $hasSplitEvening = $session === 'Evening' && \App\Models\TeacherSessionAttendance::where('teacher_id', $teacher->id)
                            ->whereDate('date', today())->whereIn('session', ['Evening 1', 'Evening 2'])->exists();
                        if (!$record->scanned_at && !$hasSplitEvening) {
                            $record->fill(['status' => 'present'])->save();
                        }
                        // Keep the daily summary derived from each session, so a morning
                        // bulk mark cannot mark the afternoon present as well.
                        $statuses = \App\Models\TeacherSessionAttendance::where('teacher_id', $teacher->id)
                            ->whereDate('date', today())->pluck('status');
                        $status = $statuses->contains('absent') ? 'absent' : ($statuses->contains('late') ? 'late' : 'present');
                    } else {
                        \App\Models\TeacherSessionAttendance::where('teacher_id', $teacher->id)
                            ->whereDate('date', today())->whereNull('scanned_at')->update(['status' => 'present']);
                    }
                }
                $record = $existing ?? new TeacherAttendance(['teacher_id' => $teacher->id, 'date' => today()->toDateString()]);
                $record->fill([
                    'program' => $existing?->program ?? $teacher->program,
                    'status' => $status, 'recorded_by' => $session && $action === 'all-present' ? $teacher->id : $request->user()->id,
                ])->save();
                $saved++;
            }
            return $saved;
        });
        return redirect()->route('dashboard', array_filter(['session' => $session]))->with('success', $count.' teacher attendance records saved for today.');
    }

    private function bulkScan(Request $request, string $action, ?string $session)
    {
        $count = DB::transaction(function () use ($action, $session, $request) {
            $service = app(\App\Services\TeacherScanAttendance::class);
            $teachers = AttendanceSession::teachersForDate(User::where('role', 'teacher'), today(), $session)
                ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))
                ->lockForUpdate()->get();
            $excusedTeachers = $action === 'scan-in'
                ? TeacherAttendance::excusedOn(today()->toDateString())->pluck('teacher_id')->flip()
                : collect();
            $saved = 0;
            foreach ($teachers as $teacher) {
                if ($action === 'scan-in') {
                    if ($excusedTeachers->has($teacher->id)) continue;
                    foreach ($service->sessions($teacher, today()->toDateString()) as $name => $times) {
                        if (($session && !in_array($name, AttendanceSession::scanNames($session), true)) || now()->lt($times['start']) || now()->gt($times['end'])) continue;
                        $record = \App\Models\TeacherSessionAttendance::firstOrNew([
                            'teacher_id' => $teacher->id, 'date' => today()->toDateString(), 'session' => $name,
                        ]);
                        if ($record->scanned_at) continue;
                        $record->fill(['scanned_at' => now(), 'scheduled_start' => $times['start'], 'scheduled_end' => $times['end'],
                            'status' => now()->gt($times['start']->copy()->addMinutes($times['grace_minutes'])) ? 'late' : 'present'])->save();
                        $saved++;
                        $service->refresh($teacher, today()->toDateString());
                    }
                } else {
                    $records = \App\Models\TeacherSessionAttendance::where('teacher_id', $teacher->id)->whereDate('date', today())
                        ->when($session, fn ($q) => $q->whereIn('session', AttendanceSession::scanNames($session)))
                        ->whereNotNull('scanned_at')->whereNull('checked_out_at')->lockForUpdate()->get();
                    foreach ($records as $record) {
                        $end = $record->scheduled_end ?? ($service->sessions($teacher, today()->toDateString())->get($record->session)['end'] ?? null);
                        if (! $end || now()->lt($end)) continue;
                        $record->fill(['checked_out_at' => now(), 'scheduled_end' => $end])->save();
                        $saved++;
                    }
                }
            }
            \Illuminate\Support\Facades\Log::info('Administrator bulk attendance scan', [
                'administrator_id' => $request->user()->id, 'action' => $action, 'session' => $session, 'records_saved' => $saved,
            ]);
            return $saved;
        });
        return redirect()->route('dashboard', array_filter(['session' => $session]))
            ->with('success', $count.' teacher '.($action === 'scan-in' ? 'scan-in' : 'scan-out').' records saved. Existing times were preserved.');
    }

    public function index(Request $request) {
        abort_unless(in_array($request->user()->role, ['administrator', 'teacher']), 403);
        if ($request->user()->role === 'teacher') {
            return redirect()->route('timetables.index', ['view' => 'teachers']);
        }
        return view('school.attendance.teachers', $this->data($request, scheduledByDate: $request->boolean('scheduled_by_date')));
    }

    public function data(Request $request, bool $embedded = false, bool $scheduledByDate = false, bool $refreshScanAttendance = true): array {
        abort_unless(in_array($request->user()->role, ['administrator', 'teacher']), 403);
        $prefix = $embedded ? 'attendance_' : '';
        $session = AttendanceSession::selected($request, $prefix.'session');
        $filters = \Illuminate\Support\Facades\Validator::make([
            'date' => $request->input($prefix.'date'),
            'program' => $request->input($prefix.'program'),
            'search' => $request->input($prefix.'search'),
        ], ['date' => 'nullable|date_format:Y-m-d', 'program' => ['nullable', Rule::in(Program::names())], 'search' => 'nullable|string|max:100'])->validate();
        $filters['session'] = $session;
        $date = $filters['date'] ?? today()->toDateString();
        $closure = app(SchoolHolidayClosure::class);
        $holiday = $closure->holiday($date);
        if ($refreshScanAttendance) {
            app(\App\Services\TeacherScanAttendance::class)->refreshDate($date);
        }
        $reportDay = \Illuminate\Support\Carbon::parse($date);
        $population = $scheduledByDate
            ? AttendanceSession::teachersForDate(User::where('role', 'teacher'), $reportDay, $session)
            : AttendanceSession::teachers(User::where('role', 'teacher'), $session);
        if ($session) {
            $population = User::where('role', 'teacher')->where(fn ($teachers) => $teachers
                ->whereIn('users.id', $population->select('users.id'))
                ->orWhereIn('users.id', \App\Models\TeacherSessionAttendance::whereDate('date', $date)
                    ->whereIn('session', AttendanceSession::scanNames($session))->select('teacher_id')));
        }
        $sessionTeacherIds = (clone $population)->select('users.id');
        $records = TeacherAttendance::whereDate('date', $date)
            ->when($session, fn ($q) => $q->whereIn('teacher_id', clone $sessionTeacherIds))
            ->when($request->user()->role === 'teacher', fn ($q) => $q->where('teacher_id', $request->user()->id))
            ->when($filters['program'] ?? null, fn ($q, $program) => $q->where('program', $program))->get()->toBase()->keyBy('teacher_id');
        $teachers = $population
            ->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status')->orWhereIn('id', $records->keys()))
            ->when($request->user()->role === 'teacher', fn ($q) => $q->whereKey($request->user()->id))
            ->when($filters['program'] ?? null, fn ($q, $program) => $q->where(fn ($scope) => $scope->where('program', $program)->orWhereIn('id', $records->keys())))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')))
            ->orderBy('name')->get();
        $records = $records->only($teachers->pluck('id')->all());
        if ($session) {
            $sessionRecords = \App\Models\TeacherSessionAttendance::whereDate('date', $date)
                ->whereIn('session', AttendanceSession::scanNames($session))->whereIn('teacher_id', $teachers->pluck('id'))->get()
                ->groupBy('teacher_id')->map(fn ($scans) => $session === 'Evening' ? AttendanceSession::eveningScan($scans) : $scans->first())->filter();
            foreach ($sessionRecords as $record) {
                $daily = $records->get($record->teacher_id);
                if ($daily && $daily->recorded_by !== $record->teacher_id) continue;
                $display = $daily ? clone $daily : new TeacherAttendance(['teacher_id' => $record->teacher_id, 'date' => $date]);
                $display->status = $record->status;
                $records->put($record->teacher_id, $display);
            }
            // A scan in another session cannot mark this session present.
            foreach ($records as $teacherId => $record) {
                if ($record->recorded_by === $teacherId && ! $sessionRecords->contains('teacher_id', $teacherId)) $records->forget($teacherId);
            }
        }
        $counts = $records->countBy('status');
        $total = $teachers->count();
        $insights = null;
        if ($embedded && $request->user()->role === 'administrator') {
            $end = \Illuminate\Support\Carbon::parse($date);
            $history = TeacherAttendance::when($session && ! $scheduledByDate, fn ($q) => $q->whereIn('teacher_id', clone $sessionTeacherIds))->whereDate('date', '>=', $end->copy()->subDays(6)->toDateString())->whereDate('date', '<=', $date)
                ->when($filters['program'] ?? null, fn ($q, $program) => $q->where('program', $program))
                ->when($filters['search'] ?? null, fn ($q, $search) => $q->whereHas('teacher', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))))
                ->get()->groupBy(fn ($record) => $record->date->toDateString());
            $trend = collect(range(6, 0))->map(function ($offset) use ($end, $history, $closure, $session, $scheduledByDate) {
                $day = $end->copy()->subDays($offset);
                $daily = $history->get($day->toDateString(), collect());
                if ($scheduledByDate && $daily->isNotEmpty()) {
                    $eligible = AttendanceSession::teachersForDate(User::where('role', 'teacher'), $day, $session)
                        ->whereKey($daily->pluck('teacher_id')->all())->pluck('id');
                    $daily = $daily->whereIn('teacher_id', $eligible);
                }
                return ['date' => $day->toDateString(), 'label' => $day->format('D'), 'recorded' => $daily->count(), 'holiday' => $closure->holiday($day),
                    'rate' => $daily->isEmpty() ? null : (int) round($daily->where('status', 'present')->count() / $daily->count() * 100)];
            });
            $programs = $teachers->groupBy(fn ($teacher) => $records->get($teacher->id)?->program ?? $teacher->program ?? 'Unassigned')
                ->map(function ($members, $program) use ($records) {
                    $marked = $records->only($members->pluck('id')->all());
                    return ['name' => $program, 'total' => $members->count(), 'recorded' => $marked->count(),
                        'rate' => $marked->isEmpty() ? null : (int) round($marked->where('status', 'present')->count() / $marked->count() * 100)];
                })->values();
            $recent = $records->sortByDesc('updated_at')->take(3);
            $recent->each(fn ($record) => $record->loadMissing('teacher'));
            $insights = compact('trend', 'programs', 'recent', 'holiday');
        }
        $teachers = new \Illuminate\Pagination\LengthAwarePaginator($teachers->forPage(max(1, $request->integer($prefix.'page', 1)), 50)->values(), $total, 50, max(1, $request->integer($prefix.'page', 1)), ['path' => $request->url(), 'query' => $request->query(), 'pageName' => $prefix.'page', 'fragment' => 'teacher-attendance']);
        $workingHours = DB::table('teacher_working_periods')->whereIn('teacher_id', $teachers->pluck('id'))->where('unavailable', false)->orderBy('start_time')->get()->groupBy('teacher_id')->map(fn ($periods) => $periods->map(fn ($p) => substr($p->start_time, 0, 5).'–'.substr($p->end_time, 0, 5))->unique()->join(', '));
        return compact('teachers', 'records', 'counts', 'total', 'date', 'workingHours', 'filters', 'embedded', 'prefix', 'insights', 'holiday');
    }

    public function store(Request $request) {
        abort_unless($request->user()->role === 'administrator', 403);
        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'return_to' => 'nullable|in:teachers',
            'scheduled_by_date' => 'sometimes|boolean',
            'session' => ['nullable', Rule::in(AttendanceSession::OPTIONS)],
            'attendance_page' => 'nullable|integer|min:1',
            'program' => ['nullable', Rule::in(Program::names())],
            'records' => 'required|array|max:50',
            'records.*' => 'required|array:teacher_id,status,notes',
            'records.*.teacher_id' => 'required|integer|distinct',
            'records.*.status' => 'nullable|in:present,absent,late,excused',
            'records.*.notes' => 'nullable|string|max:1000',
        ]);
        app(SchoolHolidayClosure::class)->ensureOpen($data['date']);
        $saved = DB::transaction(function () use ($data, $request) {
            $query = User::where('role', 'teacher');
            $session = $data['session'] ?? null;
            $teachers = (! empty($data['scheduled_by_date'])
                ? AttendanceSession::teachersForDate($query, \Illuminate\Support\Carbon::parse($data['date']), $session)
                : AttendanceSession::teachers($query, $session))
                ->whereIn('id', array_column($data['records'], 'teacher_id'))->lockForUpdate()->get()->keyBy('id');
            $saved = 0;
            foreach ($data['records'] as $row) {
                $teacher = $teachers->get($row['teacher_id']);
                $existing = TeacherAttendance::where('teacher_id', $row['teacher_id'])->whereDate('date', $data['date'])->first();
                if (!$teacher || (!in_array($teacher->status, [null, 'active'], true) && !$existing) || (!empty($data['program']) && ($existing?->program ?? $teacher->program) !== $data['program'])) {
                    throw ValidationException::withMessages(['records' => 'Choose active teachers belonging to the selected program.']);
                }
                if (empty($row['status'])) continue;
                TeacherAttendance::updateOrCreate(['teacher_id' => $teacher->id, 'date' => $data['date']], ['program' => $existing?->program ?? $teacher->program, 'status' => $row['status'], 'notes' => $row['notes'] ?? null, 'recorded_by' => $request->user()->id]);
                $saved++;
            }
            return $saved;
        });
        if (($data['return_to'] ?? null) === 'teachers') {
            return redirect()->to(route('modules.index', array_filter(['module' => 'teachers', 'attendance_date' => $data['date'], 'attendance_session' => $data['session'] ?? null, 'attendance_program' => $data['program'] ?? null, 'attendance_page' => $data['attendance_page'] ?? null])).'#teacher-attendance')->with('success', $saved.' teacher attendance records saved.');
        }
        return redirect()->route('teacher-attendance.index', array_filter(['date' => $data['date'], 'session' => $data['session'] ?? null, 'program' => $data['program'] ?? null, 'scheduled_by_date' => $data['scheduled_by_date'] ?? null]))->with('success', $saved.' teacher attendance records saved.');
    }
}
