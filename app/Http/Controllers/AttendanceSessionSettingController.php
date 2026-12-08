<?php

namespace App\Http\Controllers;

use App\Models\AttendanceSessionSetting;
use App\Models\SchoolDayOff;
use App\Support\AttendanceSession;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceSessionSettingController extends Controller
{
    public function edit(Request $request)
    {
        $schedule = $request->validate(['schedule' => 'nullable|in:weekday,weekend'])['schedule'] ?? 'weekday';
        $saved = AttendanceSessionSetting::all()->keyBy('session');
        return view('school.attendance.session-settings', [
            'schedule' => $schedule,
            'sessions' => AttendanceSessionSetting::workSessions($schedule),
            'settings' => collect(AttendanceSessionSetting::workSessions($schedule))->mapWithKeys(fn ($session) => [
                $session => $saved->get(AttendanceSessionSetting::settingKey($schedule, $session))
                    ?? ($schedule === 'weekday' && $session === 'Evening 1' && $saved->has('Evening')
                        ? (clone $saved->get('Evening'))->fill([
                            'ends_at' => substr((string) $saved->get('Evening')->ends_at, 0, 5) <= config('classrooms.chinese_evening_periods.2.starts_at')
                                ? $saved->get('Evening')->ends_at : null,
                        ]) : null),
            ]),
            'daysOff' => SchoolDayOff::active()->orderByDesc('starts_on')->get(),
        ]);
    }

    public function storeDayOff(Request $request)
    {
        $data = $request->validateWithBag('dayOff', [
            'starts_on' => 'required|date_format:Y-m-d',
            'days' => 'required|integer|between:1,365',
            'reason' => 'required|string|max:255',
        ]);
        $start = CarbonImmutable::parse($data['starts_on']);
        $end = $start->addDays((int) $data['days'] - 1);
        DB::transaction(function () use ($start, $end, $data, $request) {
            DB::table('school_holiday_settings')->where('id', 1)->lockForUpdate()->first();
            if (SchoolDayOff::active()->where('starts_on', '<=', $end->toDateString())
                ->where('ends_on', '>=', $start->toDateString())->exists()) {
                throw ValidationException::withMessages([
                    'starts_on' => __('These dates overlap an existing school day off.'),
                ])->errorBag('dayOff');
            }
            SchoolDayOff::create([
                'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString(),
                'reason' => $data['reason'], 'created_by' => $request->user()->id,
            ]);
        });

        return redirect()->route('attendance-settings.edit')->with('success', __('School day off saved.'));
    }

    public function cancelDayOff(Request $request, SchoolDayOff $dayOff)
    {
        SchoolDayOff::active()->whereKey($dayOff->id)->update(['cancelled_at' => now()]);

        if ($request->expectsJson()) {
            return response()->json(['message' => __('School day off cancelled.')]);
        }

        return redirect()->route('attendance-settings.edit')->with('success', __('School day off cancelled.'));
    }

    public function dayOffAnnouncements(Request $request)
    {
        return response()->view('school.partials.school-day-off-announcements', [
            'showEmpty' => $request->boolean('dashboard'),
            'showTuitionDue' => $request->boolean('dashboard') && $request->boolean('tuition_due'),
        ])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request)
    {
        $schedule = $request->validate(['schedule' => 'nullable|in:weekday,weekend'])['schedule'] ?? 'weekday';
        $sessions = !$request->filled('schedule') && $request->has('sessions.Evening')
            ? AttendanceSession::OPTIONS : AttendanceSessionSetting::workSessions($schedule);
        $rules = ['sessions' => 'required|array:'.implode(',', $sessions)];
        foreach ($sessions as $session) {
            $rules["sessions.$session"] = 'required|array:starts_at,ends_at,grace_minutes';
            $rules["sessions.$session.starts_at"] = 'nullable|date_format:H:i';
            $rules["sessions.$session.ends_at"] = 'nullable|date_format:H:i';
            if ($request->input("sessions.$session.starts_at") && $request->input("sessions.$session.ends_at")) {
                $rules["sessions.$session.ends_at"] .= "|after:sessions.$session.starts_at";
            }
            $rules["sessions.$session.grace_minutes"] = 'required|integer|between:0,120';
        }
        $data = $request->validate($rules);
        $firstEnd = $data['sessions']['Evening 1']['ends_at'] ?? null;
        $secondStart = $data['sessions']['Evening 2']['starts_at'] ?? null;
        if ($firstEnd && $secondStart && $firstEnd > $secondStart) {
            throw ValidationException::withMessages(['sessions.Evening 2.starts_at' => __('Evening 2 must start at or after Evening 1 finishes.')]);
        }
        DB::transaction(function () use ($data, $sessions, $schedule) {
            foreach ($sessions as $session) {
                AttendanceSessionSetting::updateOrCreate([
                    'session' => AttendanceSessionSetting::settingKey($schedule, $session),
                ], $data['sessions'][$session]);
            }
        });
        return redirect()->route('attendance-settings.edit', $schedule === 'weekend' ? ['schedule' => $schedule] : [])
            ->with('success', 'Session start times saved. New scans will use these settings.');
    }
}
