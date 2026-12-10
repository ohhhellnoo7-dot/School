<?php

namespace App\Services;

use App\Models\{ClassroomBooking, Schedule, SchoolClass, Subject, User};
use App\Support\TeacherSessionPrograms;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ClassDraftTeachers
{
    public function __construct(private TeacherManagementService $rules, private ClassResetDraft $draft) {}

    public function candidates(object $reset, array $slot, Subject $subject, ?int $teacherId = null): Collection
    {
        $class = SchoolClass::findOrFail($reset->timetable_owner_id);
        $teachers = User::where('role', 'teacher')->where('status', 'active')
            ->when($teacherId, fn ($query) => $query->whereKey($teacherId))
            ->where(fn ($query) => $query->whereIn('id', DB::table('teacher_qualifications')
                ->select('teacher_id'))->orWhereNotNull('secondary_teacher_qualifications'))
            ->orderBy('name')->get();
        $lessons = Schedule::forAcademicYear($reset->academic_year)->whereIn('teacher_id', $teachers->modelKeys())
            ->with('subject', 'schoolClass')->get()->groupBy('teacher_id');
        $bookings = ClassroomBooking::whereIn('teacher_id', $teachers->modelKeys())->onDay($slot['day'])
            ->overlapping($this->rules::minute($slot['from']), $this->rules::minute($slot['to']))->get()->groupBy('teacher_id');
        $draftCommitments = $this->draftCommitments($reset, $slot['key']);
        $overlaps = fn ($from, $to) => $this->rules::overlaps($slot['from'], $slot['to'], $from, $to);
        $weekend = in_array($slot['day'], $this->rules::WEEKEND_DAYS, true);

        return $teachers->map(function (User $teacher) use ($class, $slot, $subject, $lessons, $bookings, $draftCommitments, $overlaps, $weekend) {
            $scheduled = $lessons->get($teacher->id, collect());
            $planned = $draftCommitments->get($teacher->id, collect());
            $plannedMinutes = $planned->filter(fn ($other) => in_array($other['day'], $this->rules::WEEKEND_DAYS, true) === $weekend)->sum('minutes');

            $busy = $bookings->has($teacher->id)
                || $scheduled->contains(fn ($lesson) => $lesson->day === $slot['day'] && $overlaps($lesson->starts_at, $lesson->ends_at))
                || $planned->contains(fn ($other) => $other['day'] === $slot['day'] && $overlaps($other['from'], $other['to']));
            $free = ! $busy && ($this->rules->onDuty($teacher, $slot['day'], $slot['from'], $slot['to'])
                    || $this->rules->canWorkAssignedSession($teacher, $class, $slot['day'], $slot['from'], $slot['to'])
                    || $this->rules->canAddWeekendWork($teacher, $class, $slot['day'], $slot['from'], $slot['to']))
                && ! $this->rules->breaks($teacher)->contains(fn ($break) => $break->weekday === $slot['day'] && $overlaps($break->start_time, $break->end_time));
            $primary = $this->rules->primaryQualifications($teacher)->all();
            $qualifications = collect($teacher->teachingPrograms())->mapWithKeys(fn ($program) => [$program => $program === $teacher->program
                ? $primary : array_values($teacher->secondary_teacher_qualifications[$program] ?? [])]);
            $assignable = $free && ($teacher->program === $class->program
                || app(TeacherSessionPrograms::class)->covers($teacher, $class, $slot['from'], $slot['to']))
                && in_array($subject->name, $qualifications->get($class->program, $primary), true)
                && $this->rules->limit($teacher) >= $plannedMinutes + $slot['minutes'] + $scheduled
                    ->filter(fn ($lesson) => in_array($lesson->day, $this->rules::WEEKEND_DAYS, true) === $weekend)
                    ->sum(fn ($lesson) => $this->rules::duration($lesson->starts_at, $lesson->ends_at))
                && ! $this->rules->exceedsSubjectLimit($teacher, $subject, $scheduled);
            $sessions = collect($teacher->teacher_session_programs ?? [])->map(fn ($assignment, $key) => [
                'program' => $assignment['program'], 'session' => str_starts_with($key, 'evening_') ? 'Evening' : $key,
            ])->values()->concat($scheduled->filter(fn ($lesson) => $lesson->schoolClass?->session)->map(fn ($lesson) => [
                'program' => $lesson->schoolClass->program, 'session' => $lesson->schoolClass->session,
            ]));
            if ($teacher->program) {
                $periods = $this->rules->periods($teacher)->where('unavailable', false);
                foreach ($this->rules::SESSIONS as $session => [$start, $end]) {
                    if ($periods->contains(fn ($period) => $this->rules::overlaps($start, $end, $period->start_time, $period->end_time))) {
                        $sessions->push(['program' => $teacher->program, 'session' => $session]);
                    }
                }
            }

            return [
                'id' => $teacher->id, 'name' => $teacher->name, 'photo' => $teacher->profile_photo_url,
                'program' => $teacher->program, 'subjects' => $qualifications, 'sessions' => $sessions->unique()->values(),
                'availability' => $free ? 'free' : ($busy ? 'busy' : 'unavailable'), 'assignable' => $assignable,
            ];
        })->sortBy(fn ($candidate) => match (true) {
            $candidate['assignable'] => 0,
            $candidate['availability'] === 'free' => 1,
            $candidate['availability'] === 'busy' => 3,
            default => 2,
        })->values();
    }

    public function weeklyAvailability(object $reset, User $teacher, string $program, string $session): array
    {
        $sessionSlots = collect(app(TeacherSessionPrograms::class)->slots())->filter(
            fn ($programs, $key) => ($session === 'Evening' ? str_starts_with($key, 'evening_') : $key === $session)
                && isset($programs[$program])
        )->map(fn ($programs) => $programs[$program]);
        $assignments = $teacher->teacher_session_programs ?? [];
        $configured = $sessionSlots->filter(fn ($hours, $key) => ($assignments[$key]['program'] ?? null) === $program);
        [$start, $end] = $sessionSlots->isNotEmpty()
            ? [$sessionSlots->min('start'), $sessionSlots->max('end')] : $this->rules::SESSIONS[$session];
        $work = $this->rules->periods($teacher)->groupBy('weekday');
        $breaks = $this->rules->breaks($teacher)->groupBy('weekday');
        $bookings = ClassroomBooking::where('teacher_id', $teacher->id)->get()->groupBy('day_of_week');
        $lessons = Schedule::forAcademicYear($reset->academic_year)->where('teacher_id', $teacher->id)->get()->groupBy('day');
        $drafts = $this->draftCommitments($reset)->get($teacher->id, collect())->groupBy('day');
        $days = $this->rules::DAYS;
        foreach ($this->rules::WEEKEND_DAYS as $day) {
            if (collect([$work, $bookings, $lessons, $drafts])->contains(fn ($items) => $items->has($day))) $days[] = $day;
        }

        $rows = [];
        $clock = fn (int $minute) => sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
        $limit = $this->rules::minute($end);
        for ($minute = $this->rules::minute($start); $minute < $limit; $minute += 60) {
            $from = $clock($minute);
            $to = $clock(min($minute + 60, $limit));
            $overlaps = fn ($a, $b) => $this->rules::overlaps($from, $to, $a, $b);
            $cells = [];
            foreach ($days as $day) {
                $periods = $work->get($day, collect());
                $busy = $lessons->get($day, collect())->concat($bookings->get($day, collect()))
                    ->contains(fn ($entry) => $overlaps($entry->starts_at, $entry->ends_at))
                    || $drafts->get($day, collect())->contains(fn ($entry) => $overlaps($entry['from'], $entry['to']));
                $blocked = $periods->contains(fn ($period) => $period->unavailable && $overlaps($period->start_time, $period->end_time))
                    || $breaks->get($day, collect())->contains(fn ($period) => $overlaps($period->start_time, $period->end_time));
                $working = $periods->contains(fn ($period) => ! $period->unavailable
                    && $this->rules::minute($period->start_time) <= $minute && $this->rules::minute($period->end_time) >= $this->rules::minute($to))
                    || (in_array($day, $this->rules::DAYS, true) && $configured->contains(fn ($hours) => $hours['start'] <= $from && $hours['end'] >= $to));
                $cells[$day] = $busy ? 'busy' : ($working && ! $blocked ? 'free' : 'unavailable');
            }
            $rows[] = ['from' => $from, 'to' => $to, 'cells' => $cells];
        }

        return ['days' => $days, 'rows' => $rows];
    }

    private function draftCommitments(object $reset, ?string $exceptSlot = null): Collection
    {
        $draftCommitments = collect();
        foreach (DB::table('timetable_class_resets')->where('academic_year', $reset->academic_year)->get() as $saved) {
            $snapshot = json_decode($saved->snapshot, true, flags: JSON_THROW_ON_ERROR);
            if (empty($snapshot['draft_teachers'])) continue;
            $otherSlots = $this->draft->availableSlots($saved, $snapshot, $this->draft->originalLessons($saved));
            foreach ($otherSlots as $other) {
                if ($saved->batch === $reset->batch && $other['key'] === $exceptSlot) continue;
                if ($other['teacher_id']) $draftCommitments->push($other);
            }
        }
        return $draftCommitments->groupBy('teacher_id');
    }
}
