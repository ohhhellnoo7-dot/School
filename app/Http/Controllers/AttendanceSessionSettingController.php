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
    public function edit()
    {
        return view('school.attendance.session-settings', [
            'settings' => AttendanceSessionSetting::all()->keyBy('session'),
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
        return response()->view('school.partials.school-day-off-announcements', ['showEmpty' => $request->boolean('dashboard')])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request)
    {
        $rules = ['sessions' => 'required|array:Morning,Afternoon,Evening'];
        foreach (AttendanceSession::OPTIONS as $session) {
            $rules["sessions.$session"] = 'required|array:starts_at,ends_at,grace_minutes';
            $rules["sessions.$session.starts_at"] = 'nullable|date_format:H:i';
            $rules["sessions.$session.ends_at"] = 'nullable|date_format:H:i';
            if ($request->input("sessions.$session.starts_at") && $request->input("sessions.$session.ends_at")) {
                $rules["sessions.$session.ends_at"] .= "|after:sessions.$session.starts_at";
            }
            $rules["sessions.$session.grace_minutes"] = 'required|integer|between:0,120';
        }
        $data = $request->validate($rules);
        DB::transaction(function () use ($data) {
            foreach (AttendanceSession::OPTIONS as $session) {
                AttendanceSessionSetting::updateOrCreate(['session' => $session], $data['sessions'][$session]);
            }
        });
        return redirect()->route('attendance-settings.edit')->with('success', 'Session start times saved. New scans will use these settings.');
    }
}
