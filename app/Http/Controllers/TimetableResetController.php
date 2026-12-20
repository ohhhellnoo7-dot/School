<?php

namespace App\Http\Controllers;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\ClassDraftTeachers;
use App\Services\ClassResetDraft;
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
    public function draftTeacherAvailability(Request $request, string $batch, string $slot, User $teacher, ClassResetDraft $draft, ClassDraftTeachers $teachers)
    {
        $data = $request->validate(['program' => 'required|string|max:100', 'session' => 'required|in:Morning,Afternoon,Evening']);
        abort_unless($teacher->role === 'teacher' && $teacher->status === 'active'
            && in_array($data['program'], $teacher->teachingPrograms(), true), 404);
        [$saved] = $this->draftTeacherSlot($batch, $slot, $draft);

        return response()->view('school.timetables._draft-teacher-availability', $teachers->weeklyAvailability(
            $saved, $teacher, $data['program'], $data['session']
        ))->header('Cache-Control', 'private, no-store');
    }

    public function draftTeacherCandidates(string $batch, string $slot, ClassResetDraft $draft, ClassDraftTeachers $teachers)
    {
        [$saved, , $time, $subject] = $this->draftTeacherSlot($batch, $slot, $draft);

        return response()->json([
            'subject_id' => $subject->id, 'subject' => $subject->name, 'day' => __($time['day']), 'from' => $time['from'], 'to' => $time['to'],
            'current' => $time['teacher_id'],
            'program' => SchoolClass::findOrFail($saved->timetable_owner_id)->program,
            'teachers' => $teachers->candidates($saved, $time, $subject),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function assignDraftTeacher(Request $request, string $batch, string $slot, TeacherManagementService $rules, ClassResetDraft $draft, ClassDraftTeachers $teachers)
    {
        $data = $request->validate(['teacher_id' => 'present|nullable|integer', 'subject_id' => 'required|integer']);
        $rules->locked(function () use ($batch, $slot, $draft, $teachers, $data) {
            [$saved, $snapshot, $time, $subject] = $this->draftTeacherSlot($batch, $slot, $draft);
            if ($subject->id !== (int) $data['subject_id'] || ($data['teacher_id'] !== null
                && ! $teachers->candidates($saved, $time, $subject, (int) $data['teacher_id'])->contains('assignable', true))) {
                throw ValidationException::withMessages(['teacher_id' => __('The subject changed or this teacher is no longer available. Reopen the picker to update the list.')]);
            }
            if ($data['teacher_id'] === null) {
                unset($snapshot['draft_teachers'][$slot]);
            } else {
                $snapshot['draft_teachers'][$slot] = (int) $data['teacher_id'];
            }
            DB::table('timetable_class_resets')->where('batch', $batch)->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        });

        return response()->noContent();
    }

    private function draftTeacherSlot(string $batch, string $key, ClassResetDraft $draft): array
    {
        $saved = DB::table('timetable_class_resets')->where('batch', $batch)->firstOrFail();
        $snapshot = json_decode($saved->snapshot, true, flags: JSON_THROW_ON_ERROR);
        $original = $draft->originalLessons($saved);
        $slot = $draft->availableSlots($saved, $snapshot, $original)->get($key);
        if (! $slot || ! $slot['subject_id']) {
            throw ValidationException::withMessages(['slot' => __('Choose a subject for this draft slot first.')]);
        }
        $subject = $draft->subjects($saved, $draft->minutesBySubject($original))->findOrFail($slot['subject_id']);

        return [$saved, $snapshot, $slot, $subject];
    }

    public function updateClassDraft(Request $request, string $batch, TeacherManagementService $timetables, ClassResetDraft $draft)
    {
        $data = $request->validate(['slot' => 'required|string|max:32', 'subject_id' => 'present|nullable|integer']);

        $timetables->locked(function () use ($batch, $data, $draft) {
            $query = DB::table('timetable_class_resets')->where('batch', $batch);
            $saved = $query->firstOrFail();
            $snapshot = json_decode($saved->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $original = $draft->originalLessons($saved);
            $slots = $draft->availableSlots($saved, $snapshot, $original);
            $slot = $slots->get($data['slot']);
            if (! $slot) {
                throw ValidationException::withMessages(['slot' => __('This draft slot is no longer available.')]);
            }

            $subjectId = $data['subject_id'];
            if ($slot['subject_id'] !== ($subjectId === null ? null : (int) $subjectId)) {
                unset($snapshot['draft_teachers'][$data['slot']]);
            }
            if ($subjectId !== null) {
                $savedMinutes = $draft->minutesBySubject($original);
                $subject = $draft->subjects($saved, $savedMinutes)->find($subjectId);
                if (! $subject) {
                    throw ValidationException::withMessages(['subject_id' => __('Choose a subject from this class.')]);
                }
                $weekend = $draft->usesWeekendTargets($subject->schoolClass, $original->pluck('day'));
                $target = $draft->target($subject, $savedMinutes, $snapshot, weekendTargets: $weekend);
                $otherSlots = $slots->except($data['slot'])->where('subject_id', $subjectId)->sum('minutes');
                if ($otherSlots + $slot['minutes'] > $target) {
                    throw ValidationException::withMessages(['subject_id' => __('This subject does not have enough weekly hours remaining for this slot.')]);
                }
                $snapshot['draft_subjects'][$data['slot']] = $subject->id;
            } else {
                unset($snapshot['draft_subjects'][$data['slot']]);
            }
            $query->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        });

        return response()->noContent();
    }

    public function transferDraftHour(Request $request, string $batch, TeacherManagementService $timetables, ClassResetDraft $draft)
    {
        $data = $request->validate([
            'recipient' => 'required|integer',
            'donor' => 'required|integer|different:recipient',
        ]);

        $timetables->locked(function () use ($batch, $data, $draft) {
            $query = DB::table('timetable_class_resets')->where('batch', $batch);
            $saved = $query->firstOrFail();
            $snapshot = json_decode($saved->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $original = $draft->originalLessons($saved);
            $slots = $draft->availableSlots($saved, $snapshot, $original);
            if ($slots->isEmpty()) {
                throw ValidationException::withMessages(['donor' => __('This draft is no longer available.')]);
            }

            $originalMinutes = $draft->minutesBySubject($original);
            $subjects = $draft->subjects($saved, $originalMinutes)->whereKey([$data['recipient'], $data['donor']])->get()->keyBy('id');
            if ($subjects->count() !== 2) {
                throw ValidationException::withMessages(['donor' => __('Choose two subjects from this class.')]);
            }

            $hour = ClassResetDraft::TRANSFER_MINUTES;
            $donor = $subjects[$data['donor']];
            $recipient = $subjects[$data['recipient']];
            $weekend = $draft->usesWeekendTargets($donor->schoolClass, $original->pluck('day'));
            $donorTarget = $draft->target($donor, $originalMinutes, $snapshot, weekendTargets: $weekend) - $hour;
            $donorSlots = $slots->where('subject_id', $donor->id);
            $assignedMinutes = $donorSlots->sum('minutes');
            $slot = null;
            if ($assignedMinutes > $donorTarget) {
                $slot = $donorSlots->where('minutes', $hour)->sortBy(fn ($slot) =>
                    array_search($slot['day'], TeacherManagementService::ALL_DAYS) * 1440
                    + TeacherManagementService::minute($slot['from'])
                )->last();
            }
            if ($assignedMinutes - ($slot ? $hour : 0) > $donorTarget) {
                throw ValidationException::withMessages(['donor' => __('Choose a subject with an hour available to transfer.')]);
            }

            $snapshot['draft_targets'][$donor->id] = $donorTarget;
            $snapshot['draft_targets'][$recipient->id] = $draft->target($recipient, $originalMinutes, $snapshot, weekendTargets: $weekend) + $hour;
            if ($slot) {
                $snapshot['draft_subjects'][$slot['key']] = $recipient->id;
                unset($snapshot['draft_teachers'][$slot['key']]);
            }
            $query->update(['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        });

        return response()->noContent();
    }

    public function resetClass(Request $request, TeacherManagementService $timetables, TimetableTeachingAssignments $assignments)
    {
        $data = $request->validate([
            'class' => 'required|integer',
            'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
            'password' => 'required|string|max:72',
        ]);

        $timetables->locked(function () use ($data, $assignments) {
            $settings = DB::table('timetable_reset_settings')->where('id', 1);
            $state = $settings->first();
            $this->verifyPassword($data['password'], $state->password_hash, 'password');
            $now = now();
            $class = SchoolClass::with('classGroup')->findOrFail($data['class']);
            abort_if($class->classGroup?->status === 'inactive', 404);
            $owner = $class->timetableOwner();
            $cohorts = SchoolClass::where(fn ($query) => $query->whereKey($owner->id)
                ->orWhere('shared_timetable_class_id', $owner->id))->get();
            $batch = Str::uuid()->toString();
            $scope = ['class_ids' => $cohorts->modelKeys(), 'selected_class' => $class->id, 'academic_year' => $data['academic_year']];
            $classResets = DB::table('timetable_class_resets');
            $key = ['timetable_owner_id' => $owner->id, 'academic_year' => $scope['academic_year']];
            if ((clone $classResets)->where($key)->exists()) {
                throw ValidationException::withMessages(['reset' => __('This class already has a saved reset for this year. Use Restore this class to bring its schedule back.')]);
            }
            $count = Schedule::whereIn('school_class_id', $scope['class_ids'])->forAcademicYear($scope['academic_year'])
                ->update(['cancelled_at' => $now, 'reset_batch' => $batch]);
            $snapshot = $assignments->clearClass($owner, $scope);
            if (! $count && ! $snapshot['rows'] && ! $snapshot['bookings'] && empty($snapshot['homerooms'])) {
                throw ValidationException::withMessages(['reset' => __('This class has no schedules or assignments to reset.')]);
            }
            $classResets->insert($key + ['batch' => $batch, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        });

        $completion = ['scope' => 'class', 'class' => $data['class'], 'academic_year' => $data['academic_year']];
        if ($request->expectsJson()) {
            return $this->completedJson($completion);
        }
        return redirect()->route('timetables.index', [
            'view' => 'students', 'class' => $data['class'], 'academic_year' => $data['academic_year'],
        ])->with('timetable_reset_completed', $completion);
    }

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
            $count = Schedule::forProgram('Khmer')->update(['cancelled_at' => $now, 'reset_batch' => $batch]);
            if (! $count) {
                throw ValidationException::withMessages(['reset' => __('There are no Khmer schedules to reset.')]);
            }
            $settings->update([
                'batch' => $batch, 'restore_until' => $now->copy()->addMinutes(30),
                'teaching_assignments' => json_encode($assignments->clear('Khmer'), JSON_THROW_ON_ERROR),
            ]);
        });

        $completion = ['scope' => 'bulk'];
        return $request->expectsJson() ? $this->completedJson($completion) : back()->with('timetable_reset_completed', $completion);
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
            $snapshot = $state->teaching_assignments === null
                ? null
                : json_decode($state->teaching_assignments, true, flags: JSON_THROW_ON_ERROR);
            if (isset($snapshot['class_scope'])) {
                throw ValidationException::withMessages(['renew' => __('A single-class reset can be restored from Schedule actions.')]);
            }
            $program = $snapshot['program'] ?? null;
            if (Schedule::when($program, fn ($lessons) => $lessons->forProgram($program))->exists() || Schedule::withoutGlobalScope('active')->where('renewal_batch', $state->batch)->exists()) {
                throw ValidationException::withMessages(['renew' => __('Schedules have already been added since this reset.')]);
            }

            $snapshot ??= $assignments->clear();
            if ($program && isset($data['focus_class']) && ! SchoolClass::withoutGlobalScope('unmerged')
                ->whereKey($data['focus_class'])->where('program', $program)->exists()) {
                unset($data['focus_class']);
            }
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
        $data = $request->validate([
            'batch' => 'required|uuid',
            'records_class' => 'nullable|integer',
            'records_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'],
        ]);

        $scope = $timetables->locked(function () use ($data, $assignments) {
            $classReset = DB::table('timetable_class_resets')->where('batch', $data['batch']);
            if ($saved = $classReset->first()) {
                $snapshot = json_decode($saved->snapshot, true, flags: JSON_THROW_ON_ERROR);
                $assignments->restoreClass($saved->batch, $snapshot);
                $classReset->delete();

                return $snapshot['class_scope'];
            }
            $settings = DB::table('timetable_reset_settings')->where('id', 1);
            $state = $settings->first();
            if ($state->batch !== $data['batch']) {
                throw ValidationException::withMessages(['restore' => __('This schedule reset can no longer be restored.')]);
            }
            $snapshot = $state->teaching_assignments === null
                ? null
                : json_decode($state->teaching_assignments, true, flags: JSON_THROW_ON_ERROR);
            if (isset($snapshot['class_scope'])) {
                $assignments->restoreClass($state->batch, $snapshot);
                $settings->update(['batch' => null, 'restore_until' => null, 'teaching_assignments' => null]);

                return $snapshot['class_scope'];
            }
            $program = $snapshot['program'] ?? null;
            if (Schedule::when($program, fn ($lessons) => $lessons->forProgram($program))->where(fn ($query) => $query->whereNull('renewal_batch')
                ->orWhere('renewal_batch', '!=', $state->batch))->exists()) {
                throw ValidationException::withMessages(['restore' => __('New lessons have been scheduled. Resolve those lessons before restoring the previous schedule.')]);
            }

            Schedule::where('renewal_batch', $state->batch)->update(['cancelled_at' => now()]);
            Schedule::withoutGlobalScope('active')->where('reset_batch', $state->batch)
                ->update(['cancelled_at' => null, 'reset_batch' => null]);
            if ($snapshot !== null) {
                $assignments->restore($snapshot);
            }
            $settings->update(['batch' => null, 'restore_until' => null, 'teaching_assignments' => null]);
        });

        $completion = ['operation' => 'restore', 'scope' => $scope ? 'class' : 'bulk'];
        if ($scope) {
            $completion['class'] = $scope['selected_class'] ?? $scope['class_ids'][0];
            $completion['academic_year'] = $scope['academic_year'];
        } elseif (isset($data['records_class'], $data['records_year'])) {
            $completion['class'] = $data['records_class'];
            $completion['academic_year'] = $data['records_year'];
        }

        return $request->expectsJson() ? $this->completedJson($completion) : back()->with('timetable_reset_completed', $completion);
    }

    private function completedJson(array $completion)
    {
        return response()->json($completion + [
            'actions' => view('school.timetables._reset-controls', [
                'allowClassReset' => true, 'view' => 'students', 'selected' => null,
            ])->render(),
        ]);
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
