<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\User;
use App\Services\KhmerHomerooms;
use App\Services\TeacherManagementService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class HomeroomTeacherController extends Controller
{
    public function index(Request $request, KhmerHomerooms $homerooms)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'teacher' => 'nullable|integer',
            'vacancy' => 'nullable|integer',
            'view' => 'nullable|in:classes',
        ]);
        $allGroups = ClassGroup::forProgram('Khmer')->with(['homeroomTeacher', 'secondHomeroomTeacher'])
            ->orderBy('grade')->orderBy('section')->get()->keyBy('id');
        $groups = $allGroups->where('status', 'active');
        $showClasses = ($filters['view'] ?? null) === 'classes';
        $assignments = $groups->groupBy(fn (ClassGroup $group) => array_keys($group->homeroomAssignments()));
        $teachers = $this->khmerTeachers()->orderBy('name')
            ->when(filled($filters['search'] ?? null), fn ($query) => $query->where('name', 'like', '%'.trim($filters['search']).'%'))
            ->get(['id', 'name']);
        $teacher = isset($filters['teacher']) ? $this->khmerTeachers()->findOrFail($filters['teacher']) : null;
        $classes = $teacher ? $homerooms->taughtClasses($teacher)->with('classGroup')->orderBy('name')->orderBy('section')->orderBy('session')->get() : collect();
        $classSessions = $classes->groupBy(fn ($class) => $class->class_group_id ?? $class->program.':'.$class->grade_section)
            ->map(fn ($cohorts) => $cohorts->pluck('session')->filter()->unique()->count());
        $swapTargets = $groups->whereIn('id', $classSessions->keys())
            ->flatMap(fn (ClassGroup $group) => $group->homeroomTeachers()
                ->filter(fn (User $candidate) => $candidate->id !== $teacher?->id
                    && $candidate->role === 'teacher' && $candidate->program === 'Khmer')
                ->map(fn (User $candidate) => [
                    'group' => $group,
                    'teacher' => $candidate,
                    'sessions' => $group->homeroomAssignments()[$candidate->id],
                    'teaching_sessions' => $classSessions[$group->id],
                ])->filter(fn ($target) => $target['teaching_sessions'] >= 1
                    && $target['teaching_sessions'] <= $target['sessions'])->values());
        $vacancies = $groups->filter(fn (ClassGroup $group) => $group->homeroomAssignments() === []);
        $vacancy = $vacancies->firstWhere('id', $filters['vacancy'] ?? null);
        $teachersByHomeroom = $assignments->get($teacher?->id, collect())
            ->mapWithKeys(fn (ClassGroup $group) => [$group->id => $homerooms->teachersForClass($group)->flip()]);
        $candidates = $vacancy ? $this->khmerTeachers()->where('status', 'active')
            ->whereIn('id', $homerooms->teachersForClass($vacancy))
            ->whereNotIn('id', $assignments->keys())->orderBy('name')->get(['id', 'name']) : collect();

        return view('school.modules._homeroom-manager', compact(
            'teachers', 'teacher', 'assignments', 'classes', 'classSessions', 'groups', 'allGroups', 'showClasses',
            'swapTargets', 'teachersByHomeroom', 'vacancies', 'vacancy', 'candidates',
        ));
    }

    public function update(Request $request, ClassGroup $classGroup, KhmerHomerooms $homerooms, TeacherManagementService $management)
    {
        $data = $request->validate([
            'action' => 'required|in:assign,swap,stop',
            'expected_teacher' => 'required|integer|min:0',
            'expected_sessions' => 'required|integer|between:0,2',
            'teacher_id' => 'required_if:action,assign|integer',
            'target' => 'required_if:action,swap|string|regex:/^\d+:\d+:\d+$/',
            'sessions_to_swap' => 'required_if:action,swap|integer|between:1,2',
            'sessions_to_stop' => 'required_if:action,stop|integer|between:1,2',
        ]);

        $message = $management->locked(function () use ($classGroup, $data, $homerooms) {
            $groups = ClassGroup::forProgram('Khmer')->active();
            $group = (clone $groups)->findOrFail($classGroup->id);
            $source = $group->homeroomAssignments();
            $teacherId = (int) $data['expected_teacher'];
            $sourceSessions = $source[$teacherId] ?? 0;
            if ($sourceSessions !== (int) $data['expected_sessions']) {
                $this->reject('This assignment changed. Reopen the manager and try again.');
            }
            if ($data['action'] === 'assign') {
                $teacher = $this->khmerTeachers()->where('status', 'active')->findOrFail($data['teacher_id']);
                if ($source || $groups->where(fn ($assigned) => $assigned->where('homeroom_teacher_id', $teacher->id)
                    ->orWhere('second_homeroom_teacher_id', $teacher->id))->exists()) {
                    $this->reject('Choose an unassigned class and a teacher without a homeroom.');
                }
                if (!$homerooms->teachersForClass($group)->contains($teacher->id)) {
                    $this->reject('The replacement teacher must teach a subject in this class.');
                }
                $homerooms->changeAssignment($group, [$teacher->id => KhmerHomerooms::SESSIONS]);
                return 'Assigned '.$teacher->name.' to '.$group->display_name.'.';
            }

            $teacher = $this->khmerTeachers()->findOrFail($teacherId);
            if ($data['action'] === 'stop') {
                if ($data['sessions_to_stop'] > $sourceSessions) {
                    $this->reject('Choose a number of sessions the teacher still has.');
                }
                $source[$teacherId] -= $data['sessions_to_stop'];
                $homerooms->changeAssignment($group, $source);
                return 'Stopped '.$data['sessions_to_stop'].' homeroom session(s) for '.$teacher->name.' in '.$group->display_name.'.';
            }

            [$targetId, $targetTeacherId, $targetSessions] = array_map('intval', explode(':', $data['target']));
            $target = $groups->findOrFail($targetId);
            $destination = $target->homeroomAssignments();
            $other = $this->khmerTeachers()->findOrFail($targetTeacherId);
            $sessions = (int) $data['sessions_to_swap'];
            $teachingSessions = $homerooms->taughtClasses($teacher)->where('class_group_id', $target->id)
                ->where('session', '<>', '')->distinct()->count('session');
            if ($target->is($group) || $other->is($teacher) || ($destination[$targetTeacherId] ?? 0) !== $targetSessions
                || $sessions > min($sourceSessions, $targetSessions)
                || $sessions !== $teachingSessions) {
                $this->reject('Choose a class where the teacher works the selected number of sessions and both teachers can swap that many.');
            }
            if (!$homerooms->teachersForClass($group)->contains($other->id)) {
                $this->reject('Both teachers must teach a subject in the class they would take over.');
            }
            $source[$teacherId] -= $sessions;
            $source[$targetTeacherId] = ($source[$targetTeacherId] ?? 0) + $sessions;
            $destination[$targetTeacherId] -= $sessions;
            $destination[$teacherId] = ($destination[$teacherId] ?? 0) + $sessions;
            $homerooms->changeAssignment($group, $source);
            $homerooms->changeAssignment($target, $destination);
            return 'Swapped '.$sessions.' homeroom '.($sessions === 1 ? 'session' : 'sessions')
                .'. '.$teacher->name.' moved to '.$target->display_name.' and '.$other->name.' moved to '.$group->display_name.'.';
        });

        return response()->json(['message' => $message]);
    }

    private function khmerTeachers(): Builder
    {
        return User::query()->where('role', 'teacher')->where('program', 'Khmer');
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['homeroom' => $message]);
    }
}
