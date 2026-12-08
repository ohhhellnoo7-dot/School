<?php

namespace App\Http\Controllers;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Services\TeacherManagementService;
use App\Services\TimetableClassSwap;
use App\Services\TimetableRenewalService;
use App\Services\TimetableTeachingAssignments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TimetableResetController extends Controller
{
    public function reset(Request $request, TeacherManagementService $timetables, TimetableTeachingAssignments $assignments)
    {
        $data = $request->validate(['password' => 'required|string|max:72']);

        $timetables->locked(function () use ($data, $assignments) {
            $settings = DB::table('timetable_reset_settings')->where('id', 1);
            $state = $settings->first();
            $this->verifyPassword($data['password'], $state->password_hash, 'password');
            $now = now();
            if ($state->restore_until && $now->lt($state->restore_until)) {
                throw ValidationException::withMessages(['reset' => __('A schedule reset can still be restored. Restore it or wait until its undo window ends.')]);
            }

            $batch = Str::uuid()->toString();
            $count = Schedule::query()->update(['cancelled_at' => $now, 'reset_batch' => $batch]);
            if (! $count) {
                throw ValidationException::withMessages(['reset' => __('There are no schedules to reset.')]);
            }
            $settings->update([
                'batch' => $batch, 'restore_until' => $now->copy()->addMinutes(30),
                'teaching_assignments' => json_encode($assignments->clear(), JSON_THROW_ON_ERROR),
            ]);
        });

        return back()->with('success', __('All schedules were reset. You can renew or restore the saved timetable.'));
    }

    public function renew(Request $request, TeacherManagementService $timetables, TimetableRenewalService $renewal, TimetableTeachingAssignments $assignments, TimetableClassSwap $swap)
    {
        $data = $request->validate([
            'batch' => 'required|uuid',
            'swap_classes' => 'sometimes|boolean',
            'focus_class' => 'nullable|integer|exists:school_classes,id',
            'focus_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
        ]);

        $count = $timetables->locked(function () use ($data, $renewal, $assignments, $swap) {
            $settings = DB::table('timetable_reset_settings')->where('id', 1);
            $state = $settings->first();
            if ($state->batch !== $data['batch']) {
                throw ValidationException::withMessages(['renew' => __('This schedule reset can no longer be renewed.')]);
            }
            if (Schedule::exists() || Schedule::withoutGlobalScope('active')->where('renewal_batch', $state->batch)->exists()) {
                throw ValidationException::withMessages(['renew' => __('Schedules have already been added since this reset.')]);
            }

            $snapshot = $state->teaching_assignments === null
                ? $assignments->clear()
                : json_decode($state->teaching_assignments, true, flags: JSON_THROW_ON_ERROR);
            $class = isset($data['focus_class'])
                ? SchoolClass::withoutGlobalScope('unmerged')->findOrFail($data['focus_class'])->timetableOwnerId()
                : null;
            if ($data['swap_classes'] ?? false) {
                [$left, $right, $count] = $swap->renew($state->batch, $class, $data['focus_year'] ?? \App\Support\AcademicYear::current());
                $assignments->swapHomerooms($left, $right, $snapshot);
            } else {
                $count = $renewal->renew($state->batch, $class, $data['focus_year'] ?? null);
                $assignments->restoreHomerooms($snapshot);
            }
            $settings->update(['teaching_assignments' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
            $assignments->publish($state->batch, $snapshot);

            return $count;
        });

        $next = isset($data['focus_class'])
            ? redirect()->route('timetables.index', array_filter([
                'view' => 'students',
                'class' => $data['focus_class'],
                'academic_year' => $data['focus_year'] ?? null,
            ]))
            : back();

        if ($data['swap_classes'] ?? false) {
            return $next->with('success', __('Class timetables and homeroom assignments swapped. Lessons moved: :count.', ['count' => $count]));
        }

        return $next->with('success', __('New schedules published. Lessons assigned to a different teacher: :count.', ['count' => $count]));
    }

    public function restore(Request $request, TeacherManagementService $timetables, TimetableTeachingAssignments $assignments)
    {
        $data = $request->validate(['batch' => 'required|uuid']);

        $timetables->locked(function () use ($data, $assignments) {
            $settings = DB::table('timetable_reset_settings')->where('id', 1);
            $state = $settings->first();
            if ($state->batch !== $data['batch']) {
                throw ValidationException::withMessages(['restore' => __('This schedule reset can no longer be restored.')]);
            }
            if (Schedule::where(fn ($query) => $query->whereNull('renewal_batch')
                ->orWhere('renewal_batch', '!=', $state->batch))->exists()) {
                throw ValidationException::withMessages(['restore' => __('New lessons have been scheduled. Resolve those lessons before restoring the previous schedule.')]);
            }

            Schedule::where('renewal_batch', $state->batch)->update(['cancelled_at' => now()]);
            Schedule::withoutGlobalScope('active')->where('reset_batch', $state->batch)
                ->update(['cancelled_at' => null, 'reset_batch' => null]);
            if ($state->teaching_assignments !== null) {
                $assignments->restore(json_decode($state->teaching_assignments, true, flags: JSON_THROW_ON_ERROR));
            }
            $settings->update(['batch' => null, 'restore_until' => null, 'teaching_assignments' => null]);
        });

        return back()->with('success', __('The previous schedules were restored.'));
    }

    public function updatePassword(Request $request, TeacherManagementService $timetables)
    {
        $data = $request->validate([
            'current_password' => 'required|string|max:72',
            'password' => 'required|string|min:4|max:72|confirmed',
        ]);
        if (strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => __('Use a shorter reset password.')]);
        }

        $timetables->locked(function () use ($data) {
            $settings = DB::table('timetable_reset_settings')->where('id', 1);
            $this->verifyPassword($data['current_password'], $settings->first()->password_hash, 'current_password');
            $settings->update(['password_hash' => Hash::make($data['password'])]);
        });

        return back()->with('success', __('The timetable reset password was changed.'));
    }

    private function verifyPassword(string $password, string $hash, string $field): void
    {
        if (strlen($password) > 72 || ! password_verify($password, $hash)) {
            throw ValidationException::withMessages([$field => __('The reset password is incorrect.')]);
        }
    }
}
