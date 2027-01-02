<?php

namespace App\Services;

use App\Models\{AttendanceSessionSetting, EmployeeSalaryProfile, EveningStudyPeriod, Schedule, TeacherAttendance, TeacherSessionAttendance, User};
use App\Support\AcademicYear;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TeacherScanAttendance
{
    public function scanState(User $teacher): array
    {
        $now = now();
        $sessions = $this->sessionsForScan($teacher, $now)->sortBy('start');
        $session = $sessions->filter(fn ($times) => $times['start']->lte($now))->keys()->last()
            ?? $sessions->keys()->first();
        $record = $session ? TeacherSessionAttendance::where('teacher_id', $teacher->id)
            ->whereDate('date', $now)->where('session', $session)->first() : null;
        if (str_starts_with($session ?? '', 'Evening ')) {
            $pending = TeacherSessionAttendance::where('teacher_id', $teacher->id)->whereDate('date', $now)
                ->whereIn('session', ['Evening 1', 'Evening 2'])->whereNotNull('scanned_at')->whereNull('checked_out_at')
                ->where('scheduled_end', '<=', $now)->latest('scanned_at')->first();
            if ($pending) {
                return ['action' => 'check_out', 'label' => 'Finish work scan', 'finished' => false];
            }
        }
        $finish = $record?->scanned_at && $now->gte($record->scheduled_end ?? $sessions[$session]['end']);

        $finished = $finish && (bool) $record->checked_out_at;

        return ['action' => $finish ? 'check_out' : 'check_in',
            'label' => $finished ? 'Work finished' : ($finish ? 'Finish work scan' : 'Start work scan'),
            'finished' => $finished];
    }

    public function sessions(User $teacher, string $date): Collection
    {
        if (app(SchoolHolidayClosure::class)->holiday($date)) {
            return collect();
        }

        $day = Carbon::parse($date);
        $settings = $this->settingsFor($day);
        $eveningIds = array_filter(array_column($teacher->teacher_session_programs ?? [], 'period'));
        $eveningPeriods = $eveningIds ? EveningStudyPeriod::whereKey($eveningIds)->get() : collect();
        $lessons = Schedule::with('schoolClass')->where('teacher_id', $teacher->id)
            ->where('day', $day->format('l'))
            ->forTeacherAttendanceOn($date)
            ->where(fn ($q) => $q->whereNull('entry_type')->orWhere('entry_type', Schedule::TYPE_ACADEMIC))
            ->when($day->isWeekend(), fn ($query) => $query->forAcademicYear(AcademicYear::forDate($day)))
            ->get()->filter(fn ($lesson) => $lesson->schoolClass?->session);
        $sessions = $lessons->groupBy(fn ($lesson) => $lesson->schoolClass->session)
            ->toBase()
            ->map(function ($lessons, $session) use ($date, $day, $settings, $eveningPeriods) {
                $setting = $settings->get($session);
                $periods = $session === 'Evening' ? $eveningPeriods->filter(fn ($period) => $lessons->contains(fn ($lesson) =>
                    $lesson->schoolClass?->program === $period->program
                    && TeacherManagementService::overlaps($period->starts_at, $period->ends_at, $lesson->starts_at, $lesson->ends_at))) : collect();
                $starts = $periods->isNotEmpty() ? min($periods->min('starts_at'), $lessons->min('starts_at'))
                    : ($setting?->starts_at ?? $lessons->min('starts_at'));
                $ends = $periods->isNotEmpty() ? max($periods->max('ends_at'), $lessons->max('ends_at'))
                    : ($setting?->ends_at ?? $lessons->max('ends_at'));
                return [
                    'start' => Carbon::parse($date.' '.$starts),
                    'end' => Carbon::parse($date.' '.$ends),
                    'work_start' => Carbon::parse($date.' '.$lessons->min('starts_at')),
                    'work_end' => Carbon::parse($date.' '.$lessons->max('ends_at')),
                    'grace_minutes' => $setting?->grace_minutes ?? ($day->isWeekend() ? ($settings->get('legacy '.$session)?->grace_minutes ?? 10) : 10),
                ];
            });
        if ($sessions->has('Evening') && $this->usesSeparateEvenings($settings, $teacher, $day)) {
            $evening = $lessons->filter(fn ($lesson) => $lesson->schoolClass->session === 'Evening');
            $windows = collect();
            foreach ($evening as $lesson) {
                $slot = collect($teacher->teacher_session_programs ?? [])->filter(
                    fn ($assignment, $slot) => in_array($slot, ['evening_1', 'evening_2'], true)
                        && ($period = $eveningPeriods->find($assignment['period'] ?? null))
                        && $period->program === $lesson->schoolClass->program
                        && substr($lesson->starts_at, 0, 5) >= substr($period->starts_at, 0, 5)
                        && substr($lesson->ends_at, 0, 5) <= substr($period->ends_at, 0, 5),
                )->keys()->first();
                $period = $slot ? $eveningPeriods->find($teacher->teacher_session_programs[$slot]['period']) : null;
                $number = $slot ? (int) substr($slot, -1)
                    : (substr($lesson->starts_at, 0, 5) >= config('classrooms.chinese_evening_periods.2.starts_at') ? 2 : 1);
                $name = 'Evening '.$number;
                $windows->push(['name' => $name, 'start' => $period?->starts_at ?? $lesson->starts_at, 'end' => $period?->ends_at ?? $lesson->ends_at]);
            }
            $sessions->forget('Evening');
            foreach ($windows->groupBy('name') as $name => $periods) {
                $sessions->put($name, $this->window($date, $periods->min('start'), $periods->max('end'), $settings->get($name)));
            }
        }

        if (! $day->isWeekend() || $sessions->isNotEmpty()) {
            return $sessions;
        }

        $periods = app(TeacherManagementService::class)->periods($teacher)->where('weekday', $day->format('l'));
        if (TeacherManagementService::workingMinutes($periods) === 0) {
            return collect();
        }

        $working = $periods->where('unavailable', false);
        return collect(['Weekend' => $this->window($date, $working->min('start_time'), $working->max('end_time'), $settings->get('Weekend'))]);
    }

    private function settingsFor(Carbon $day): Collection
    {
        $settings = AttendanceSessionSetting::where('updated_at', '<=', $day->copy()->endOfDay())->get()->keyBy('session');
        if ($day->isWeekday()) return $settings;

        return $settings->mapWithKeys(fn ($setting, $key) => [
            str_starts_with($key, 'Weekend ') ? substr($key, 8) : 'legacy '.$key => $setting,
        ]);
    }

    private function usesSeparateEvenings(Collection $settings, User $teacher, Carbon $day): bool
    {
        return ($settings->has('Evening 1') || $settings->has('Evening 2'))
            && !TeacherSessionAttendance::where('teacher_id', $teacher->id)->whereDate('date', $day)
                ->where('session', 'Evening')->whereNotNull('scanned_at')->exists();
    }

    private function window(string $date, string $start, string $end, ?AttendanceSessionSetting $setting): array
    {
        return [
            'start' => Carbon::parse($date.' '.($setting?->starts_at ?? $start)),
            'end' => Carbon::parse($date.' '.($setting?->ends_at ?? $end)),
            'work_start' => Carbon::parse($date.' '.$start),
            'work_end' => Carbon::parse($date.' '.$end),
            'grace_minutes' => $setting?->grace_minutes ?? 10,
        ];
    }

    public function confirmScheduledAttendance(User $teacher, Carbon $day, ?string $session): void
    {
        foreach ($this->sessionsForScan($teacher, $day) as $name => $times) {
            if ($session !== null && !in_array($name, \App\Support\AttendanceSession::scanNames($session), true)) continue;

            $record = TeacherSessionAttendance::firstOrNew([
                'teacher_id' => $teacher->id, 'date' => $day->toDateString(), 'session' => $name,
            ]);
            $record->fill([
                'status' => $record->scanned_at ? $record->status : 'present',
                'scheduled_start' => $record->scheduled_start ?? $times['start'],
                'scheduled_end' => $record->scheduled_end ?? $times['end'],
                'admin_confirmed' => true,
            ])->save();
        }
    }

    public function scan(User $teacher): array
    {
        $now = now();
        $sessions = $this->sessionsForScan($teacher, $now);
        // A scan belongs to the ongoing session, or the next session when arriving early.
        $completed = TeacherSessionAttendance::where('teacher_id', $teacher->id)->whereDate('date', $now)
            ->whereIn('session', ['Evening 1', 'Evening 2'])->whereNotNull('checked_out_at')->pluck('session');
        $session = $sessions->except($completed->all())->sortBy('start')->filter(fn ($times) => $times['end']->gte($now))->keys()->first();
        if (! $session) {
            return ['success' => false, 'reason' => 'outside_session', 'message' => 'No remaining scheduled teaching session today. Please check in during your next scheduled session.'];
        }
        $record = TeacherSessionAttendance::firstOrNew([
            'teacher_id' => $teacher->id, 'date' => $now->toDateString(), 'session' => $session,
        ]);
        $fresh = ! $record->scanned_at;
        if ($fresh) {
            $record->fill(['scanned_at' => $now, 'scheduled_start' => $sessions[$session]['start'], 'scheduled_end' => $sessions[$session]['end'],
                'status' => $now->gt($sessions[$session]['start']->copy()->addMinutes($sessions[$session]['grace_minutes'])) ? 'late' : 'present'])->save();
        }
        $this->refresh($teacher, $now->toDateString());
        return ['success' => true, 'status' => $record->status, 'session' => $session, 'fresh' => $fresh, 'session_record_id' => $record->id,
            'already_scanned' => ! $fresh,
            'encouragement' => ! $fresh ? 'You already scanned.' : ($record->status === 'present' && $now->lte($sessions[$session]['start']->copy()->addMinutes($sessions[$session]['grace_minutes']))
                ? $this->sessionMessage($session, false) : null),
            'scanned_at' => $record->scanned_at->toIso8601String(),
            'scheduled_start' => ($record->scheduled_start ?? $sessions[$session]['start'])->toIso8601String(),
            'late_minutes' => $record->status === 'late' ? (int) floor(($record->scheduled_start ?? $sessions[$session]['start'])->diffInMinutes($record->scanned_at, false)) : 0,
            'attendance' => TeacherAttendance::where('teacher_id', $teacher->id)->whereDate('date', $now)->firstOrFail(),
            'message' => 'Scan successful. '.$session.' attendance: '.$record->status.'.'];
    }

    private function sessionsForScan(User $teacher, Carbon $now): Collection
    {
        $date = $now->toDateString();
        $sessions = $this->sessions($teacher, $date);
        if ($now->isWeekend() || $sessions->hasAny(['Evening', 'Evening 1', 'Evening 2']) || app(SchoolHolidayClosure::class)->holiday($date)
            || empty($teacher->teacher_session_programs)) {
            return $sessions;
        }

        $paidPeriods = EmployeeSalaryProfile::where('teacher_id', $teacher->id)
            ->whereDate('service_started_on', '<=', $date)->value('evening_sessions');
        if (! $paidPeriods) return $sessions;

        // Class timetable assignments can be scanned without generating absences for unscanned reference lessons.
        $evening = collect(app(TeachingAttendance::class)->assignedSessionPrograms($teacher, $now))
            ->filter(fn ($assignment) => $assignment['session'] === 'Evening' && $assignment['start']
                && ($assignment['attendanceStartsOn'] === null || $date >= $assignment['attendanceStartsOn'])
                && $assignment['classLessons']->isNotEmpty())
            ->sortBy('start')->take($paidPeriods);
        if ($evening->isEmpty()) return $sessions;
        $settings = $this->settingsFor($now);
        if ($this->usesSeparateEvenings($settings, $teacher, $now)) {
            foreach ($evening as $assignment) {
                $name = 'Evening '.substr($assignment['slot'], -1);
                $sessions->put($name, $this->window($date, $assignment['start'], $assignment['end'], $settings->get($name)));
            }

            return $sessions;
        }

        return $sessions->put('Evening', [
            'start' => Carbon::parse($date.' '.$evening->min('start')),
            'end' => Carbon::parse($date.' '.$evening->max('end')),
            'grace_minutes' => $settings->get('Evening')?->grace_minutes ?? 10,
        ]);
    }

    public function refresh(User $teacher, string $date): void
    {
        if (app(SchoolHolidayClosure::class)->holiday($date)) return;
        DB::transaction(function () use ($teacher, $date) {
            User::whereKey($teacher->id)->lockForUpdate()->firstOrFail();
            $existing = TeacherAttendance::where('teacher_id', $teacher->id)->whereDate('date', $date)->first();
            if ($existing?->status === 'excused') return;
            // Avoid generating absences retroactively for weekends before scans were enabled.
            $pastWeekend = Carbon::parse($date)->isWeekend() && $date < today()->toDateString();
            $sessions = $pastWeekend ? collect() : $this->sessions($teacher, $date);
            foreach ($sessions as $session => $times) {
                if (now()->gt($times['start']->copy()->addMinutes($times['grace_minutes']))) {
                    TeacherSessionAttendance::firstOrCreate([
                        'teacher_id' => $teacher->id, 'date' => $date, 'session' => $session,
                    ], ['status' => 'absent']);
                }
            }
            $records = TeacherSessionAttendance::where('teacher_id', $teacher->id)->whereDate('date', $date)->get();
            if ($records->whereIn('session', ['Evening 1', 'Evening 2'])->isNotEmpty()) {
                $records = $records->reject(fn ($record) => $record->session === 'Evening' && !$record->scanned_at);
            }
            if ($records->isEmpty()) return;
            // Explicit administrator marks remain authoritative in the daily summary.
            if ($existing && $existing->recorded_by !== $teacher->id) return;
            $status = $records->contains('status', 'absent') ? 'absent'
                : ($records->contains('status', 'late') ? 'late' : 'present');
            $daily = $existing ?? new TeacherAttendance(['teacher_id' => $teacher->id, 'date' => $date]);
            $daily->fill([
                'program' => $teacher->program, 'status' => $status, 'recorded_by' => $teacher->id,
            ])->save();
        });
    }

    public function checkout(User $teacher, array $location): array
    {
        app(SchoolHolidayClosure::class)->ensureOpen(today());
        $now = now();
        $records = TeacherSessionAttendance::where('teacher_id', $teacher->id)->whereDate('date', $now)
            ->whereNotNull('scanned_at')->orderByDesc('scanned_at');
        $record = (clone $records)->whereIn('session', ['Evening 1', 'Evening 2'])
            ->whereNull('checked_out_at')->where('scheduled_end', '<=', $now)->lockForUpdate()->first()
            ?? $records->lockForUpdate()->first();
        if (! $record) {
            return ['success' => false, 'message' => 'Scan Start work first. There is no check-in to finish today.'];
        }
        $end = $record->scheduled_end ?? ($this->sessions($teacher, $now->toDateString())->get($record->session)['end'] ?? null);
        if (! $record->checked_out_at && (! $end || $now->lt($end))) {
            return ['success' => false, 'message' => $end
                ? 'Your '.$record->session.' session finishes at '.$end->format('g:i A').'. Scan Finish work at or after that time.'
                : 'The session end time is unavailable. Ask an administrator to review your timetable.'];
        }
        $fresh = ! $record->checked_out_at;
        if ($fresh) {
            $record->fill($location + ['checked_out_at' => $now, 'scheduled_end' => $end])->save();
        }
        return ['success' => true, 'action' => 'check_out', 'status' => $record->status, 'session' => $record->session,
            'already_scanned' => ! $fresh,
            'encouragement' => $fresh ? $this->sessionMessage($record->session, true) : 'You already scanned.',
            'scanned_at' => $record->checked_out_at->toIso8601String(), 'checked_in_at' => $record->scanned_at->toIso8601String(),
            'scheduled_end' => $end?->toIso8601String(),
            'message' => 'Work finished. Your departure time has been saved.'];
    }

    private function sessionMessage(string $session, bool $finished): string
    {
        if ($finished) {
            return match ($session) {
                'Morning' => 'Thank you for a morning of hard work and care. You made a difference for your students. Enjoy your break!',
                'Afternoon' => 'Thank you for your hard work this afternoon. Your patience and dedication matter. Take a well-earned rest!',
                'Evening', 'Evening 1', 'Evening 2' => 'Thank you for giving your time and energy this evening. Your students are lucky to have you. Travel home safely!',
                default => 'Thank you for your hard work and dedication. Take a well-earned rest!',
            };
        }

        return match ($session) {
            'Morning' => 'Good morning! A fresh start and a chance to inspire. Thank you for being here for your students today.',
            'Afternoon' => 'Good afternoon! Bring your energy and kindness into the classroom. Every lesson can make a difference.',
            'Evening', 'Evening 1', 'Evening 2' => 'Good evening! Your dedication brightens the classroom. Have a rewarding evening with your students.',
            default => 'Welcome! Thank you for bringing your energy and care to the classroom.',
        };
    }

    public function refreshDate(string $date, ?array $teacherIds = null): void
    {
        if ($date > today()->toDateString() || app(SchoolHolidayClosure::class)->holiday($date)) return;
        User::where('role', 'teacher')->where(fn ($q) => $q->where('status', 'active')->orWhereNull('status'))
            ->when($teacherIds !== null, fn ($query) => $query->whereKey($teacherIds))
            ->each(fn ($teacher) => $this->refresh($teacher, $date));
    }
}
