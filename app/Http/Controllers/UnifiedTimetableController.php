<?php

namespace App\Http\Controllers;

use App\Models\{ClassGroup, Classroom, ClassroomBooking, Program, Schedule, SchoolClass, Student, Subject, User};
use App\Services\{ClassResetDraft, LessonManagementService, RotationTimetableGenerator, TeacherManagementService, TimetableDiagnostics, UnifiedTimetableGenerator};
use App\Support\{AcademicYear, TeacherSessionPrograms, TimetableGrid};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UnifiedTimetableController extends Controller
{
    public function teacherSessions(Request $request, TeacherSessionPrograms $sessions, TeacherManagementService $rules, LessonManagementService $lessons)
    {
        $data = $request->validate([
            'class_days' => 'sometimes|in:weekday,weekend',
            'add_weekend' => 'sometimes|boolean',
            'academic_year' => 'required|regex:/^\d{4}-\d{4}$/',
            'subject' => 'nullable|string|max:255',
            'lesson' => 'nullable|integer',
            'class_session' => 'nullable|in:Morning,Afternoon,Evening',
            'class_id' => 'nullable|integer',
            'swap_teacher' => 'nullable|integer|min:0',
            'swap_subject' => 'exclude_if:whole_class,1|required_with:swap_teacher|integer',
            'whole_class' => 'sometimes|in:1',
            'period_id' => 'sometimes|integer|min:1',
        ]);
        return response($this->teacherPanel($data, $sessions, $rules, $lessons))
            ->header('Cache-Control', 'private, no-store');
    }

    private function teacherPanel(array $data, TeacherSessionPrograms $sessions, TeacherManagementService $rules, LessonManagementService $lessons)
    {
        $teachers = User::where('role', 'teacher')->where('status', 'active')->orderBy('name')->get();
        $assignmentLesson = isset($data['lesson']) ? Schedule::forAcademicYear($data['academic_year'])
            ->with(['subject', 'schoolClass'])->find($data['lesson']) : null;
        if ($assignmentLesson && ($assignmentLesson->isRelaxation() || ! $assignmentLesson->schoolClass
            || $assignmentLesson->subject?->name !== ($data['subject'] ?? null))) {
            $assignmentLesson = null;
        }
        $classAssignments = collect();
        $wholeClass = isset($data['whole_class']);
        $classDays = $data['class_days'] ?? null;
        $selectedDays = $classDays === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
        if ($classDays && $assignmentLesson && !in_array($assignmentLesson->day, $selectedDays, true)) {
            $assignmentLesson = null;
        }
        if ($wholeClass) {
            abort_unless(isset($data['class_id'], $data['swap_teacher']), 422);
            $owner = SchoolClass::findOrFail($data['class_id'])->timetableOwner();
            $all = $lessons->classSwapSlots($owner, $data['academic_year'], (int) $data['swap_teacher'], $classDays, periodId: $data['period_id'] ?? null);
            $classAssignments->put('all', ['slots' => $all, 'version' => $lessons->assignmentVersion($all)]);
        } elseif (isset($data['class_id'], $data['subject'])) {
            $owner = SchoolClass::findOrFail($data['class_id'])->timetableOwner();
            $classAssignments = Schedule::forAcademicYear($data['academic_year'])
                ->when($classDays, fn ($query) => $query->whereIn('day', $selectedDays))
                ->where('school_class_id', $owner->id)->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->whereHas('subject', fn ($q) => $q->where('name', $data['subject'])->where('school_class_id', $owner->id))
                ->with(['teacher', 'subject', 'schoolClass'])->get()
                ->groupBy(fn ($slot) => $slot->subject_id.'-'.($slot->teacher_id ?? 0))
                ->map(fn ($slots) => ['slots' => $slots, 'version' => $lessons->assignmentVersion($slots)]);
        }
        $swapSlots = collect();
        $swapErrors = [];
        $weekendCandidates = collect();
        $exchangeOptions = collect();
        $subjectExchangeOptions = collect();
        $programSubjects = $wholeClass ? [] : collect($rules->programFormOptions())->map(fn ($options) => $options['subjects'])->all();
        $targetDay = $assignmentLesson?->day ?? data_get($classAssignments->first(), 'slots.0.day');
        $targetWeekend = $classDays ? $classDays === 'weekend'
            : (in_array($targetDay, TeacherManagementService::WEEKEND_DAYS, true)
                || (isset($owner) && $owner->classGroup?->class_days === 'weekend'));
        $addWeekend = $targetWeekend && !$wholeClass && !$assignmentLesson && empty($data['subject']) && !empty($data['add_weekend']);
        if ($targetWeekend) {
            $working = Schedule::forAcademicYear($data['academic_year'])
                ->whereIn('day', TeacherManagementService::WEEKEND_DAYS)
                ->whereNotNull('subject_id')->whereNotNull('teacher_id')->distinct()->pluck('teacher_id')->flip();
            $teachers = $teachers->filter(fn ($teacher) => $addWeekend !== (
                !empty($teacher->weekend_teaching['program']) || !empty($teacher->weekend_teaching['sessions'])
                || $working->has($teacher->id)
            ))->values();
        }
        if (!$wholeClass && filled($data['subject'] ?? null)) {
            $teachers = $teachers->filter(fn (User $teacher) => $rules->timetableSubjects($teacher, $targetWeekend, $programSubjects)->containsStrict($data['subject']));
        }
        if (isset($data['swap_teacher'])) {
            $key = $wholeClass ? 'all' : $data['swap_subject'].'-'.$data['swap_teacher'];
            abort_unless($classAssignments->has($key), 409);
            $classAssignments = $classAssignments->only([$key]);
            $swapSlots = $classAssignments->first()['slots'];
            $assignmentLesson = null;
            if ($wholeClass && $classDays && ($data['swap_teacher'] || $targetWeekend)) {
                $exchangeOptions = $lessons->exchangeOptions($owner, $data['academic_year'], $classDays, $data['period_id'] ?? null);
            }
            $teachers = $teachers->reject(fn ($teacher) => $teacher->id === (int) $data['swap_teacher']);
            $findingTeacher = $wholeClass && !(int) $data['swap_teacher'];
            if ($findingTeacher && $targetWeekend) $weekendCandidates = $teachers;
            if ($wholeClass && $owner->session !== 'Evening') {
                $swapErrors = $lessons->classTeacherErrors($teachers, $swapSlots, $data['academic_year'], $findingTeacher);
            } else {
                $replacing = $swapSlots->modelKeys();
                foreach ($teachers as $teacher) {
                    foreach ($swapSlots as $slot) {
                        try {
                            $lessons->checkUnassignedTeacher($slot, $teacher, $data['academic_year'], $replacing, $wholeClass);
                        } catch (ValidationException $exception) {
                            $swapErrors[$teacher->id][$slot->id] = $exception->validator->errors()->first();
                            if ($findingTeacher) break;
                        }
                    }
                }
            }
            if (!$wholeClass && $swapSlots->isNotEmpty() && $owner->program === 'Khmer') {
                $subjectExchangeOptions = $lessons->subjectExchangeOptions($swapSlots, $teachers, $data['academic_year']);
            }
            $teachers = $findingTeacher
                ? $teachers->reject(fn ($teacher) => isset($swapErrors[$teacher->id]))->values()
                : $teachers->sortBy(fn ($teacher) => count($swapErrors[$teacher->id] ?? []));
        }
        $assignmentErrors = [];
        $assignmentVersion = null;
        if ($assignmentLesson && ! $assignmentLesson->teacher_id) {
            $assignmentVersion = $lessons->version($assignmentLesson);
            foreach ($teachers as $teacher) {
                try {
                    $lessons->checkUnassignedTeacher($assignmentLesson, $teacher, $data['academic_year']);
                } catch (ValidationException $exception) {
                    $assignmentErrors[$teacher->id] = $exception->validator->errors()->first();
                }
            }
        }
        $showDays = empty($data['subject']) && ! $assignmentLesson && $swapSlots->isEmpty();
        $weekend = $showDays ? ($data['class_days'] ?? 'weekday') === 'weekend'
            : $targetWeekend;
        $days = $weekend ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
        $scheduledSessions = DB::query()
            ->fromSub(Schedule::forAcademicYear($data['academic_year'])
                ->where(fn ($query) => $query->whereNull('entry_type')->orWhere('entry_type', '!=', Schedule::TYPE_RELAXATION))
                ->select('id', 'teacher_id', 'school_class_id', 'subject_id', 'day', 'starts_at', 'ends_at', 'room')->toBase(), 'schedules')
            ->when($showDays || $classDays, fn ($query) => $query->whereIn('schedules.day', $days))
            ->whereIn('schedules.teacher_id', ($weekendCandidates->isEmpty() ? $teachers : $weekendCandidates)->modelKeys())
            ->join('school_classes', 'school_classes.id', '=', 'schedules.school_class_id')
            ->leftJoin('subjects', 'subjects.id', '=', 'schedules.subject_id')
            ->whereNotNull('school_classes.session')->whereNotNull('school_classes.program')
            ->select('schedules.id', 'schedules.teacher_id', 'schedules.school_class_id', 'school_classes.name as class_name', 'school_classes.section as class_section', 'subjects.name as subject_name', 'school_classes.session', 'school_classes.program', 'schedules.day', 'schedules.starts_at', 'schedules.ends_at', 'schedules.room')
            ->distinct()->get()->groupBy('teacher_id');
        // Keep teachers with existing lessons searchable without making them assignable.
        $scheduledMatches = $weekendCandidates->diff($teachers)->filter(fn ($teacher) =>
            $scheduledSessions->get($teacher->id, collect())->contains(fn ($lesson) =>
                $lesson->program === $owner->program && $lesson->session === $owner->session));
        // Only offer exchanges that release the conflicting lessons on both sides.
        if ($exchangeOptions->isNotEmpty()) {
            $currentLessons = Schedule::forAcademicYear($data['academic_year'])
                ->where('teacher_id', $data['swap_teacher'])->whereNotIn('id', $swapSlots->modelKeys())
                ->get(['day', 'starts_at', 'ends_at']);
            $overlaps = fn ($a, $b) => $a->day === $b->day
                && TeacherManagementService::overlaps($a->starts_at, $a->ends_at, $b->starts_at, $b->ends_at);
            $exchangeOptions = $exchangeOptions->map(function ($options, $id) use ($scheduledSessions, $swapSlots, $currentLessons, $overlaps, $days) {
                $commitments = $scheduledSessions->get($id, collect())->whereIn('day', $days);
                return $options->reject(function ($option) use ($commitments, $swapSlots, $currentLessons, $overlaps) {
                    $destination = $option['slots'];
                    return $destination->contains(fn ($lesson) => $currentLessons->contains(fn ($other) => $overlaps($lesson, $other)))
                        || $commitments->whereNotIn('id', $destination->modelKeys())
                            ->contains(fn ($lesson) => $swapSlots->contains(fn ($target) => $overlaps($lesson, $target)));
                });
            });
        }
        $slots = array_filter($sessions->slots());
        $schoolPrograms = Program::names();
        $khmerSubjects = $programSubjects['Khmer'] ?? [];
        if ($weekend) {
            $schoolPrograms = array_diff($schoolPrograms, ['Khmer']);
            $slots = array_filter(array_map(fn ($options) => array_diff_key($options, ['Khmer' => true]), $slots));
        }
        $primaryQualifications = DB::table('teacher_qualifications')->whereIn('teacher_id', $teachers->modelKeys())
            ->orderBy('slot')->get(['teacher_id', 'subject_name'])->groupBy('teacher_id');
        $programs = collect($schoolPrograms)
            ->when(! $weekend, fn ($list) => $list->merge($teachers->flatMap(fn (User $teacher) => $teacher->teachingPrograms())))
            ->merge($scheduledSessions->flatten(1)->pluck('program'))->unique()->sort();

        $classSession = $swapSlots->first()?->schoolClass->session ?? $assignmentLesson?->schoolClass->session ?? $data['class_session'] ?? null;
        $selectedSubject = $data['subject'] ?? null;
        return view('school.timetables._edit-teacher-sessions', compact(
            'exchangeOptions', 'subjectExchangeOptions', 'wholeClass', 'classDays', 'weekend', 'days', 'showDays', 'programSubjects', 'teachers', 'scheduledSessions', 'slots', 'programs', 'schoolPrograms', 'khmerSubjects', 'primaryQualifications',
            'assignmentLesson', 'assignmentErrors', 'assignmentVersion', 'classSession', 'classAssignments', 'swapSlots', 'swapErrors', 'scheduledMatches', 'addWeekend', 'selectedSubject',
        ));
    }

    public function changeClassTeacher(Request $request, Subject $subject, LessonManagementService $lessons)
    {
        if ($request->input('operation') === 'stop_sessions') {
            $data = $request->validate([
                'academic_year' => 'required|regex:/^\d{4}-\d{4}$/',
                'current_teacher' => 'required|integer|min:1',
                'versions' => 'required|array|min:1|max:2',
                'class_days' => 'sometimes|in:weekday,weekend',
                'versions.*' => 'required|string|size:64',
            ]);
            $lessons->stopClassSessions($subject, $data['academic_year'], (int) $data['current_teacher'], $data['versions'], $data['class_days'] ?? 'weekday');

            return response()->noContent();
        }
        $data = $request->validate([
            'academic_year' => 'required|regex:/^\d{4}-\d{4}$/',
            'version' => 'required|string|size:64',
            'current_teacher' => 'required|integer|min:0',
            'operation' => 'required|in:unassign,replace,exchange,exchange_subject',
            'period_id' => 'sometimes|integer|min:1',
            'exchange_class' => 'required_if:operation,exchange|integer|min:1',
            'exchange_version' => 'required_if:operation,exchange|string|size:64',
            'exchange_lessons' => 'required_if:operation,exchange_subject|array|min:1',
            'exchange_lessons.*' => 'integer|min:1',
            'exchange_lesson_version' => 'required_if:operation,exchange_subject|string|size:64',
            'source_lessons' => 'required_if:operation,exchange_subject|array|min:1',
            'source_lessons.*' => 'integer|min:1',
            'cover_teacher' => 'sometimes|required|integer|min:0|different:teacher_id',
            'confirm_vacancy' => 'accepted_if:cover_teacher,0',
            'whole_class' => 'sometimes|in:1',
            'class_days' => 'sometimes|in:weekday,weekend',
            'teacher_id' => 'required_if:operation,replace,exchange,exchange_subject|nullable|integer|exists:users,id',
        ]);
        if ($data['operation'] === 'exchange_subject') {
            abort_unless(!isset($data['whole_class']) && (int) $data['current_teacher'] > 0, 422);
            $lessons->exchangeSubjectLesson($subject, $data['academic_year'], (int) $data['current_teacher'],
                User::findOrFail($data['teacher_id']), $data['source_lessons'], $data['version'],
                $data['exchange_lessons'], $data['exchange_lesson_version'], $data['class_days'] ?? null);

            return response()->noContent();
        }
        $exchange = $data['operation'] === 'exchange';
        if ($exchange) abort_unless(isset($data['whole_class'], $data['class_days']), 422);
        if ($exchange && !$data['current_teacher']) {
            abort_unless($data['class_days'] === 'weekend' && isset($data['cover_teacher']), 422);
        }
        if (isset($data['whole_class'])) {
            abort_if($data['operation'] === 'unassign' && !isset($data['class_days']), 422);
            $lessons->swapClassTeacher($subject, $data['academic_year'], (int) $data['current_teacher'],
                $data['operation'] === 'unassign' ? null : User::findOrFail($data['teacher_id']),
                $data['version'], $data['class_days'] ?? null, $exchange ? (int) $data['exchange_class'] : null,
                $exchange ? $data['exchange_version'] : null, $data['period_id'] ?? null,
                $exchange && !$data['current_teacher'] ? (int) $data['cover_teacher'] : null);

            return response()->noContent();
        }
        $lessons->changeClassTeacher($subject, $data['academic_year'], (int) $data['current_teacher'] ?: null,
            $data['operation'] === 'replace' ? User::findOrFail($data['teacher_id']) : null, $data['version'], $data['class_days'] ?? null);

        return response()->noContent();
    }

    public function assignLessonTeacher(Request $request, int $lesson, LessonManagementService $lessons)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^\d{4}-\d{4}$/',
            'teacher_id' => 'required|integer|exists:users,id',
            'version' => 'required|string|size:64',
        ]);
        $lessons->assignUnassignedTeacher(
            $lesson, User::findOrFail($data['teacher_id']), $data['academic_year'], $data['version'],
        );

        return response()->noContent();
    }

    public function saveTeacherProgram(Request $request, User $teacher, TeacherSessionPrograms $sessions, TeacherManagementService $rules)
    {
        $operation = $request->input('operation', 'add-session');
        $weekend = $request->input('class_days') === 'weekend';
        $selectingKhmer = ! $weekend && $operation === 'change-primary' && $request->input('program') === 'Khmer';
        if (is_array($request->input('session_subjects'))) {
            $request->merge(['session_subjects' => array_values(array_filter(
                $request->input('session_subjects'), fn ($subject) => filled($subject),
            ))]);
        }
        $data = $request->validate([
            'class_days' => 'sometimes|in:weekday,weekend',
            'operation' => 'sometimes|in:add-session,change-session,stop-session,change-primary,stop-primary',
            'slot' => ['required_unless:operation,change-primary,stop-primary', 'nullable', 'in:Morning,Afternoon,evening_1,evening_2'],
            'program' => ['required_unless:operation,stop-primary,stop-session', 'nullable', 'string', 'max:100'],
            'previous_program' => ['sometimes', 'nullable', 'string', 'max:100'],
            ...($selectingKhmer ? [
                'subjects' => ['required', 'array', 'list', 'size:2'],
                'subjects.*' => ['required', 'string', 'distinct:strict', \Illuminate\Validation\Rule::in($rules->programFormOptions()['Khmer']['subjects'] ?? [])],
            ] : []),
            'session_subjects' => ['sometimes', 'nullable', 'array', 'list', 'max:2'],
            'session_subjects.*' => ['required', 'string', 'max:255', 'distinct:strict', \Illuminate\Validation\Rule::in($rules->programFormOptions()['Khmer']['subjects'] ?? [])],
        ]);

        $rules->locked(function () use ($teacher, $data, $sessions, $operation, $rules, $selectingKhmer, $weekend) {
            $teacher = User::whereKey($teacher->id)->where('role', 'teacher')->where('status', 'active')->lockForUpdate()->firstOrFail();
            $profile = $teacher->weekend_teaching ?? [];
            $existing = $weekend ? ($profile['sessions'] ?? []) : ($teacher->teacher_session_programs ?? []);
            $primary = $weekend ? ($profile['program'] ?? null) : $teacher->program;
            $khmerSubjectSourceSlot = null;
            $khmerSubjectSource = [];
            if (! $weekend) {
                $primaryKhmerSubjects = $primary === 'Khmer' ? $rules->primaryQualifications($teacher)->values()->all() : [];
                $firstKhmerSlot = array_key_first(array_filter($existing, fn ($assignment) => ($assignment['program'] ?? null) === 'Khmer'));
                $firstKhmerSubjects = $firstKhmerSlot !== null
                    ? array_values(array_filter($existing[$firstKhmerSlot]['subjects'] ?? array_filter([$existing[$firstKhmerSlot]['subject'] ?? null])))
                    : [];

                if ($firstKhmerSubjects) {
                    $khmerSubjectSourceSlot = $firstKhmerSlot;
                    $khmerSubjectSource = $firstKhmerSubjects;
                } elseif ($primaryKhmerSubjects) {
                    $khmerSubjectSourceSlot = '__primary__';
                    $khmerSubjectSource = $primaryKhmerSubjects;
                }
            }
            $before = [$primary, ...array_column($existing, 'program')];
            $sessionSubjects = collect($data['session_subjects'] ?? [])->filter()->values()->all();
            $syncKhmerSubjects = false;
            if (! str_starts_with($operation, 'stop-')) {
                if ($weekend && $data['program'] === 'Khmer') {
                    throw ValidationException::withMessages(['program' => __('Khmer classes run Monday to Friday only.')]);
                }
                if ($operation === 'add-session' || $operation === 'change-session') {
                    if ($data['program'] === 'Khmer' && ! $weekend) {
                        $sourceIsLocked = $khmerSubjectSource && (
                            $khmerSubjectSourceSlot === '__primary__'
                            || $data['slot'] !== $khmerSubjectSourceSlot
                        );
                        if ($sourceIsLocked) {
                            $sessionSubjects = $khmerSubjectSource;
                        } elseif (! $sessionSubjects) {
                            throw ValidationException::withMessages(['session_subjects' => __('Choose at least one subject for this session.')]);
                        } else {
                            $syncKhmerSubjects = true;
                        }
                    }
                    foreach ($sessionSubjects as $sessionSubject) {
                        if (! in_array($sessionSubject, $rules->programFormOptions()[$data['program']]['subjects'] ?? [], true)) {
                            throw ValidationException::withMessages(['session_subjects' => __('Choose subjects from the selected program.')]);
                        }
                    }
                }
            }
            $reportedProgram = str_ends_with($operation, 'primary') ? $primary : ($existing[$data['slot']]['program'] ?? null);
            if (array_key_exists('previous_program', $data) && $reportedProgram !== $data['previous_program']) {
                throw ValidationException::withMessages(['program' => __('The assignment has changed. Reopen the teacher editor and try again.')]);
            }
            if ($operation === 'change-primary' || $operation === 'stop-primary') {
                $primary = $operation === 'stop-primary' ? null : $data['program'];
                if ($primary !== null && ! in_array($primary, Program::names(), true)) {
                    throw ValidationException::withMessages(['program' => __('Choose an existing school program.')]);
                }
                if ($operation === 'change-primary' && $primary === 'Khmer') {
                    foreach ($existing as $slot => $assignment) {
                        if (($assignment['program'] ?? null) !== 'Khmer') continue;
                        $existing[$slot]['subjects'] = $data['subjects'];
                        unset($existing[$slot]['subject']);
                    }
                }
            } else {
                $slot = $data['slot'];
                if ($operation === 'add-session' && isset($existing[$slot])) {
                    throw ValidationException::withMessages(['slot' => __('This session is already configured for this teacher.')]);
                }
                if ($operation !== 'add-session' && ! isset($existing[$slot])) {
                    throw ValidationException::withMessages(['slot' => __('This session is no longer assigned to this teacher.')]);
                }
                if ($operation === 'stop-session') {
                    unset($existing[$slot]);
                } else {
                    $existing[$slot] = $sessions->assignments([$slot => $data['program']], $existing, $weekend)[$slot];
                    if ($data['program'] === 'Khmer' && ! $weekend) {
                        $existing[$slot]['subjects'] = $sessionSubjects;
                        unset($existing[$slot]['subject']);
                    } else {
                        unset($existing[$slot]['subjects'], $existing[$slot]['subject']);
                    }
                }
            }

            if ($syncKhmerSubjects && in_array($operation, ['add-session', 'change-session'], true)
                && ! $weekend && ($data['program'] ?? null) === 'Khmer') {
                foreach ($existing as $slot => $assignment) {
                    if (($assignment['program'] ?? null) !== 'Khmer') continue;
                    $existing[$slot]['subjects'] = $sessionSubjects;
                    unset($existing[$slot]['subject']);
                }
                if ($primary === 'Khmer') $rules->replacePrimaryQualifications($teacher, $sessionSubjects);
            }

            $remaining = [$primary, ...array_column($existing, 'program')];
            $removed = array_diff(array_filter($before), $remaining);
            if ($removed && ($weekend
                ? Schedule::where('teacher_id', $teacher->id)->whereIn('day', TeacherManagementService::WEEKEND_DAYS)
                    ->whereHas('schoolClass', fn ($query) => $query->whereIn('program', $removed))->exists()
                : $this->teacherHasProgramWork($teacher, $removed))) {
                throw ValidationException::withMessages(['program' => __('Reassign this teacher’s lessons and classes in the program before removing it.')]);
            }
            if ($weekend) {
                $profile['program'] = $primary;
                $profile['sessions'] = $existing;
                unset($profile['subject']);
                $teacher->weekend_teaching = $primary || $existing ? $profile : null;
                $teacher->save();
                return;
            }
            $teacher->update(['program' => $primary, 'teacher_session_programs' => $existing ?: null]);
            if ($selectingKhmer) {
                $rules->replacePrimaryQualifications($teacher, $data['subjects']);
            }
        });

        return response()->noContent();
    }

    private function teacherHasProgramWork(User $teacher, array $programs): bool
    {
        $inPrograms = fn ($classes) => $classes->whereIn('program', $programs);

        return Schedule::where('teacher_id', $teacher->id)->whereHas('schoolClass', $inPrograms)->exists()
            || Subject::forTeaching()->where('teacher_id', $teacher->id)->whereHas('schoolClass', $inPrograms)->exists()
            || SchoolClass::withoutGlobalScope('unmerged')->where('teacher_id', $teacher->id)->whereIn('program', $programs)->exists()
            || ClassGroup::where('teacher_id', $teacher->id)->whereIn('program', $programs)->exists()
            || ClassroomBooking::where('teacher_id', $teacher->id)->whereHas('classGroup', $inPrograms)->exists();
    }

    public function transferClassHour(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'required|integer',
            'subject' => 'required|integer',
            'slot' => ['required', 'string', 'regex:/^[0-9]+-[0-9]+-([01][0-9]|2[0-3]):[0-5][0-9]$/'],
        ]);
        [$lesson, $donor, $start] = explode('-', $data['slot']);
        $hours->transferClassHour($data['academic_year'], SchoolClass::findOrFail($data['class'])->timetableOwner(),
            $lesson, $donor, $data['subject'], $start);

        return response()->noContent();
    }

    public function removeClassSubject(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $unassigned = $hours->removeClassSubject($request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'required|integer|min:1',
            'class_days' => 'required|in:weekday,weekend',
            'subject' => 'required|integer|min:1',
            'recipient' => 'required_with:recipient_minutes|integer|min:1|different:subject',
            'minutes' => 'required|integer|min:1',
            'recipient_minutes' => 'required_with:recipient|integer|min:1',
        ]));

        return response()->noContent()->header('X-Unassigned-Lessons', (string) $unassigned);
    }

    public function allocateSubject(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $hours->allocateSubject($request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'required|integer|min:1',
            'program' => 'required|string|max:100',
            'name' => 'required|string|max:100',
            'hours' => 'required|integer|between:1,20',
            'slots' => 'required|array|min:1|max:20',
            'slots.*.id' => 'required|integer|distinct',
            'slots.*.version' => 'required|string|size:64',
        ]));

        return response()->noContent();
    }

    public function swapSubjects(Request $request, LessonManagementService $lessons)
    {
        $lessons->swapSubjects($request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'required|integer|min:1',
            'class_days' => 'required|in:weekday,weekend',
            'lessons' => 'required|array|size:2',
            'lessons.*.id' => 'required|integer|distinct',
            'lessons.*.subject' => 'nullable|integer|distinct',
            'lessons.*.day' => 'required|string',
        ]));

        return response()->noContent();
    }

    public function binClassLesson(Request $request)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'required|integer|min:1', 'class_days' => 'required|in:weekday,weekend',
            'lesson' => 'required|integer|min:1',
        ]);
        $class = SchoolClass::findOrFail($data['class'])->timetableOwner();
        $lesson = \App\Models\Schedule::forAcademicYear($data['academic_year'])->where('school_class_id', $class->id)
            ->whereIn('day', $data['class_days'] === 'weekend' ? \App\Services\TeacherManagementService::WEEKEND_DAYS : \App\Services\TeacherManagementService::DAYS)
            ->whereKey($data['lesson'])->whereNotNull('subject_id')->firstOrFail();
        if ($lesson->isRelaxation()) return response()->json(['message' => __('Choose a subject lesson.')], 422);
        app(\App\Services\TeacherManagementService::class)->locked(function () use ($lesson, $data, $class) {
            $locked = \App\Models\Schedule::forAcademicYear($data['academic_year'])->where('school_class_id', $class->id)
                ->whereKey($lesson->id)->lockForUpdate()->firstOrFail();
            $duration = \App\Services\TeacherManagementService::duration($locked->starts_at, $locked->ends_at);
            $subject = \App\Models\Subject::whereKey($locked->subject_id)->lockForUpdate()->firstOrFail();
            $target = $subject->scheduleTarget($data['academic_year'], $data['class_days']);
            if ($target !== null) {
                $targets = $subject->schedule_targets ?? [];
                $targets[$data['academic_year']][$data['class_days']] = max(0, $target - $duration);
                $subject->schedule_targets = $targets;
                $subject->required_weekly_minutes = max(0, (int) $subject->required_weekly_minutes - $duration);
                $subject->save();
            }
            \Illuminate\Support\Facades\DB::table('schedules')->where('id', $locked->id)->whereNull('cancelled_at')
                ->update(['cancelled_at' => now(), 'binned_at' => now(), 'vacated_by_subject_stop' => true, 'updated_at' => now()]);
        });
        return response()->noContent();
    }

    public function placeCatalogSubject(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $hours->placeCatalogSubject($request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'required|integer|min:1',
            'program' => 'required|string|max:100',
            'class_days' => 'required|in:weekday,weekend',
            'name' => 'required|string|max:100',
            'hours' => 'nullable|required_without_all:slot,day|prohibits:slot,day|integer|between:1,40',
            'slot' => 'nullable|required_without_all:hours,day|prohibits:hours,day|integer|min:1',
            'day' => ['nullable', 'required_without_all:hours,slot', 'prohibits:hours,slot', \Illuminate\Validation\Rule::in(array_merge(\App\Services\TeacherManagementService::DAYS, \App\Services\TeacherManagementService::WEEKEND_DAYS))],
            'starts_at' => 'required_with:day|date_format:H:i',
            'ends_at' => 'required_with:day|date_format:H:i|after:starts_at',
        ]));

        return response()->noContent();
    }

    public function fillStoppedSlots(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $hours->fillStoppedSlots($request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class_days' => 'required|in:weekday,weekend',
            'class' => 'required|integer|min:1',
            'subject' => 'required|integer|min:1',
            'slots' => 'required|array|min:1|max:100',
            'slots.*' => 'required|integer|min:1|distinct',
        ]));

        return response()->noContent();
    }

    public function copyClassSchedule(Request $request, \App\Services\ClassScheduleTemplateCopy $copy)
    {
        $data = $request->validate([
            'academic_year' => ['required', 'regex:/^[0-9]{4}-[0-9]{4}$/'],
            'class_days' => 'required|in:weekday,weekend',
            'source_class_id' => 'required|integer|exists:school_classes,id',
            'target_classes' => 'required|array|min:1|max:250',
            'target_classes.*' => 'required|integer|distinct|exists:school_classes,id',
            'period_id' => 'nullable|integer|exists:evening_study_periods,id',
        ]);

        $count = $copy->copy(
            $data['academic_year'], $data['class_days'], (int) $data['source_class_id'],
            $data['target_classes'], isset($data['period_id']) ? (int) $data['period_id'] : null,
        );

        return response()->json([
            'message' => __('Copied this schedule to :count classes.', ['count' => $count]),
            'copied' => $count,
        ]);
    }

    public function classRecords(Request $request, ClassResetDraft $draft, \App\Services\ScheduleSubjectHours $hours)
    {
        $filters = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'nullable|integer',
            'classroom' => 'nullable|integer',
            'class_days' => 'nullable|in:weekday,weekend',
            'grade' => 'nullable|string|max:30',
            'stream' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(ClassGroup::STREAMS))],
            'program' => 'nullable|string|max:100',
            'session' => 'nullable|string|max:100',
        ]);
        $classes = SchoolClass::with('classGroup')->orderBy('name')->orderBy('section')->orderBy('id')->get()
            ->reject(fn (SchoolClass $class) => $class->classGroup?->status === 'inactive');
        $lessons = Schedule::forAcademicYear($filters['academic_year']);
        // Older cohorts can have both schedules under the same class ID.
        $legacy = $classes->filter(fn ($class) => ! $class->classGroup?->class_days);
        $scheduledDays = (clone $lessons)->whereIn('school_class_id', $legacy->map->timetableOwnerId()->unique()->values())
            ->distinct()->get(['school_class_id', 'day'])->groupBy('school_class_id');
        // A legacy class can still have a weekend curriculum after its last lesson is stopped.
        $legacyTargets = Subject::whereIn('school_class_id', $legacy->map->timetableOwnerId()->unique())
            ->whereNotNull('schedule_targets')->get(['school_class_id', 'schedule_targets'])
            ->groupBy('school_class_id')->map(fn ($items) => $items->flatMap(
                fn ($item) => array_keys($item->schedule_targets[$filters['academic_year']] ?? [])
            )->unique());
        $requested = $classes->firstWhere('id', (int) ($filters['class'] ?? 0));
        $week = $filters['class_days'] ?? $requested?->classGroup?->class_days;
        if (!$week) {
            $entries = $scheduledDays->get($requested?->timetableOwnerId());
            $targets = $legacyTargets->get($requested?->timetableOwnerId(), collect());
            $week = !$targets->contains('weekday') && ($entries ? $entries->whereIn('day', TeacherManagementService::DAYS)->isEmpty() : $targets->contains('weekend'))
                ? 'weekend' : 'weekday';
        }
        $filters['class_days'] = $week;
        $days = $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
        $classes = $classes->filter(function ($class) use ($week, $days, $scheduledDays, $legacyTargets) {
            if ($type = $class->classGroup?->class_days) return $type === $week;
            if ($legacyTargets->get($class->timetableOwnerId())?->contains($week)) return true;
            $entries = $scheduledDays->get($class->timetableOwnerId());
            return $entries ? $entries->whereIn('day', $days)->isNotEmpty() : $week === 'weekday';
        });
        $lessons->whereIn('day', $days);
        $weekPrograms = $classes->pluck('program')->filter()->unique()->sort()->values();
        if (!$weekPrograms->containsStrict($filters['program'] ?? null)) {
            $filters['program'] = $weekPrograms->containsStrict($requested?->program)
                ? $requested->program : $weekPrograms->first();
        }
        $showStream = ($filters['program'] ?? null) === 'Khmer'
            && in_array($filters['grade'] ?? null, ['11', '12'], true);
        if (! $showStream) unset($filters['stream']);

        $evenings = \App\Models\EveningStudyPeriod::orderBy('id')->get()->toBase()->groupBy('program');
        $program = $filters['program'] ?? null;
        $available = $program
            ? collect(\App\Support\ProgramSessions::for($program))
            : $classes->pluck('session')->unique();
        $sessionChoices = collect(['Morning', 'Afternoon'])->intersect($available)->values();
        if ($available->contains('Evening')) {
            $programs = $program ? collect([$program]) : $classes->where('session', 'Evening')->pluck('program')->unique();
            if ($programs->diff($evenings->keys())->isNotEmpty()) {
                $sessionChoices->push('Evening');
            }
            $count = $evenings->only($programs->all())->max(fn ($rows) => $rows->count());
            if ($program === 'Japan') {
                $count = min((int) $count, 1);
            }
            for ($i = 1; $i <= $count; $i++) {
                $sessionChoices->push('Evening '.$i);
            }
        }
        $session = $filters['session'] ?? null;
        if ($session && !$sessionChoices->contains($session) && $session !== 'Evening') {
            unset($filters['session']);
            $session = null;
        }
        $periodIndex = preg_match('/^Evening (\d+)$/', $session ?? '', $parts) ? (int) $parts[1] - 1 : null;
        $matching = $classes->filter(fn (SchoolClass $class) =>
            (empty($filters['grade']) || (string) ($class->classGroup?->grade ?? (preg_match('/\d+/', $class->name, $grade) ? $grade[0] : '')) === $filters['grade'])
            && (empty($filters['program']) || $class->program === $filters['program'])
            && (!$session || ($periodIndex === null ? $class->session === $session
                : $class->session === 'Evening' && isset($evenings[$class->program][$periodIndex])))
            && (empty($filters['stream']) || $class->classGroup?->stream === $filters['stream'])
        );
        $weekQuery = clone $lessons;
        if ($periodIndex !== null) {
            $lessons->where(function ($query) use ($matching, $evenings, $periodIndex) {
                foreach ($matching->groupBy('program') as $program => $group) {
                    $period = $evenings[$program][$periodIndex];
                    $query->orWhere(fn ($q) => $q->whereIn('school_class_id', $group->map->timetableOwnerId())
                        ->where('starts_at', '<', $period->ends_at)->where('ends_at', '>', $period->starts_at));
                }
            });
        }
        $vacancies = (clone $lessons)->vacatedSlots();
        // Match active and vacant slots within the same class/day constraints.
        $visibleSlots = fn ($q) => $q->whereNull('cancelled_at')->orWhere(fn ($slot) => $slot->vacatedSlots());
        $roomOwners = (clone $lessons)->withoutGlobalScope('active')->where($visibleSlots)
            ->whereIn('school_class_id', $matching->map->timetableOwnerId()->unique()->values())
            ->whereNotNull('classroom_id')->distinct()->toBase()->get(['classroom_id', 'school_class_id'])
            ->groupBy('classroom_id');
        $rooms = Classroom::whereIn('id', $roomOwners->keys())->orderBy('room_number')->get();
        $roomId = (int) ($filters['classroom'] ?? 0);
        if ($rooms->contains('id', $roomId)) {
            $lessons->where('classroom_id', $roomId);
            $vacancies->where('classroom_id', $roomId);
            $owners = $roomOwners[$roomId]->pluck('school_class_id')->flip();
            $matching = $matching->filter(fn (SchoolClass $class) => $owners->has($class->timetableOwnerId()));
        } else {
            unset($filters['classroom']);
        }

        $eveningClasses = $matching->where('session', 'Evening')->filter(fn ($class) => $evenings->has($class->program));
        $times = $eveningClasses->isEmpty() ? collect() : $weekQuery->withoutGlobalScope('active')
            ->where($visibleSlots)
            ->whereIn('school_class_id', $eveningClasses->map->timetableOwnerId())
            ->when(isset($filters['classroom']), fn ($q) => $q->where('classroom_id', $roomId))
            ->distinct()->get(['school_class_id', 'starts_at', 'ends_at'])->groupBy('school_class_id');
        $classPeriods = $eveningClasses->mapWithKeys(function ($class) use ($times, $evenings) {
            $slots = $times->get($class->timetableOwnerId(), collect());
            return [$class->id => $evenings[$class->program]->filter(fn ($period) =>
                $slots->contains(fn ($slot) => substr($slot->starts_at, 0, 5) < substr($period->ends_at, 0, 5)
                    && substr($slot->ends_at, 0, 5) > substr($period->starts_at, 0, 5)))->keys()];
        });
        if ($periodIndex !== null) {
            $matching = $matching->filter(fn ($class) => $classPeriods[$class->id]->isEmpty()
                || $classPeriods[$class->id]->contains($periodIndex));
            $classPeriods = $matching->mapWithKeys(fn ($class) => [$class->id => collect([$periodIndex])]);
        }
        $selectedClass = $matching->firstWhere('id', (int) ($filters['class'] ?? 0)) ?? $matching->first();
        $defaultPeriod = $classPeriods->get($selectedClass?->id)?->first();
        if ($periodIndex === null && $defaultPeriod !== null) {
            $periodIndex = $defaultPeriod;
            $period = $evenings[$selectedClass->program][$periodIndex];
            foreach ([$lessons, $vacancies] as $query) {
                $query->where('starts_at', '<', $period->ends_at)->where('ends_at', '>', $period->starts_at);
            }
        }
        $classReset = $selectedClass ? DB::table('timetable_class_resets')
            ->where('timetable_owner_id', $selectedClass->timetableOwnerId())
            ->where('academic_year', $filters['academic_year'])->first() : null;
        $classResetBatch = $classReset?->batch;
        $periodMinutes = null;
        $classVacancies = $selectedClass && !$classResetBatch
            ? $vacancies->where('school_class_id', $selectedClass->timetableOwnerId())
                ->orderBy('day')->orderBy('starts_at')->get()
            : collect();
        $emptySlots = $selectedClass && !$classResetBatch && $selectedClass->program !== 'Khmer'
            ? $classVacancies
            : collect();
        $records = $selectedClass
            ? $lessons->where('school_class_id', $selectedClass->timetableOwnerId())
                ->with(['subject', 'teacher', 'classroom'])->orderBy('starts_at')->orderBy('id')->get()->groupBy('day')
            : collect();

        $scheduleCopyPeriodId = $selectedClass?->session === 'Evening' && $periodIndex !== null
            ? $evenings[$selectedClass->program][$periodIndex]->id
            : null;
        $scheduleCopyTargets = $selectedClass && $selectedClass->program && $selectedClass->program !== 'Khmer'
            && !$classResetBatch && $records->flatten(1)->isNotEmpty()
            && ($selectedClass->session !== 'Evening' || $scheduleCopyPeriodId !== null)
            ? $classes->filter(fn (SchoolClass $class) => $class->program === $selectedClass->program
                && $class->session === $selectedClass->session
                && in_array($class->timetableGrade(), range(1, 12), true)
                && $class->timetableGrade() !== $selectedClass->timetableGrade()
                && (!$class->classGroup?->class_days || $class->classGroup->class_days === $week)
                && $class->timetableOwnerId() !== $selectedClass->timetableOwnerId())
                ->unique(fn (SchoolClass $class) => $class->timetableOwnerId())
                ->sortBy(fn (SchoolClass $class) => [$class->timetableGrade(), $class->section, $class->name])
                ->values()
            : collect();

        $weeklyLessons = (isset($filters['classroom']) || $periodIndex !== null) && $selectedClass
            ? Schedule::forAcademicYear($filters['academic_year'])->whereIn('day', $days)
                ->where('school_class_id', $selectedClass->timetableOwnerId())
                ->with('teacher:id,name')->get()
            : $records->collapse();
        $original = $classReset ? $draft->originalLessons($classReset) : collect();
        if ($selectedClass && !$classResetBatch && $periodIndex !== null) {
            $periodMinutes = $hours->periodMinutes($weeklyLessons, $evenings[$selectedClass->program][$periodIndex]);
        }
        $snapshot = $classReset ? json_decode($classReset->snapshot, true, flags: JSON_THROW_ON_ERROR) : [];
        $draftSlots = $classReset ? $draft->availableSlots($classReset, $snapshot, $original) : collect();
        $original = $original->whereIn('day', $days);
        $draftSlots = $draftSlots->whereIn('day', $days);
        $scheduledMinutes = $draftSlots->isEmpty() ? $draft->minutesBySubject($weeklyLessons) : $draft->plannedMinutes($draftSlots);
        $scheduledTeachers = $weeklyLessons->filter(fn (Schedule $lesson) => $lesson->subject_id && ! $lesson->isRelaxation() && $lesson->teacher)
            ->groupBy('subject_id')->map(fn ($entries) => $entries->pluck('teacher.name', 'teacher.id')->sort()->all());
        $draftTeacherNames = $draft->teacherNames($draftSlots);
        if ($draftSlots->isNotEmpty()) {
            $scheduledTeachers = $draftSlots->whereNotNull('teacher_id')->groupBy('subject_id')
                ->map(fn ($slots) => $draftTeacherNames->only($slots->pluck('teacher_id')->all())->sort()->all());
        }
        $bulkBatch = ! $classReset && $selectedClass ? DB::table('timetable_reset_settings')->where('id', 1)->value('batch') : null;
        $savedMinutes = $draft->minutesBySubject($bulkBatch ? Schedule::withoutGlobalScope('active')
            ->forAcademicYear($filters['academic_year'])->where('school_class_id', $selectedClass->timetableOwnerId())
            ->where('reset_batch', $bulkBatch)->whereIn('day', $days)->whereNotNull('subject_id')
            ->get(['subject_id', 'entry_type', 'starts_at', 'ends_at']) : $original);
        $weekendTargets = $selectedClass && $draft->usesWeekendTargets(
            $selectedClass, $records->keys()->concat($original->pluck('day')), $week
        );
        $weeklySubjects = $selectedClass ? Subject::where(fn ($subjects) => $subjects
            ->where('school_class_id', $selectedClass->timetableOwnerId())
            ->orWhereIn('id', $scheduledMinutes->keys()->merge($savedMinutes->keys())->unique()))
            ->orderBy('name')->get(['id', 'name', 'required_weekly_minutes', 'schedule_targets'])
            ->mapWithKeys(function (Subject $subject) use ($draft, $draftSlots, $snapshot, $scheduledMinutes, $savedMinutes, $scheduledTeachers, $weekendTargets, $filters, $week) {
                $minutes = $scheduledMinutes->get($subject->id, 0);
                $target = $subject->scheduleTarget($filters['academic_year'], $week)
                    ?? $draft->target($subject, $savedMinutes, $draftSlots->isEmpty() ? [] : $snapshot, $minutes, $weekendTargets);

                return [$subject->id => [
                    'name' => $subject->name, 'minutes' => $minutes, 'target' => (int) $target,
                    'canFill' => $subject->scheduleTarget($filters['academic_year'], $week) > 0,
                    'teachers' => $scheduledTeachers->get($subject->id, []),
                ]];
            })->filter(fn ($subject, $id) => $subject['minutes'] || $subject['target']
                || ($draftSlots->isNotEmpty() && isset($snapshot['draft_targets'][$id]))) : collect();
        $weeklyTeacherCount = $weeklySubjects->flatMap(fn ($subject) => array_keys($subject['teachers']))->unique()->count();
        $headerTeachers = collect();
        $headerActions = collect();
        if ($selectedClass?->program && $selectedClass->program !== 'Khmer' && !$classResetBatch) {
            $teaching = $weeklyLessons->filter(fn ($lesson) => $lesson->subject_id && !$lesson->isRelaxation() && $lesson->teacher);
            $headerTeachers = $teaching->pluck('teacher.name', 'teacher_id');
            $rows = $selectedClass->session === 'Evening' ? $evenings->get($selectedClass->program) : null;
            $scopes = $rows ? ($periodIndex === null ? $rows : $rows->only([$periodIndex])) : collect([null]);
            foreach ($scopes as $index => $period) {
                $scope = $weeklyLessons->filter(fn ($lesson) => $lesson->entry_type === Schedule::TYPE_ACADEMIC && $lesson->subject_id
                    && (!$period || (substr($lesson->starts_at, 0, 5) >= substr($period->starts_at, 0, 5)
                        && substr($lesson->ends_at, 0, 5) <= substr($period->ends_at, 0, 5))));
                $assigned = $scope->whereNotNull('teacher_id');
                if ($scope->isEmpty()) continue;
                $lead = $assigned->first() ?? $scope->first();
                $headerActions->push([
                    'label' => $period ? __('Evening '.($index + 1)) : __($selectedClass->session),
                    'period' => $period?->id, 'subject' => $lead->subject_id,
                    'lesson_ids' => $scope->pluck('id')->values(),
                    'teachers' => $assigned->pluck('teacher.name', 'teacher_id'),
                    'version' => app(LessonManagementService::class)->assignmentVersion($scope),
                ]);
            }
        }
        $teacherSessions = $selectedClass && !$classResetBatch && $weeklyTeacherCount && $headerTeachers->isEmpty()
            ? app(LessonManagementService::class)->classTeacherSessions($selectedClass->timetableOwner(), $filters['academic_year'], $week)
            : collect();
        $weeklySubjects = $weeklySubjects->map(fn ($subject) => array_replace($subject, [
            'teachers' => array_values(array_unique($subject['teachers'])),
        ]));
        $teacherSubjectIds = [];
        foreach ($scheduledTeachers as $subjectId => $teachersForSubject) {
            foreach (array_keys($teachersForSubject) as $teacherId) {
                $teacherSubjectIds[$teacherId][$subjectId] = (string) $subjectId;
            }
        }
        $teacherSubjectIdsById = collect($teacherSubjectIds)->map(fn ($subjectIds) => array_values($subjectIds));
        $homeroomTeachers = ! $classReset && $selectedClass?->classGroup
            ? $selectedClass->classGroup->loadMissing(['homeroomTeacher', 'secondHomeroomTeacher'])->homeroomTeachers()
            : collect();
        $homeroomSubjects = collect();
        if ($homeroomTeachers->isNotEmpty()) {
            $teacherIds = $homeroomTeachers->pluck('id');
            $scheduled = Schedule::forAcademicYear($filters['academic_year'])->whereIn('day', $days)
                ->where('school_class_id', $selectedClass->timetableOwnerId())
                ->whereIn('teacher_id', $teacherIds)->whereNotNull('subject_id')
                ->with('subject:id,name')->get(['teacher_id', 'subject_id'])->toBase()
                ->filter(fn (Schedule $lesson) => $lesson->subject)
                ->map(fn (Schedule $lesson) => ['teacher_id' => $lesson->teacher_id, 'name' => $lesson->subject->name]);
            $assigned = Subject::forTeaching()
                ->whereIn('school_class_id', [$selectedClass->id, $selectedClass->timetableOwnerId()])
                ->whereIn('teacher_id', $teacherIds)->get(['teacher_id', 'name']);
            $homeroomSubjects = $scheduled->concat($assigned)->groupBy('teacher_id')
                ->map(fn ($subjects) => $subjects->pluck('name')->unique()->sort()->values());
        }

        $undo = $selectedClass && ! $classResetBatch ? $hours->availableUndo($filters['academic_year'], $selectedClass) : null;
        $undoStep = $undo['step'] ?? null;
        $undoRemainingMs = $undo ? max(0, $undo['expiresAt'] * 1000 - now()->getTimestampMs()) : 0;
        $undoDeadline = $undo ? __('Until :time', ['time' => now()->setTimestamp($undo['expiresAt'])->format('d M, g:i:s A')]) : null;
        $replacementOptions = $selectedClass && $draftSlots->isEmpty()
            ? $hours->replacementOptions($selectedClass, $weeklySubjects) : [];
        $binRecords = $selectedClass && !$classResetBatch
            ? Schedule::withoutGlobalScope('active')->forAcademicYear($filters['academic_year'])
                ->where('school_class_id', $selectedClass->timetableOwnerId())->whereIn('day', $days)
                ->whereNotNull('cancelled_at')->whereNotNull('binned_at')
                ->with('subject:id,name')->orderByDesc('cancelled_at')->get()
                ->filter(fn (Schedule $lesson) => $lesson->subject && !$lesson->isRelaxation())->values()
            : collect();
        // Ship the vacant weekend class picker with the records, in the same PHP request.
        $weekendPicker = null;
        if ($week === 'weekend' && $headerActions->count() === 1 && $headerActions->first()['teachers']->isEmpty()
            && $selectedClass->session !== 'Evening' && $draftSlots->isEmpty()) {
            try {
                $weekendPicker = $this->teacherPanel([
                    'academic_year' => $filters['academic_year'], 'class_days' => $week,
                    'class_id' => $selectedClass->id, 'whole_class' => 1, 'swap_teacher' => 0,
                ], app(TeacherSessionPrograms::class), app(TeacherManagementService::class), app(LessonManagementService::class));
            } catch (ValidationException) {
                // The assignment changed during loading. Let Find teacher fetch a fresh snapshot.
            }
        }
        return response()->view('school.timetables._class-records', compact(
            'weekPrograms', 'emptySlots', 'classVacancies',
            'scheduleCopyTargets', 'scheduleCopyPeriodId',
            'weekendPicker',
            'undoStep', 'undoRemainingMs', 'undoDeadline', 'replacementOptions', 'binRecords', 'weeklyTeacherCount', 'scheduledTeachers', 'teacherSessions', 'headerTeachers', 'headerActions',
            'evenings', 'classPeriods', 'periodIndex', 'periodMinutes', 'sessionChoices', 'filters', 'classes', 'rooms', 'matching', 'selectedClass', 'records', 'days', 'homeroomTeachers', 'homeroomSubjects', 'classResetBatch', 'weeklySubjects', 'teacherSubjectIdsById', 'showStream', 'draftSlots', 'draftTeacherNames'
        ))->header('Cache-Control', 'private, no-store');
    }

    public function scheduleSettings(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'program' => ['sometimes', 'string', \Illuminate\Validation\Rule::in(Program::names())],
            'class_days' => 'sometimes|in:weekday,weekend',
        ]);
        $program = $data['program'] ?? 'Khmer';
        $week = $data['class_days'] ?? 'weekday';
        $editable = $program === 'Khmer' && $week === 'weekday';
        $groups = $hours->programHours($data['academic_year'], $program, $week, labelEvenings: true);

        return response()->view('school.timetables._schedule-settings', [
            'groups' => $groups, 'program' => $program, 'week' => $week, 'editable' => $editable,
            'assignedKeys' => $editable ? $hours->assignedSubjectKeys($groups) : collect(),
            'subjectNames' => $editable ? $hours->subjectNames($groups)
                : collect($groups)->flatMap(fn ($group) => $group['catalog'])->unique()->sort(SORT_NATURAL),
            'academicYear' => $data['academic_year'],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function changeProgramSubject(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'program' => ['required', 'string', \Illuminate\Validation\Rule::in(array_diff(Program::names(), ['Khmer']))],
            'class_days' => 'required|in:weekday,weekend',
            'operation' => 'required|in:add,stop',
            'name' => 'required_without:names|prohibits:names|string|max:100',
            'names' => 'prohibited_unless:operation,stop|array|min:1|max:500',
            'names.*' => 'required|string|max:100|distinct:ignore_case',
            'grade' => 'required|in:all,'.implode(',', range(1, 12)),
            'session' => 'required|in:all,Morning,Afternoon,Evening',
            'hours' => 'sometimes|integer|min:1|max:40',
            'confirm' => 'required_if:operation,stop|accepted_if:operation,stop',
        ]);
        $hours->changeProgramSubject($data);

        return $this->scheduleSettings($request, $hours);
    }

    public function removeScheduleSubjects(Request $request, \App\Services\ScheduleSubjectHours $hours, TeacherManagementService $teachers)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'names' => 'required|array|min:1|max:500',
            'names.*' => 'required|string|max:100|distinct:ignore_case',
        ]);
        $teachers->locked(function () use ($data, $hours) {
            $assigned = $hours->assignedSubjectKeys($hours->forAcademicYear($data['academic_year']));
            $keys = collect($data['names'])->map(fn ($name) => Str::lower(Str::squish($name)));
            $catalog = DB::table('schedule_catalog_subjects')->whereIn('name_key', $keys);
            if ($keys->intersect($assigned->keys())->isNotEmpty() || (clone $catalog)->count() !== $keys->count()) {
                throw ValidationException::withMessages(['names' => __('A selected subject is in use or no longer available. Reopen Schedule settings.')]);
            }
            $catalog->delete();
        });

        return $this->scheduleSettings($request, $hours);
    }

    public function addScheduleSubject(Request $request, \App\Services\ScheduleSubjectHours $hours, TeacherManagementService $teachers)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'name' => 'required|string|max:100',
        ]);
        $name = Str::squish($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('Enter a subject name.')]);
        }

        $teachers->locked(function () use ($hours, $data, $name) {
            $key = Str::lower($name);
            $names = $hours->subjectNames($hours->forAcademicYear($data['academic_year']));
            if ($names->contains(fn (string $existing) => Str::lower($existing) === $key)) {
                throw ValidationException::withMessages(['name' => __('This subject already exists.')]);
            }

            DB::table('schedule_catalog_subjects')->insert(['name' => $name, 'name_key' => $key]);
        });

        return $this->scheduleSettings($request, $hours);
    }

    public function transferScheduleSubjectHour(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'grade' => 'required|integer|between:7,12',
            'stream' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(ClassGroup::STREAMS))],
            'name' => 'required|string|max:100',
            'donor' => 'required|string|max:100',
        ]);
        $grade = (int) $data['grade'];
        $stream = $data['stream'] ?? '';
        if (($grade >= 11) !== ($stream !== '')) {
            throw ValidationException::withMessages(['stream' => __('Choose the study stream for this grade.')]);
        }

        $hours->transferHour($data['academic_year'], $grade, $stream, $data['donor'], $data['name']);

        return $this->scheduleSettings($request, $hours);
    }

    public function restoreScheduleSubjectHours(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'confirm' => 'required|accepted',
        ]);
        $hours->restoreOriginalHours();

        return $this->scheduleSettings($request, $hours);
    }

    public function saveScheduleSubjectHours(Request $request, \App\Services\ScheduleSubjectHours $hours, TeacherManagementService $teachers)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'transfers' => 'required|array|max:100',
            'transfers.*.group' => ['required', 'regex:/^(?:[7-9]:|10:|1[12]:(?:science|social_science))$/'],
            'transfers.*.donor' => 'required|string|max:100',
            'transfers.*.name' => 'required|string|max:100',
        ]);
        $teachers->locked(function () use ($hours, $data) {
            foreach ($data['transfers'] as $transfer) {
                [$grade, $stream] = explode(':', $transfer['group'], 2);
                $hours->transferHour($data['academic_year'], (int) $grade, $stream, $transfer['donor'], $transfer['name'], applyToClasses: false);
            }
        });

        return response()->noContent();
    }

    public function followScheduleSubjectHours(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'group' => ['required', 'regex:/^(?:[7-9]:|10:|1[12]:(?:science|social_science))$/'],
            'section' => 'required|string|max:30',
            'lesson' => 'required|integer|min:1',
            'recipient' => 'required|string|max:100',
            'starts_at' => 'required|date_format:H:i',
        ]);
        $hours->follow($data['academic_year'], $data['group'], $data['section'] === '*' ? null : $data['section'],
            $data['lesson'], $data['recipient'], $data['starts_at']);

        return response()->noContent();
    }

    public function restoreFollowScheduleSubjectHours(Request $request, \App\Services\ScheduleSubjectHours $hours)
    {
        $data = $request->validate([
            'academic_year' => 'required|regex:/^[0-9]{4}-[0-9]{4}$/',
            'class' => 'required|integer',
            'step' => 'nullable|string|max:30',
        ]);
        $class = SchoolClass::findOrFail($data['class']);
        $hours->restoreFollow($data['academic_year'], $class, $data['step'] ?? null);

        return response()->noContent();
    }

    private function context(Request $request): array
    {
        $request->validate(['view' => 'nullable|in:teachers,students,classrooms', 'teacher' => 'nullable|integer', 'class' => 'nullable|integer', 'classroom' => 'nullable|integer', 'grade' => 'nullable|integer|between:1,12', 'session' => 'nullable|in:Morning,Afternoon,Evening,Evening 1,Evening 2','academic_year'=>['nullable','regex:/^\d{4}-\d{4}$/']]);
        $user = $request->user();
        $parentChildren = collect();
        $selectedChild = null;
        if ($user->role === 'parent') {
            $request->validate(['child' => 'nullable|integer|min:1']);
            $parentChildren = Student::visibleTo($user)->with(['user', 'studyClasses'])->orderBy('name')->orderBy('id')->get();
            $requestedChild = $request->integer('child');
            $selectedChild = $parentChildren->firstWhere('id', $requestedChild);
            abort_if($requestedChild && ! $selectedChild, 404);
            $requestedClass = $request->integer('class');
            $selectedChild ??= $parentChildren->first(fn ($child) => $child->studyClasses->contains('id', $requestedClass))
                ?? $parentChildren->first(fn ($child) => $child->studyClasses->isNotEmpty())
                ?? $parentChildren->first();
        }
        $restricted = in_array($user->role, ['student', 'parent'], true);
        $teacherId = $user->role === 'teacher' ? $user->id : null;
        $academicYear = $request->input('academic_year') ?: AcademicYear::current();
        $query = Schedule::with(['subject', 'teacher', 'classroom', 'schoolClass.classGroup'])
            ->forAcademicYear($academicYear);
        $classQuery = SchoolClass::query()->when($restricted, fn ($q) => $q->whereIn('id',
            $user->role === 'parent' ? ($selectedChild?->studyClasses->modelKeys() ?? []) : SchoolClass::enrolledFor($user)->select('school_classes.id')
        ));
        if ($teacherId) {
            $query->forTeachingTimetable($user);
            $scheduledClasses = (clone $query)->select('school_class_id');
            $classQuery->where(function ($q) use ($scheduledClasses) {
                $q->whereIn('id', $scheduledClasses)
                    ->orWhereIn('shared_timetable_class_id', $scheduledClasses);
            });
        }
        $classes = $classQuery->orderBy('name')->orderBy('section')->orderBy('session')->get();
        $view = $request->input('view', $teacherId ? 'teachers' : 'students');
        $legacyTeacherView = $teacherId && $view === 'students';
        if ($legacyTeacherView) {
            $view = 'teachers';
        }
        $studentClasses = null;
        $studentMatches = collect();
        $studentSearch = '';
        $selectedStudent = null;
        $programs = \App\Models\Program::names();
        $request->validate(['program' => ['nullable', \Illuminate\Validation\Rule::in($programs)]]);
        if ($user->role === 'student') {
            $programs = $classes->pluck('program')->filter()->unique()->values()->all();
        }
        if ($teacherId && $user->teacher_session_programs) {
            $programs = collect(array_column($user->teacher_session_programs, 'program'))
                ->merge($classes->pluck('program'))->intersect($programs)->unique()->values()->all();
        }
        $timetableProgram = $teacherId
            ? ($user->teacher_session_programs ? $request->input('program') : $user->program)
            : $request->input('program');
        if ($teacherId && $user->teacher_session_programs && $timetableProgram) {
            $query->whereHas('schoolClass', fn ($classes) => $classes->where('program', $timetableProgram));
        }
        $filterPrograms = $programs;
        if ($view === 'classrooms' && !$teacherId && $request->input('class_days') === 'weekend') {
            $weekendLessons = (clone $query)->whereIn('day', TeacherManagementService::WEEKEND_DAYS)
                ->whereIn('classroom_id', Classroom::select('id'));
            if ($restricted) {
                $weekendLessons->whereIn('school_class_id', $classes->map->timetableOwnerId()->unique());
            }
            $scheduledPrograms = SchoolClass::whereIn('id', $weekendLessons->select('school_class_id'))
                ->distinct()->pluck('program');
            $filterPrograms = array_values(array_intersect($programs, $scheduledPrograms->all()));
            if (!in_array($timetableProgram, $filterPrograms, true)) {
                $timetableProgram = $filterPrograms[0] ?? null;
            }
        }
        $teacherProgram = $view === 'teachers' ? $timetableProgram : null;
        $showTeacherSearch = $view === 'teachers' && $user->role === 'administrator';
        $request->validate(['subject' => 'nullable|string|max:255', 'teacher_search' => 'nullable|string|max:150']);
        $teacherSearch = $showTeacherSearch ? trim($request->input('teacher_search') ?? '') : '';
        $subjectSearch = $teacherId || $showTeacherSearch || $timetableProgram === 'Khmer' ? $request->input('subject') : null;
        $subjectChoices = match (true) {
            (bool) $teacherId => Subject::whereIn('id', (clone $query)->select('subject_id'))->distinct()->orderBy('name')->pluck('name'),
            $showTeacherSearch => Subject::query()
                ->when($teacherProgram, fn ($subjects) => $subjects->whereHas('schoolClass', fn ($classes) => $classes->where('program', $teacherProgram)))
                ->distinct()->orderBy('name')->pluck('name'),
            $timetableProgram === 'Khmer' => Subject::whereHas('schoolClass', fn ($q) => $q->where('program', 'Khmer'))
                ->when($user->role === 'student', fn ($q) => $q->whereIn('school_class_id', $classes->map->timetableOwnerId()->unique()))
                ->distinct()->orderBy('name')->pluck('name'),
            default => collect(),
        };
        if ($teacherId && $subjectSearch) {
            $query->whereHas('subject', fn ($q) => $q->where('name', $subjectSearch));
        }
        $availableTeacherSessions = \App\Support\ProgramSessions::for($teacherProgram);
        $eveningProgram = $view === 'teachers' ? $teacherProgram : $timetableProgram;
        $eveningPeriods = $eveningProgram ? \App\Models\EveningStudyPeriod::where('program', $eveningProgram)->orderBy('id')->get() : collect();
        $sessionOptions = ['Morning', 'Afternoon', 'Evening'];
        $baseSession = $request->input('session');
        $chosenPeriod = null;
        if ($eveningPeriods->count() === 2) {
            $sessionOptions = ['Morning', 'Afternoon', 'Evening 1', 'Evening 2'];
            if (in_array('Evening', $availableTeacherSessions, true)) {
                $availableTeacherSessions = array_values(array_diff($availableTeacherSessions, ['Evening']));
                array_push($availableTeacherSessions, 'Evening 1', 'Evening 2');
            }
            if (in_array($baseSession, ['Evening 1', 'Evening 2'], true)) {
                $chosenPeriod = $eveningPeriods[(int) substr($baseSession, -1) - 1];
                $baseSession = 'Evening';
                $query->where('starts_at', '<', $chosenPeriod->ends_at)->where('ends_at', '>', $chosenPeriod->starts_at);
            }
        } elseif (in_array($baseSession, ['Evening 1', 'Evening 2'], true)) {
            $baseSession = 'Evening';
        }
        $classroomSession = $view === 'classrooms' ? $baseSession : null;
        $teacherSession = ($teacherProgram || $showTeacherSearch || ($teacherId && $user->teacher_session_programs)) && ! $legacyTeacherView ? $baseSession : null;
        if ($teacherSession) {
            $request->validate(['session' => \Illuminate\Validation\Rule::in(array_merge(
                $availableTeacherSessions, \App\Support\ProgramSessions::for($teacherProgram)
            ))]);
        }
        $teachers = User::where('role', 'teacher')->when($teacherId, fn ($q) => $q->whereKey($teacherId))->orderBy('name')->get()
            ->when(! $teacherId && $teacherProgram, fn ($teachers) => $teachers
                ->filter(fn (User $teacher) => in_array($teacherProgram, $teacher->teachingPrograms(), true))->values());
        $unassignedTeachers = collect();
        $scheduledTeacherIds = collect();
        if ($view === 'teachers' && $user->role === 'administrator') {
            $scheduledTeacherIds = Schedule::forAcademicYear($academicYear)->whereNotNull('teacher_id')->select('teacher_id');
            $bookedTeacherIds = \App\Models\ClassroomBooking::whereNotNull('teacher_id')->select('teacher_id');

            $unassignedTeachers = User::where('role', 'teacher')->where('status', 'active')
                ->whereNotIn('id', $scheduledTeacherIds)->whereNotIn('id', $bookedTeacherIds)
                ->orderBy('name')->get();
        }
        if (! $teacherId && $timetableProgram && $view !== 'teachers') $query->whereHas('schoolClass', fn ($q) => $q->where('program', $timetableProgram));
        $rooms = Classroom::when($teacherId, fn ($q) => $q->whereIn('id', (clone $query)->select('classroom_id')))
            ->when(! $teacherId && $timetableProgram, fn ($q) => $q->where(function ($q) use ($timetableProgram) {
            $q->whereHas('bookings.classGroup', fn ($q) => $q->where('program', $timetableProgram))
                ->orWhereHas('lessons.schoolClass', fn ($q) => $q->where('program', $timetableProgram));
        }))->orderBy('room_number')->get();
        if ($restricted) $query->whereIn('school_class_id', $classes->map->timetableOwnerId()->unique()->all());
        if ($view === 'teachers') {
            abort_if($restricted, 404);
            $programTeacherIds = $teachers->modelKeys();
            if ($teacherSearch !== '') {
                $teachers = $teachers->filter(fn (User $teacher) => mb_stripos($teacher->name, $teacherSearch) !== false)->values();
            }
            if ($teacherId && $teacherSession) {
                $query->whereHas('schoolClass', fn ($q) => $q->where('session', $teacherSession));
            }
            if (! $teacherId && ($teacherSession || $subjectSearch)) {
                if ($teacherSession) $query->whereHas('schoolClass', fn ($q) => $q->where('session', $teacherSession));
                $matchingLessons = clone $query;
                if ($subjectSearch) $matchingLessons->whereHas('subject', fn ($q) => $q->where('name', $subjectSearch));
                $sessionTeacherIds = $matchingLessons->distinct()->pluck('teacher_id');
                if ($teacherSession && ! $subjectSearch) {
                    $sessionTeacherIds = $sessionTeacherIds->merge($teachers->filter(fn (User $teacher) =>
                        collect($teacher->teacher_session_programs ?? [])->contains(fn ($assignment, $slot) =>
                            (! $teacherProgram || $assignment['program'] === $teacherProgram)
                            && (!$chosenPeriod || ($assignment['period'] ?? null) == $chosenPeriod->id)
                            && (str_starts_with($slot, 'evening_') ? 'Evening' : $slot) === $teacherSession
                        )
                    )->modelKeys());
                }
                if ($subjectSearch) {
                    // Include assigned subject teachers even before their lessons
                    // have been scheduled for the selected academic year.
                    $assignedTeacherIds = Subject::where('name', $subjectSearch)
                        ->whereHas('schoolClass', function ($q) use ($teacherProgram, $teacherSession) {
                            if ($teacherProgram) $q->where('program', $teacherProgram);
                            if ($teacherSession) $q->where('session', $teacherSession);
                        })->whereNotNull('teacher_id')->pluck('teacher_id');
                    $sessionTeacherIds = $sessionTeacherIds->merge($assignedTeacherIds)->unique();
                }
                $teachers = $teachers->whereIn('id', $sessionTeacherIds)->values();
            }
            $scheduledTeacherIds = (clone $query)->whereIn('teacher_id', $teachers->modelKeys())->distinct()->pluck('teacher_id')->flip();
            $defaultTeacher = $teachers->first(fn ($teacher) => $scheduledTeacherIds->has($teacher->id)) ?? $teachers->first();
            $requestedTeacher = $request->integer('teacher');
            abort_if($teacherId && $requestedTeacher && $requestedTeacher !== $teacherId, 404);
            if ($requestedTeacher && User::withoutGlobalScope('archived')->whereKey($requestedTeacher)->where('role','teacher')->whereNotNull('archived_at')->exists()) $requestedTeacher = null;
            if (($teacherSession || $subjectSearch || $teacherSearch !== '') && $requestedTeacher) {
                abort_unless(in_array($requestedTeacher, $programTeacherIds, true), 404);
                if (! $teachers->contains('id', $requestedTeacher)) $requestedTeacher = null;
            }
            $selected = $requestedTeacher ?: ($request->user()->role === 'teacher' && $teachers->contains('id', $request->user()->id) ? $request->user()->id : $defaultTeacher?->id);
            abort_if($selected && ! $teachers->contains('id', $selected), 404);
            if ($selected) $query->where('teacher_id', $selected); else $query->whereRaw('1 = 0');
        } elseif ($view === 'classrooms') {
            $requestedRoom = $request->integer('classroom');
            if ($restricted) {
                $allowed = \App\Models\ClassroomBooking::whereIn('class_group_id', $classes->pluck('class_group_id'))->pluck('classroom_id')->merge(Schedule::whereIn('school_class_id', $classes->modelKeys())->pluck('classroom_id'));
                abort_if($requestedRoom && ! $allowed->contains($requestedRoom), 404);
                $rooms = $rooms->whereIn('id', $allowed);
            }
            if ($request->filled('grade')) {
                $grade = $request->integer('grade');
                $classIds = $classes->loadMissing('classGroup')->filter(fn (SchoolClass $class) => $class->timetableGrade() === $grade)->map->timetableOwnerId()->unique()->values();
                $query->whereIn('school_class_id', $classIds);
            }
            $roomDays = match ($request->input('class_days')) {
                'weekday' => TeacherManagementService::DAYS,
                'weekend' => TeacherManagementService::WEEKEND_DAYS,
                default => null,
            };
            if ($roomDays) {
                $query->whereIn('day', $roomDays);
            }
            if ($classroomSession) {
                $query->whereHas('schoolClass', fn ($classes) => $classes->where('session', $classroomSession));
            }
            if ($subjectSearch && !$teacherId) {
                $query->whereHas('subject', fn ($subjects) => $subjects->where('name', $subjectSearch));
            }
            if ($request->filled('grade') || $classroomSession || $subjectSearch || $roomDays) {
                $rooms = $rooms->whereIn('id', (clone $query)->distinct()->pluck('classroom_id'));
            }
            $selected = $rooms->contains('id', $requestedRoom) ? $requestedRoom : $rooms->first()?->id;
            if ($selected) $query->where('classroom_id', $selected); else $query->whereRaw('1 = 0');
        } else {
            $filtered = $classes->loadMissing('classGroup')
                ->reject(fn ($class) => $class->classGroup?->status === 'inactive')
                ->when($timetableProgram, fn ($c) => $c->where('program', $timetableProgram))
                ->when($request->filled('grade'), fn ($c) => $c->filter(fn ($class) => (int) ($class->classGroup?->grade) === $request->integer('grade')))
                ->when($request->filled('session'), fn ($c) => $c->where('session', $baseSession));
            if ($user->role === 'administrator' && $request->filled('student_search')) {
                $request->validate([
                    'student_search' => 'string|max:150',
                    'student_id' => 'nullable|integer|min:1',
                ]);
                $studentSearch = trim($request->input('student_search'));
                $prefix = strtr(mb_strtolower($studentSearch), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $studentMatches = Student::visibleTo($user)->enrolledIn($filtered->modelKeys())
                    ->where('status', 'active')
                    ->where(fn ($names) => $names->whereRaw("LOWER(TRIM(name)) LIKE ? ESCAPE '!'", [$prefix])
                        ->orWhereRaw("LOWER(name) LIKE ? ESCAPE '!'", ['% '.$prefix]))
                    ->orderByRaw('LOWER(TRIM(name))')->orderBy('student_number')
                    ->get(['id', 'name', 'student_number']);
                $selectedStudent = $studentMatches->find($request->integer('student_id'));
                if ($selectedStudent) {
                    $filtered = $filtered->whereIn('id', $selectedStudent->studyClasses()->pluck('school_classes.id'));
                }
            }
            $requestedClass = $request->integer('class');
            abort_if($requestedClass && ! $classes->contains('id', $requestedClass), 404);
            $selected = $requestedClass && $filtered->contains('id', $requestedClass) ? $requestedClass : $filtered->first()?->id;
            $studentClasses = $filtered;
            if ($selected) $query->where('school_class_id',$classes->firstWhere('id',$selected)->timetableOwnerId()); else $query->whereRaw('1 = 0');
        }
        $lessons = $query->orderBy('starts_at')->get();
        $periods = [['07:00','08:00'], ['08:00','09:00'], ['09:00','10:00'], ['10:00','11:00'], ['13:00','14:00'], ['14:00','15:00'], ['15:00','16:00'], ['16:00','17:00'], ['17:30','18:30'], ['18:30','19:30']];
        $scheduleProgram = $view === 'teachers'
            ? ($teachers->firstWhere('id', $selected)?->program ?? $teacherProgram)
            : $timetableProgram;
        $weeklyTeachingMinutes = null;
        $khmerTeacherSubjects = collect();
        $selectedTeacher = $view === 'teachers' ? $teachers->firstWhere('id', $selected) : null;
        $classTimetableLessons = collect();
        $pendingTeacherSessions = collect();
        if ($selectedTeacher?->teacher_session_programs) {
            $assignments = app(\App\Services\TeachingAttendance::class)->assignedSessionPrograms($selectedTeacher, academicYear: $academicYear);
            $classTimetableLessons = collect($assignments)
                ->filter(fn ($assignment) => empty($selectedTeacher->teacher_session_programs[$assignment['slot']]['assigned_lessons_only'])
                    && (! $teacherSession || $assignment['session'] === $teacherSession)
                    && (! $teacherId || ! $timetableProgram || $assignment['program'] === $timetableProgram))
                ->pluck('classLessons')->flatten(1)->unique('id')
                ->reject(fn (Schedule $reference) => $lessons->contains(fn (Schedule $lesson) => $lesson->day === $reference->day
                    && TeacherManagementService::overlaps($lesson->starts_at, $lesson->ends_at, $reference->starts_at, $reference->ends_at)));
            $pendingTeacherSessions = collect($assignments)->filter(fn ($assignment) =>
                ! empty($selectedTeacher->teacher_session_programs[$assignment['slot']]['assigned_lessons_only'])
                && (! $teacherSession || $assignment['session'] === $teacherSession)
                && (! $timetableProgram || $assignment['program'] === $timetableProgram)
                && ! $lessons->contains(fn (Schedule $lesson) => $lesson->subject_id
                    && $lesson->schoolClass?->program === $assignment['program']
                    && $lesson->schoolClass?->session === $assignment['session']
                    && ($assignment['session'] !== 'Evening' || (
                        $assignment['start'] && $assignment['end']
                        && substr($lesson->starts_at, 0, 5) >= $assignment['start']
                        && substr($lesson->ends_at, 0, 5) <= $assignment['end']
                    )))
            );
        }
        $classTimetableLessonIds = $classTimetableLessons->pluck('id')->flip();
        $gridLessons = $lessons->concat($classTimetableLessons);
        if ($scheduleProgram && ! $selectedTeacher?->teacher_session_programs) {
            $configuredSessions = \App\Support\ProgramSessions::for($scheduleProgram);
            $periods = array_values(array_filter($periods, function ($period) use ($configuredSessions) {
                $session = $period[0] < '12:00' ? 'Morning' : ($period[0] < '17:00' ? 'Afternoon' : 'Evening');
                return in_array($session, $configuredSessions, true);
            }));
        }
        if ($view === 'teachers') {
            $khmerTeacherIds = $teachers->where('program', 'Khmer')->modelKeys();
            if ($khmerTeacherIds) {
                $khmerTeacherSubjects = Schedule::forAcademicYear($academicYear)
                    ->whereIn('teacher_id', $khmerTeacherIds)
                    ->whereNotNull('subject_id')
                    ->with('subject:id,name')
                    ->get(['teacher_id', 'subject_id'])
                    ->groupBy('teacher_id')
                    ->map(fn ($entries) => $entries->pluck('subject.name')->filter()->unique()->sort()->join(', '))
                    ->filter();
                $unlistedTeacherIds = array_diff($khmerTeacherIds, $khmerTeacherSubjects->keys()->all());
                $khmerTeacherSubjects = $khmerTeacherSubjects->union(
                    Subject::forTeaching()->whereIn('teacher_id', $unlistedTeacherIds)->get(['teacher_id', 'name'])
                        ->groupBy('teacher_id')->map(fn ($subjects) => $subjects->pluck('name')->unique()->sort()->join(', '))
                );
            }
            if ($selectedTeacher) {
                $weeklyTeachingMinutes = Schedule::forAcademicYear($academicYear)
                    ->forTeachingTimetable($selectedTeacher)
                    ->whereIn('day', TeacherManagementService::DAYS)
                    ->where('entry_type', Schedule::TYPE_ACADEMIC)
                    ->get(['starts_at', 'ends_at'])
                    ->sum(fn (Schedule $lesson) => TeacherManagementService::duration($lesson->starts_at, $lesson->ends_at));
            }
            if ($selectedTeacher?->program === 'English') {
                $workingPeriods = app(TeacherManagementService::class)->periods($selectedTeacher);
                if ($workingPeriods->isNotEmpty()) {
                    $periods = array_values(array_filter($periods, function ($period) use ($workingPeriods, $lessons) {
                        [$from, $to] = $period;
                        // Keep existing lessons visible even when a profile needs correction.
                        if ($lessons->contains(fn ($lesson) => TeacherManagementService::overlaps($from, $to, $lesson->starts_at, $lesson->ends_at))) return true;
                        return $workingPeriods->contains(fn ($p) => ! $p->unavailable
                            && TeacherManagementService::minute($p->start_time) <= TeacherManagementService::minute($from)
                            && TeacherManagementService::minute($p->end_time) >= TeacherManagementService::minute($to)
                            && ! $workingPeriods->contains(fn ($blocked) => $blocked->unavailable && $blocked->weekday === $p->weekday && TeacherManagementService::overlaps($from, $to, $blocked->start_time, $blocked->end_time)));
                    }));
                }
            }
        }
        if ($view === 'students' && ($class = $classes->firstWhere('id', $selected))) {
            [$start,$end] = $class->sessionHours(); $periods = [];
            for ($minute = TeacherManagementService::minute($start); $minute + 60 <= TeacherManagementService::minute($end); $minute += 60) $periods[] = [sprintf('%02d:%02d',intdiv($minute,60),$minute%60),sprintf('%02d:%02d',intdiv($minute+60,60),($minute+60)%60)];
        }
        if ($sessionFilter = $teacherSession ?? $classroomSession) {
            $periods = array_values(array_filter($periods, fn ($p) => match ($sessionFilter) {
                'Morning' => $p[0] < '12:00',
                'Afternoon' => $p[0] >= '12:00' && $p[0] < '17:00',
                'Evening' => $p[0] >= '17:00',
            }));
        }
        if ($selectedTeacher?->teacher_session_programs) {
            foreach ($gridLessons as $lesson) {
                $start = TeacherManagementService::minute($lesson->starts_at);
                $end = TeacherManagementService::minute($lesson->ends_at);
                for ($minute = $start; $minute < $end; $minute += 60) {
                    $periods[] = [sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60),
                        sprintf('%02d:%02d', intdiv(min($end, $minute + 60), 60), min($end, $minute + 60) % 60)];
                }
            }
            $periods = collect($periods)->unique(fn ($period) => $period[0])->sortBy(fn ($period) => $period[0])->values()->all();
        }
        $breaks = $view === 'teachers' && $selected ? app(TeacherManagementService::class)->breaks(User::findOrFail($selected)) : collect();
        $repair = app(\App\Services\SchoolRoomAssignmentRepair::class);
        $roomIssues = $restricted ? [] : $repair->describeTimetable($gridLessons);
        $curriculum = null;
        if (! $restricted && ! $teacherId && $view === 'students' && ($cohort = $classes->firstWhere('id',$selected))) {
            $subjects = $cohort->timetableOwner()->subjects;
            foreach ($subjects as $subject) {
                if (!$subject->schedule_targets) continue;
                $weeks = $cohort->classGroup?->class_days ? [$cohort->classGroup->class_days] : ['weekday', 'weekend'];
                $target = 0;
                foreach ($weeks as $week) {
                    $days = $week === 'weekend' ? TeacherManagementService::WEEKEND_DAYS : TeacherManagementService::DAYS;
                    $entries = $lessons->where('subject_id', $subject->id)->whereIn('day', $days);
                    $minutes = $subject->scheduleTarget($academicYear, $week);
                    if ($minutes === null && $entries->isEmpty() && count($weeks) > 1) continue;
                    $target += $minutes ?? $subject->required_weekly_minutes
                        ?? $entries->sum(fn ($entry) => TeacherManagementService::duration($entry->starts_at, $entry->ends_at));
                }
                $subject->required_weekly_minutes = $target;
            }
            $unknown = $subjects->isEmpty() || $subjects->contains(fn ($s)=>$s->required_weekly_minutes === null);
            $missing = $subjects->filter(fn ($s)=>$s->required_weekly_minutes !== null && $lessons->where('subject_id',$s->id)->sum(fn ($entry)=>TeacherManagementService::duration($entry->starts_at,$entry->ends_at)) < $s->required_weekly_minutes)->pluck('name')->all();
            $excess = $subjects->filter(fn ($s)=>$s->required_weekly_minutes !== null && $lessons->where('subject_id',$s->id)->sum(fn ($entry)=>TeacherManagementService::duration($entry->starts_at,$entry->ends_at)) > $s->required_weekly_minutes)->pluck('name')->all();
            $curriculum = ['unknown'=>$unknown,'missing'=>array_values(array_unique($missing)), 'excess'=>array_values(array_unique($excess))];
        }
        if ($chosenPeriod) {
            $periods = [[substr($chosenPeriod->starts_at, 0, 5), substr($chosenPeriod->ends_at, 0, 5)]];
            $gridLessons = $gridLessons->filter(fn ($lesson) => $lesson->starts_at < $chosenPeriod->ends_at && $lesson->ends_at > $chosenPeriod->starts_at);
            $teacherSession = $teacherSession ? $request->input('session') : null;
        }
        $grid = TimetableGrid::build($gridLessons, $periods);
        $parentSchedule = null;
        if ($user->role === 'parent') {
            $today = \Carbon\CarbonImmutable::today('Asia/Phnom_Penh');
            $occupied = collect($grid['cells'])->sum(fn ($day) => count($day));
            $slots = count($periods) * count(TeacherManagementService::DAYS);
            $teaching = $lessons->reject(fn ($lesson) => $lesson->isRelaxation());
            $subjectMinutes = $teaching->filter(fn ($lesson) => $lesson->subject)
                ->groupBy(fn ($lesson) => $lesson->subject->name)
                ->map(fn ($entries) => $entries->sum(fn ($entry) => TeacherManagementService::duration($entry->starts_at, $entry->ends_at)));
            $weekdays = $lessons->whereIn('day', TeacherManagementService::DAYS)->groupBy('day');
            $todayLessons = $weekdays->get($today->format('l'), collect());
            $nextDay = $todayLessons->isEmpty()
                ? collect(range(1, 7))->map(fn ($offset) => $today->addDays($offset))->first(fn ($date) => $weekdays->has($date->format('l')))
                : null;
            $parentSchedule = [
                'today' => $today,
                'weekStart' => $today->startOfWeek(\Carbon\CarbonInterface::MONDAY),
                'todayLessons' => $todayLessons,
                'nextDay' => $nextDay,
                'nextLessons' => $nextDay ? $weekdays->get($nextDay->format('l')) : collect(),
                'utilization' => $slots ? (int) round(100 * $occupied / $slots) : 0,
                'occupied' => $occupied,
                'slots' => $slots,
                'teaching' => $teaching,
                'legend' => $subjectMinutes->sortDesc()->take(3),
                'subjects' => $teaching->pluck('subject_id')->filter()->unique()->count(),
                'days' => $teaching->whereIn('day', TeacherManagementService::DAYS)->pluck('day')->unique()->count(),
                'conflicts' => collect($grid['cells'])->sum(fn ($day) => collect($day)->filter(fn ($cell) => $cell && $cell['lessons']->count() > 1)->count()),
            ];
        }

        $previousSubjects = [];
        if ($user->role === 'administrator' && $view === 'students' && $lessons->contains(fn (Schedule $lesson) => $lesson->renewal_batch)) {
            $batch = DB::table('timetable_reset_settings')->where('id', 1)->value('batch');
            if ($batch) {
                $slot = fn (Schedule $lesson) => implode('|', [
                    $lesson->school_class_id, $lesson->academic_year, $lesson->day, $lesson->starts_at,
                ]);
                $original = Schedule::withoutGlobalScope('active')->where('reset_batch', $batch)
                    ->whereIn('school_class_id', $lessons->pluck('school_class_id')->filter()->unique())
                    ->forAcademicYear($academicYear)->with('subject:id,name')->get()->keyBy($slot);
                foreach ($lessons->where('renewal_batch', $batch) as $lesson) {
                    $old = $original->get($slot($lesson));
                    if ($old?->subject && $old->subject_id !== $lesson->subject_id) {
                        $previousSubjects[$lesson->id] = $old->subject->name;
                    }
                }
            }
        }

        $classDraftSlots = collect();
        $classDraftSubjects = collect();
        $classDraftTeachers = collect();
        if ($user->role === 'administrator' && $view === 'students' && ($cohort = $classes->firstWhere('id', $selected))) {
            $reset = DB::table('timetable_class_resets')->where('timetable_owner_id', $cohort->timetableOwnerId())
                ->where('academic_year', $academicYear)->first();
            if ($reset) {
                $draft = app(ClassResetDraft::class);
                $snapshot = json_decode($reset->snapshot, true, flags: JSON_THROW_ON_ERROR);
                $classDraftSlots = $draft->availableSlots($reset, $snapshot, $draft->originalLessons($reset));
                $classDraftSubjects = Subject::whereKey($classDraftSlots->pluck('subject_id')->filter()->unique()->all())->pluck('name', 'id');
                $classDraftTeachers = $draft->teacherNames($classDraftSlots);
            }
        }

        $displayProgram = $eveningProgram ?? ($view === 'students' ? $classes->firstWhere('id', $selected)?->program : null);
        if ($displayProgram && !$eveningProgram) {
            $eveningPeriods = \App\Models\EveningStudyPeriod::where('program', $displayProgram)->orderBy('id')->get();
        }
        $eveningLabels = $eveningPeriods->count() === 2
            ? $eveningPeriods->mapWithKeys(fn ($row, $i) => [substr($row->starts_at, 0, 5) => 'Evening '.($i + 1)])->all() : [];
        $splitPrograms = \App\Models\EveningStudyPeriod::select('program')->groupBy('program')
            ->havingRaw('COUNT(*) > 1')->pluck('program')->all();
        return compact('studentSearch', 'studentMatches', 'selectedStudent', 'filterPrograms', 'splitPrograms', 'eveningLabels', 'sessionOptions', 'scheduledTeacherIds', 'showTeacherSearch', 'teacherSearch', 'subjectSearch', 'subjectChoices', 'programs', 'timetableProgram', 'view', 'classes', 'teachers', 'rooms', 'selected', 'lessons', 'periods', 'breaks','roomIssues','curriculum','academicYear','studentClasses','teacherProgram','teacherSession','availableTeacherSessions','teacherId', 'parentSchedule', 'parentChildren', 'selectedChild', 'weeklyTeachingMinutes', 'unassignedTeachers', 'khmerTeacherSubjects', 'classTimetableLessonIds', 'pendingTeacherSessions', 'previousSubjects', 'classDraftSlots', 'classDraftSubjects', 'classDraftTeachers') + $grid;
    }

    public function index(Request $request)
    {
        return view('school.timetables.index', $this->context($request));
    }

    public function data(Request $request)
    {
        $context = $this->context($request);
        $template = match (true) {
            $request->boolean('fragment') => 'school.timetables._schedule',
            $request->boolean('compact') && $context['view'] === 'teachers' => 'school.timetables.compact-teacher',
            default => 'school.timetables.grid',
        };
        return response()->json(['html' => view($template, $context)->render()])->header('Cache-Control', 'no-store');
    }

    public function teacherSlotOptions(Request $request, TeacherManagementService $rules, LessonManagementService $service)
    {
        $data = $request->validate([
            'teacher' => 'required|integer',
            'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
            'day' => ['required', \Illuminate\Validation\Rule::in(TeacherManagementService::DAYS)],
            'start' => 'required|date_format:H:i',
            'end' => 'required|date_format:H:i|after:start',
            'subject' => 'nullable|string|max:255',
        ]);
        $teacher = User::where('role', 'teacher')->findOrFail($data['teacher']);
        $year = Schedule::forAcademicYear($data['academic_year']);
        $teacherLessons = (clone $year)->where('teacher_id', $teacher->id)->with('subject')->get();
        $qualifications = $rules->qualifications($teacher);
        $subjects = $qualifications;
        if ($subjects->isEmpty()) {
            $subjects = Subject::where('teacher_id', $teacher->id)->pluck('name')->merge($teacherLessons->pluck('subject.name'));
        }
        $subjects = $subjects->filter()->unique()->sort()->values();
        $day = $data['day'];
        $start = $data['start'];
        $end = $data['end'];
        $atTime = fn ($entry, $until) => TeacherManagementService::overlaps($start, $until, $entry->starts_at, $entry->ends_at);
        if ($teacherLessons->where('day', $day)->contains(fn ($entry) => $atTime($entry, $end))) {
            throw ValidationException::withMessages(['slot' => __('This teacher already has a lesson at this time.')]);
        }
        $result = [
            'teacher' => $teacher->name,
            'teacher_profile_url' => route('modules.show', ['teachers', $teacher->id]),
            'teacher_photo_url' => $teacher->profile_photo_url,
            'subjects' => $subjects,
            'classes' => [],
        ];
        $name = $data['subject'] ?? null;
        if ($name === null) {
            return response()->json($result)->header('Cache-Control', 'private, no-store');
        }
        if (!$subjects->containsStrict($name)) {
            throw ValidationException::withMessages(['subject' => __('Choose one of this teacher’s subjects.')]);
        }

        $classSubjects = Subject::forTeaching()->where('name', $name)->with(['schoolClass.classGroup', 'teacher'])
            ->whereHas('schoolClass', fn ($query) => $query->where('program', $teacher->program)
                ->whereNull('shared_timetable_class_id')
                ->whereDoesntHave('classGroup', fn ($group) => $group->where('class_days', 'weekend')->orWhere('status', '!=', 'active')))
            ->get();
        $classIds = $classSubjects->pluck('school_class_id');
        $lessons = (clone $year)->whereIn('day', TeacherManagementService::DAYS)->whereIn('school_class_id', $classIds)
            ->where(fn ($query) => $query->where('day', $day)->orWhereIn('subject_id', $classSubjects->modelKeys()))
            ->with('teacher')->orderBy('starts_at')->get()->groupBy('school_class_id');
        $eveningWindows = \App\Models\EveningStudyPeriod::where('program', $teacher->program)->get();
        $managed = $rules->managed($teacher->id);
        $breaks = $rules->breaks($teacher)->groupBy('weekday');
        $teacherDays = $teacherLessons->groupBy('day');
        $availability = [];
        $availabilityAt = function ($lessonDay, $from, $to, $ignore = null) use (&$availability, $rules, $teacher, $teacherDays, $breaks) {
            return $availability["$lessonDay-$from-$to-$ignore"] ??= match (true) {
                $teacherDays->get($lessonDay, collect())->contains(fn ($entry) =>
                    $entry->id !== $ignore && TeacherManagementService::overlaps($from, $to, $entry->starts_at, $entry->ends_at)) => 'Has another lesson',
                $breaks->get($lessonDay, collect())->contains(fn ($entry) =>
                    TeacherManagementService::overlaps($from, $to, $entry->start_time, $entry->end_time)) => 'Designated free period',
                !$rules->onDuty($teacher, $lessonDay, $from, $to) => 'Outside working hours',
                default => 'Available',
            };
        };
        $qualified = $teacher->status === 'active' && $qualifications->containsStrict($name);
        $result['classes'] = $classSubjects->map(function (Subject $subject) use ($lessons, $eveningWindows, $availabilityAt, $managed, $day, $start, $end, $atTime, $qualified, $teacher, $service) {
            $class = $subject->schoolClass;
            $entries = $lessons->get($class->id, collect());
            $subjectEntries = $entries->where('subject_id', $subject->id)->where('entry_type', Schedule::TYPE_ACADEMIC)
                ->sortBy(fn ($entry) => [array_search($entry->day, TeacherManagementService::DAYS, true), $entry->starts_at])->values();
            if ($subjectEntries->isNotEmpty()) {
                $times = $subjectEntries->map(fn ($entry) => [
                    'day' => $entry->day, 'start' => substr($entry->starts_at, 0, 5), 'end' => substr($entry->ends_at, 0, 5),
                    'teacher' => $entry->teacher?->name ?? $subject->teacher?->name,
                    'teacher_profile_url' => ($assigned = $entry->teacher ?? $subject->teacher) && !$assigned->archived_at
                        ? route('modules.show', ['teachers', $assigned->id])
                        : null,
                    'teacher_photo_url' => $assigned?->profile_photo_url,
                    'matches_slot' => $entry->day === $day && $atTime($entry, $end),
                    'availability' => $availabilityAt($entry->day, $entry->starts_at, $entry->ends_at, $entry->id),
                ]);
                $first = $times->firstWhere('matches_slot', true) ?? $times->first();
                $blocker = match (true) {
                    !$qualified => 'An active teacher with this subject qualification is required.',
                    $times->contains(fn ($time) => $time['availability'] !== 'Available') => 'The teacher must be available for every lesson shown.',
                    $subjectEntries->contains(fn ($entry) => !$entry->academic_year || !$entry->classroom_id) => 'Every lesson needs an academic year and physical classroom.',
                    !$subjectEntries->contains(fn ($entry) => (int) $entry->teacher_id !== $teacher->id) => 'This teacher is already assigned.',
                    default => null,
                };

                return [[
                    'class' => $class->label, 'start' => $first['start'], 'end' => $first['end'], 'scheduled' => true,
                    'matches_slot' => $first['matches_slot'],
                    'teachers' => $times->pluck('teacher')->filter()->unique()->values(),
                    'lessons' => $times, 'blocker' => $blocker,
                    'replacement' => $blocker === null ? [
                        'url' => route('timetables.teacher-slot-replace', $subject),
                        'version' => $service->assignmentVersion($subjectEntries),
                    ] : null,
                ]];
            }

            $duration = \App\Support\KhmerLessonDuration::minutes($subject);
            $until = TeacherManagementService::minute($start) + max(60, $duration, TeacherManagementService::duration($start, $end));
            $slotEnd = sprintf('%02d:%02d', intdiv($until, 60), $until % 60);
            [$opens, $closes] = $class->sessionHours();
            $fits = $start >= $opens && $slotEnd <= $closes
                && TeacherManagementService::duration($opens, $start) % 60 === 0;
            if ($class->session === 'Evening' && $eveningWindows->isNotEmpty()) {
                $fits = $fits || $eveningWindows->contains(fn ($window) =>
                    $start >= substr($window->starts_at, 0, 5) && $slotEnd <= substr($window->ends_at, 0, 5)
                    && TeacherManagementService::duration($window->starts_at, $start) % 60 === 0);
            }
            $availability = $availabilityAt($day, $start, $slotEnd);
            if (!$fits || ($availability !== 'Available' && !(!$managed && $availability === 'Outside working hours'))
                || $entries->where('day', $day)->contains(fn ($entry) => $atTime($entry, $slotEnd))) return [];

            return [[
                'class' => $class->label, 'start' => $start, 'end' => $slotEnd, 'scheduled' => false,
                'matches_slot' => true,
                'teachers' => array_values(array_filter([$subject->teacher?->name])),
                'availability' => $availability,
            ]];
        })->collapse()->sortBy([['matches_slot', 'desc'], ['scheduled', 'desc'], ['class', 'asc']])->values();

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function replacementCandidates(Request $request, Subject $subject, LessonManagementService $service)
    {
        $data = $request->validate([
            'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
            'class_days' => 'required|in:weekday,weekend',
        ]);

        return response()->json($service->replacementCandidates($subject, $data['academic_year'], $data['class_days']))
            ->header('Cache-Control', 'private, no-store');
    }

    public function replaceTeacherForSubject(Request $request, Subject $subject, LessonManagementService $service)
    {
        $data = $request->validate([
            'teacher' => 'required|integer|exists:users,id',
            'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'],
            'version' => 'required|string|size:64',
            'class_days' => 'sometimes|required|in:weekday,weekend',
        ]);

        return response()->json([
            'updated' => $service->replaceSubjectTeacher($subject, $data['academic_year'], (int) $data['teacher'], $data['version'], $data['class_days'] ?? 'weekday'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function diagnostics()
    {
        return view('school.timetables.diagnostics', ['report' => app(TimetableDiagnostics::class)->report()]);
    }

    public function setupCurriculum(Request $request)
    {
        $request->validate(['use_school_defaults' => 'required|accepted']);
        $count = app(TeacherManagementService::class)->locked(function () {
            $classes = SchoolClass::whereDoesntHave('subjects')->orWhereHas('subjects', fn ($q) => $q->whereNull('required_weekly_minutes'))->get();
            if ($classes->isEmpty()) return 0;
            $backup = app(\App\Services\TimetableBackup::class)->create();
            $changes = $classes->map(fn ($class) => app(\App\Services\CurriculumSetupService::class)->configure($class));
            $path = 'timetable-drafts/curriculum-setup-'.Str::uuid().'.json';
            if (! \Illuminate\Support\Facades\Storage::disk('local')->put($path, json_encode(['backup'=>$backup,'classes'=>$changes,'source'=>'administrator_school_defaults'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))) throw new \RuntimeException('Could not save curriculum setup report.');
            return $classes->count();
        });
        return back()->with('success', $count ? 'Weekly hours configured for '.$count.' class sessions using school defaults. Review Scheduling Settings before generating remaining lessons.' : 'Weekly hours are already configured for every class.');
    }

    public function schoolAudit(Request $request)
    {
        $report = app(\App\Services\SchoolTimetableAudit::class)->report();
        if ($request->input('format') === 'json') return response()->json($report)->header('Cache-Control','no-store');
        return view('school.timetables.school-audit',compact('report'));
    }

    public function form(Request $request, ?Schedule $lesson = null)
    {
        if (! $lesson && !$request->boolean('single')) {
            return view('school.timetables.week-planner', ['classes' => SchoolClass::with('classGroup.sessions')->orderBy('name')->get(), 'subjects' => Subject::where(fn ($q) => $q->whereNull('required_weekly_minutes')->orWhere('required_weekly_minutes', '>', 0))->orderBy('name')->get()]);
        }
        return view('school.timetables.lesson-form', ['lesson' => $lesson, 'classes' => SchoolClass::with('classGroup.sessions')->orderBy('name')->get(), 'subjects' => Subject::where(fn ($q) => $q->whereNull('required_weekly_minutes')->orWhere('required_weekly_minutes', '>', 0))->orderBy('name')->get(), 'teachers' => User::where('role', 'teacher')->where('status', 'active')->get(), 'rooms' => Classroom::where('status', 'active')->get()]);
    }

    public function autoFill(Request $request, \App\Services\KhmerWeekPlanner $planner)
    {
        $data = $request->validate(['school_class_id' => 'required|integer|exists:school_classes,id', 'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/']]);
        return response()->json($planner->preview(SchoolClass::findOrFail($data['school_class_id']), $data['academic_year']))->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, LessonManagementService $service)
    {
        if ($request->has('slots')) {
            $data = $request->validate(['slots' => 'required|array|min:1|max:100', 'slots.*' => 'required|array', 'school_class_id' => 'required|integer|exists:school_classes,id', 'academic_year' => ['required','regex:/^\d{4}-\d{4}$/'], 'room_change_reason' => 'nullable|string|max:500']);
            app(TeacherManagementService::class)->locked(function () use ($data, $service) {
                foreach ($data['slots'] as $slot) {
                    $service->save(array_merge($slot, \Illuminate\Support\Arr::only($data, ['school_class_id', 'academic_year', 'room_change_reason'])));
                }
            });
            return redirect()->route('timetables.index', ['class' => $data['school_class_id']])->with('success', 'Planned lessons saved in all three schedules.');
        }
        $service->save($request->all());
        return redirect()->route('timetables.index', ['class' => $request->input('school_class_id')])->with('success', 'Lesson saved in all three schedules.');
    }

    public function update(Request $request, Schedule $lesson, LessonManagementService $service)
    {
        $request->validate(['confirm' => 'required|accepted', 'version' => 'required|string']);
        $service->save($request->all(), $lesson);
        return redirect()->route('timetables.index', ['class' => $lesson->school_class_id])->with('success', 'Shared lesson updated.');
    }

    public function cancel(Request $request, Schedule $lesson, LessonManagementService $service)
    {
        $request->validate(['confirm' => 'required|accepted', 'version' => 'required|string']);
        $service->cancel($lesson, $request->input('version'));
        return back()->with('success', 'Lesson cancelled in all views. History and room reservations retained.');
    }

    public function options(Request $request, LessonManagementService $service)
    {
        $request->validate(['school_class_id' => 'required|integer|exists:school_classes,id', 'subject_id' => 'required|integer|exists:subjects,id', 'day' => ['required', \Illuminate\Validation\Rule::in(TeacherManagementService::ALL_DAYS)], 'starts_at' => 'required|date_format:H:i', 'ends_at' => 'required|date_format:H:i', 'ignore_lesson' => 'nullable|integer|exists:schedules,id','academic_year'=>['nullable','regex:/^\d{4}-\d{4}$/']]);
        $data = $request->all();
        $lesson = $request->filled('ignore_lesson') ? Schedule::findOrFail($request->integer('ignore_lesson')) : new Schedule;
        $subject = Subject::findOrFail($request->integer('subject_id'));
        $selectedClass = SchoolClass::findOrFail($data['school_class_id']);
        if ($subject->school_class_id !== $selectedClass->id) throw ValidationException::withMessages(['subject_id' => 'Choose a subject belonging to the selected class.']);
        if ($selectedClass->shared_timetable_class_id && $subject->school_class_id === $selectedClass->id) {
            $owner = $selectedClass->timetableOwner();
            $data['school_class_id'] = $owner->id;
            $subject = $owner->subjects()->where('name', $subject->name)->firstOrFail();
        }
        $rooms = Classroom::where('status', 'active')->get()->filter(function ($room) use ($service, $data, $lesson, $subject) {
            $slot = clone $lesson;
            $slot->fill(array_intersect_key($data, array_flip(['school_class_id','day','starts_at','ends_at','academic_year'])) + ['classroom_id' => $room->id, 'room' => $room->room_number, 'entry_type' => 'academic', 'subject_id' => $subject->id, 'teacher_id' => null]);
            try { $service->validate($slot, false); return true; } catch (ValidationException $e) { return false; }
        });
        $rules = app(TeacherManagementService::class);
        $teacherStatuses = User::where('role', 'teacher')->where('status', 'active')->orderBy('name')->get()
            ->filter(fn (User $teacher) => in_array($selectedClass->program, $teacher->teachingPrograms(), true))
            ->map(function ($teacher) use ($rules, $service, $subject, $data, $lesson, $rooms) {
            if (! $rules->qualifications($teacher)->contains($subject->name)) return null;
            $roomIds = [];
            $reason = 'No available classroom fits this class and period.';
            // Room/cohort constraints were checked above. Changing the teacher
            // adds only teacher constraints, which do not depend on the room.
            if ($room = $rooms->first()) {
                $slot = clone $lesson;
                $slot->fill(array_intersect_key($data, array_flip(['school_class_id','day','starts_at','ends_at','academic_year'])) + ['classroom_id' => $room->id, 'room' => $room->room_number, 'entry_type' => 'academic', 'subject_id' => $subject->id, 'teacher_id' => $teacher->id]);
                try { $service->validate($slot); $roomIds = $rooms->pluck('id')->all(); } catch (ValidationException $e) { $reason = $e->getMessage(); }
            }
            return ['id' => $teacher->id, 'name' => $teacher->name, 'program' => $teacher->program, 'room_ids' => $roomIds, 'available' => count($roomIds) > 0, 'reason' => $roomIds ? null : $reason];
        })->filter()->values();
        $teachers = $teacherStatuses->where('available', true)->values();
        return response()->json(['teachers' => $teachers, 'teacher_statuses' => $teacherStatuses, 'rooms' => $rooms->map->only(['id','room_number'])->values()])->header('Cache-Control', 'no-store');
    }

    public function preview(Request $request, UnifiedTimetableGenerator $generator)
    {
        $data = $request->validate(['classes' => 'nullable|array', 'classes.*' => 'integer|exists:school_classes,id', 'academic_year' => ['nullable','regex:/^\d{4}-\d{4}$/']]);
        if (empty($data['classes'])) {
            $draft = app(\App\Services\KhmerTimetableDraft::class)->prepare($data['academic_year'] ?? null);
            if ($draft['status'] === 'blocked') {
                $request->session()->forget('unified_timetable_preview');
                return view('school.timetables.blocked', compact('draft'));
            }
            $plan = $draft['plan'];
        } else $plan = $generator->preview($data['classes'], $data['academic_year'] ?? null);
        $token = (string) Str::uuid();
        $request->session()->put('unified_timetable_preview', ['plan' => $plan, 'token' => $token, 'created' => time()]);
        return view('school.timetables.preview', compact('plan', 'token'));
    }

    public function confirm(Request $request, UnifiedTimetableGenerator $generator)
    {
        $request->validate(['token' => 'required|string', 'confirm' => 'required|accepted']);
        $preview = $request->session()->get('unified_timetable_preview');
        if (! $preview || time() - $preview['created'] > 1800 || ! hash_equals($preview['token'], $request->input('token'))) app(TeacherManagementService::class)->fail('Preview expired or already used. Generate another.');
        if ($preview['plan']['replace']) $request->validate(['replace' => 'required|accepted']);
        $backup = $generator->confirm($preview['plan']);
        $request->session()->forget('unified_timetable_preview');
        return redirect()->route('timetables.index')->with('success', 'Khmer timetable published. Curriculum approval remains separate. Backup: '.$backup);
    }

    public function conflicts(Schedule $lesson)
    {
        $all = Schedule::with(['teacher','subject','schoolClass','classroom'])->where('day', $lesson->day)->where('starts_at', '<', $lesson->ends_at)->where('ends_at', '>', $lesson->starts_at)->get();
        return view('school.timetables.conflicts', compact('lesson', 'all'));
    }
}
