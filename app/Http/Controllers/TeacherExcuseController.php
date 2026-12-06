<?php

namespace App\Http\Controllers;

use App\Models\TeacherAttendance;
use App\Models\TeacherExcuse;
use App\Models\User;
use App\Services\SchoolHolidayClosure;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TeacherExcuseController extends Controller
{
    public function index(Request $request)
    {
        $isAdmin = $request->user()->role === 'administrator';
        $excuses = TeacherExcuse::with('teacher:id,name,role,gender,profile_photo_path')
            ->when(! $isAdmin, fn ($query) => $query->where('teacher_id', $request->user()->id))
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('id')->paginate(25);

        if (! $isAdmin && $request->expectsJson()) {
            return response()->json([
                'table' => view('school.attendance.teacher-excuse-table', compact('excuses', 'isAdmin'))->render(),
                'html' => $this->pendingReviewHtml($request->user()),
            ])->header('Cache-Control', 'private, no-store');
        }

        return view('school.attendance.teacher-excuses', compact('excuses', 'isAdmin'));
    }

    public function count()
    {
        return response()->json(['count' => TeacherExcuse::pending()->count()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, SchoolHolidayClosure $holidays)
    {
        $data = $request->validateWithBag('teacherExcuse', [
            'starts_on' => 'required|date_format:Y-m-d',
            'days' => 'required|integer|between:1,365',
            'reason' => 'required|string|max:1000',
            'submission_key' => 'nullable|uuid',
        ]);
        $start = CarbonImmutable::parse($data['starts_on']);
        $end = $start->addDays($data['days'] - 1);
        $teacherId = $request->user()->id;
        $excuse = DB::transaction(function () use ($teacherId, $start, $end, $data, $request, $holidays) {
            User::whereKey($teacherId)->lockForUpdate()->firstOrFail();
            $key = $data['submission_key'] ?? null;
            $existing = $key ? TeacherExcuse::where('teacher_id', $teacherId)->where('submission_key', $key)->first() : null;
            if ($existing) {
                if (!$existing->starts_on->isSameDay($start) || !$existing->ends_on->isSameDay($end) || $existing->reason !== $data['reason']) {
                    throw ValidationException::withMessages([
                        'submission_key' => __('This submission was already recorded with different details. View My Requests to check it.'),
                    ])->errorBag('teacherExcuse');
                }
                return $existing;
            }

            $request->validateWithBag('teacherExcuse', ['starts_on' => 'after_or_equal:today']);
            $this->attendanceDates($start, $end, $holidays);
            if (TeacherExcuse::where('teacher_id', $teacherId)->whereIn('status', ['pending', 'approved'])
                ->overlapping($start->toDateString(), $end->toDateString())->exists()) {
                throw ValidationException::withMessages([
                    'starts_on' => __('You already have a pending or approved request for these dates.'),
                ])->errorBag('teacherExcuse');
            }

            return TeacherExcuse::create([
                'teacher_id' => $teacherId,
                'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(),
                'reason' => $data['reason'],
                'status' => 'pending',
                'submission_key' => $key,
            ]);
        }, 3);

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $excuse->id,
                'starts_on' => $excuse->starts_on->toDateString(),
                'days' => (int) $data['days'],
                'reason' => $excuse->reason,
                'status' => $excuse->status,
                'next_key' => (string) Str::uuid(),
            ], $excuse->wasRecentlyCreated ? 201 : 200);
        }

        return redirect()->route('dashboard')->with('success', __('Excuse request submitted for review.'));
    }

    public function review(Request $request, TeacherExcuse $excuse, SchoolHolidayClosure $holidays)
    {
        $decision = $request->validate(['status' => 'required|in:approved,rejected,approved_with_pay'])['status'];
        $paidExcuse = $decision === 'approved_with_pay';
        $status = $paidExcuse ? 'approved' : $decision;

        $reviewed = DB::transaction(function () use ($request, $excuse, $status, $paidExcuse, $holidays) {
            $teacher = User::whereKey($excuse->teacher_id)->lockForUpdate()->firstOrFail();
            $excuse = TeacherExcuse::lockForUpdate()->findOrFail($excuse->id);
            if ($excuse->status !== 'pending') {
                throw ValidationException::withMessages(['status' => __('This request has already been reviewed.')]);
            }

            if ($status === 'approved') {
                foreach ($this->attendanceDates($excuse->starts_on, $excuse->ends_on, $holidays) as $date) {
                    $attendance = TeacherAttendance::where('teacher_id', $teacher->id)->whereDate('date', $date)->first()
                        ?? new TeacherAttendance(['teacher_id' => $teacher->id, 'date' => $date]);
                    $attendance->fill([
                        'program' => $attendance->program ?? $teacher->program,
                        'status' => 'excused',
                        'paid_excuse' => $paidExcuse,
                        'notes' => $excuse->reason,
                        'recorded_by' => $request->user()->id,
                    ])->save();
                }
            }

            $excuse->update([
                'status' => $status,
                'paid_excuse' => $paidExcuse,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            return $excuse->setRelation('teacher', $teacher);
        }, 3);

        return redirect()->route('teacher-excuses.index')->with('teacherExcuseReview', $this->reviewDetails($reviewed));
    }

    public function reviewNotification(Request $request)
    {
        return response()->json(['html' => $this->pendingReviewHtml($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    private function pendingReviewHtml(User $teacher): ?string
    {
        $excuse = TeacherExcuse::where('teacher_id', $teacher->id)
            ->whereIn('status', ['approved', 'rejected'])
            ->whereNotNull('reviewed_at')->whereNull('review_seen_at')
            ->orderBy('reviewed_at')->orderBy('id')->first();

        return $excuse ? view('school.attendance.teacher-excuse-review-completion', [
                'review' => $this->reviewDetails($excuse->setRelation('teacher', $teacher)),
                'seenUrl' => route('teacher-excuses.notification.seen', $excuse),
            ])->render() : null;
    }

    public function markReviewSeen(Request $request, TeacherExcuse $excuse)
    {
        abort_unless((int) $excuse->teacher_id === (int) $request->user()->id && $excuse->reviewed_at, 404);
        TeacherExcuse::whereKey($excuse->id)->whereNull('review_seen_at')->update(['review_seen_at' => now()]);

        return response()->noContent();
    }

    private function reviewDetails(TeacherExcuse $reviewed): array
    {
        return [
            'status' => $reviewed->status,
            'paid_excuse' => $reviewed->paid_excuse,
            'teacher' => $reviewed->teacher->name,
            'photo' => $reviewed->teacher->profile_photo_url,
            'date' => $reviewed->starts_on->translatedFormat('M j, Y'),
            'reviewed_at' => $reviewed->reviewed_at->translatedFormat('M j, Y H:i'),
            'days' => (int) $reviewed->starts_on->diffInDays($reviewed->ends_on) + 1,
            'reason' => $reviewed->reason,
        ];
    }

    private function attendanceDates(CarbonImmutable $start, CarbonImmutable $end, SchoolHolidayClosure $holidays): array
    {
        $closedDates = $holidays->enabled() ? array_flip($holidays->calendarDates()) : [];
        $dates = [];
        for ($day = $start; $day <= $end; $day = $day->addDay()) {
            $date = $day->toDateString();
            if (! isset($closedDates[$date])) {
                $dates[] = $date;
            }
        }

        if ($dates === []) {
            throw ValidationException::withMessages([
                'starts_on' => __('Choose a range that includes a day when the school is open.'),
            ])->errorBag('teacherExcuse');
        }

        return $dates;
    }
}
