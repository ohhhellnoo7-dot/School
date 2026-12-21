<?php

namespace Tests\Feature;

use App\Models\{ClassGroup, Classroom, ClassroomBooking, SchoolClass, Subject, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableTeacherSessionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekend_exchange_requires_a_cover_or_explicit_vacancy_and_can_be_undone(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $profile = ['role' => 'teacher', 'status' => 'active', 'program' => 'English'];
        $busy = User::factory()->create($profile);
        $cover = User::factory()->create($profile + ['weekend_teaching' => ['program' => 'English']]);
        $weekday = User::factory()->create($profile);
        $year = '2026-2027';
        foreach ([1 => null, 5 => $busy->id] as $grade => $id) {
            $classes[$grade] = SchoolClass::create(['name' => 'Grade '.$grade, 'section' => 'A', 'program' => 'English', 'session' => 'Morning']);
            $subjects[$grade] = Subject::create(['name' => 'Reading', 'code' => 'READ'.$grade, 'school_class_id' => $classes[$grade]->id]);
            DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $classes[$grade]->id,
                'subject_id' => $subjects[$grade]->id, 'teacher_id' => $id, 'day' => 'Saturday', 'entry_type' => 'academic',
                'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'R'.$grade]);
        }
        $filters = ['class_days' => 'weekend', 'academic_year' => $year];
        $records = route('timetables.class-records', $filters + ['class' => $classes[1]->id]);
        $this->get($records)->assertOk()
            ->assertDontSee('<template data-weekend-picker>&lt;', false)
            ->assertSeeInOrder(['data-find-session-teacher', '<template data-weekend-picker><div', '<input type="search" class="form-control" data-edit-teacher-search',
                'data-scheduled-match="'.$busy->id.'"', 'data-edit-teacher="'.$cover->id.'"', '</template>'], false)
            ->assertDontSee($weekday->name);
        $this->get(route('timetables.teacher-sessions', $filters))->assertOk()->assertSee($busy->name)
            ->assertSee($cover->name)->assertDontSee($weekday->name);
        $this->get(route('timetables.teacher-sessions', $filters + ['add_weekend' => 1]))->assertOk()->assertSee($weekday->name);
        $url = route('timetables.teacher-sessions.change-class', $subjects[1]);
        foreach ([0, $cover->id] as $choice) {
            $panel = $this->get(route('timetables.teacher-sessions', $filters + ['class_id' => $classes[1]->id,
                'whole_class' => 1, 'swap_teacher' => 0]))->assertOk()->assertSee('Exchange teacher')->assertDontSee($weekday->name)
                ->assertSee('type="hidden" name="cover_teacher" value="0"', false)
                ->assertSee('type="hidden" name="confirm_vacancy" value="1"', false)
                ->assertSee('will be unassigned.')->assertDontSee('Choose an option');
            $data = $filters + ['operation' => 'exchange', 'whole_class' => 1, 'current_teacher' => 0,
                'teacher_id' => $busy->id, 'exchange_class' => $classes[5]->id,
                'version' => $panel->viewData('classAssignments')->first()['version'],
                'exchange_version' => $panel->viewData('exchangeOptions')->get($busy->id)->sole()['version']];
            $this->postJson($url, $data + ['cover_teacher' => '0'])->assertUnprocessable();
            $this->postJson($url, $data + ['cover_teacher' => $weekday->id])->assertUnprocessable();
            $this->postJson($url, $data + ['cover_teacher' => $choice, 'confirm_vacancy' => '1'])->assertNoContent();
            $this->assertSame($busy->id, $subjects[1]->schedules()->sole()->teacher_id);
            $this->assertSame($choice ?: null, $subjects[5]->schedules()->sole()->teacher_id);
            $this->get($records)->assertOk()->assertDontSee('data-weekend-picker', false);
            app(\App\Services\ScheduleSubjectHours::class)->restoreFollow($year, $classes[1]);
            $this->assertNull($subjects[1]->schedules()->sole()->teacher_id);
            $this->assertSame($busy->id, $subjects[5]->schedules()->sole()->teacher_id);
        }
    }

    public function test_find_teacher_checks_all_weekend_lessons_without_queries_per_candidate(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'program' => 'English', 'session' => 'Morning']);
        $year = '2026-2027';
        foreach (['Saturday', 'Sunday'] as $day) {
            foreach ([7, 8, 9] as $hour) {
                $subject = Subject::create(['name' => $day.$hour, 'code' => $day.$hour, 'school_class_id' => $class->id]);
                DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $class->id,
                    'subject_id' => $subject->id, 'day' => $day, 'entry_type' => 'academic', 'room' => '7B',
                    'starts_at' => sprintf('%02d:00', $hour), 'ends_at' => sprintf('%02d:00', $hour + 1)]);
            }
        }
        $profile = ['role' => 'teacher', 'status' => 'active', 'program' => 'Khmer', 'weekend_teaching' => ['program' => 'English']];
        $busy = User::factory()->create($profile);
        $other = SchoolClass::create(['name' => 'Grade 2', 'section' => 'A', 'program' => 'English', 'session' => 'Morning']);
        $otherSubject = Subject::create(['name' => 'Reading', 'code' => 'READ2', 'school_class_id' => $other->id]);
        DB::table('schedules')->insert(['school_class_id' => $other->id, 'teacher_id' => $busy->id,
            'subject_id' => $otherSubject->id, 'entry_type' => 'academic',
            'academic_year' => $year, 'day' => 'Sunday', 'starts_at' => '09:30', 'ends_at' => '10:30', 'room' => '8A']);
        $url = route('timetables.teacher-sessions', ['academic_year' => $year, 'class_days' => 'weekend',
            'class_id' => $class->id, 'swap_teacher' => 0, 'whole_class' => 1]);
        $open = User::factory()->create($profile);
        DB::enableQueryLog();
        $this->assertSame([$open->id], $this->get($url)->assertOk()->viewData('teachers')->modelKeys());
        $baseline = count(DB::getQueryLog());
        User::factory()->count(15)->create($profile);
        DB::flushQueryLog();
        $this->get($url)->assertOk()->assertViewHas('teachers', fn ($choices) => $choices->count() === 16 && !$choices->contains($busy));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($baseline + 2, $queries, "Two candidates: $baseline queries. Seventeen candidates: $queries.");

        $regular = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $different = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English',
            'weekend_teaching' => ['program' => 'Japan']]);
        $panel = $this->get($url)->assertOk()->assertDontSee($regular->name)->assertSee($open->name)
            ->assertDontSee($different->name)->assertSee($busy->name)
            ->assertSee('data-scheduled-match="'.$busy->id.'"', false)->assertSee('Room 8A')
            ->assertDontSee('data-edit-teacher="'.$busy->id.'"', false)->assertDontSee('Time conflict');
        $this->assertSame(16, substr_count($panel->getContent(), 'data-edit-teacher='));
        $panel->assertDontSee('data-include-new-weekend', false)->assertDontSee('#'.$open->id)
            ->assertSee('data-available-teacher-count>16</strong>', false)->assertSee('Exchange teacher');
        $this->assertDoesNotMatchRegularExpression('/<li[^>]*data-edit-teacher=[^>]*\bhidden\b/', $panel->getContent());

        // A different class in the same English session conflicts even outside the requested hours.
        DB::table('schedules')->insert(['school_class_id' => $other->id, 'teacher_id' => $open->id,
            'academic_year' => $year, 'entry_type' => 'academic', 'day' => 'Saturday',
            'starts_at' => '10:00', 'ends_at' => '11:00', 'room' => '8A']);
        $unavailable = User::factory()->create($profile);
        DB::table('teacher_working_periods')->insert(['teacher_id' => $unavailable->id, 'weekday' => 'Sunday',
            'start_time' => '08:00', 'end_time' => '09:00', 'unavailable' => true]);
        $remaining = $this->get($url)->assertOk()->viewData('teachers');
        $this->assertCount(15, $remaining);
        $this->assertFalse($remaining->contains($open));
        $this->assertFalse($remaining->contains($unavailable));
    }

    public function test_evening_exchange_only_swaps_the_selected_period_and_can_be_undone(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $periods = \App\Models\EveningStudyPeriod::where('program', 'English')->orderBy('id')->get();
        $year = '2026-2027';
        foreach ([1, 2] as $grade) {
            $teachers[$grade] = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English',
                'teacher_session_programs' => ['evening_1' => ['program' => 'English', 'period' => $periods[0]->id]]]);
            $classes[$grade] = SchoolClass::create(['name' => 'Grade '.$grade, 'section' => 'A', 'program' => 'English', 'session' => 'Evening']);
            foreach ($periods as $index => $period) {
                $subject = Subject::create(['name' => 'Reading '.$index, 'code' => 'R'.$grade.$index, 'school_class_id' => $classes[$grade]->id]);
                $ids[$grade][$index] = DB::table('schedules')->insertGetId(['academic_year' => $year, 'school_class_id' => $classes[$grade]->id,
                    'teacher_id' => $teachers[$grade]->id, 'subject_id' => $subject->id, 'day' => 'Monday', 'entry_type' => 'academic',
                    'room' => 'E0'.$grade, 'starts_at' => $period->starts_at, 'ends_at' => $period->ends_at]);
            }
        }
        $base = ['academic_year' => $year, 'class_days' => 'weekday', 'whole_class' => 1, 'period_id' => $periods[0]->id];
        $page = $this->get(route('timetables.teacher-sessions', $base + ['class_id' => $classes[1]->id,
            'swap_teacher' => $teachers[1]->id]))->assertOk()->assertSee('Exchange teacher')
            ->assertSee('name="period_id" value="'.$periods[0]->id.'"', false);
        $group = $page->viewData('classAssignments')->first();
        $option = $page->viewData('exchangeOptions')->get($teachers[2]->id)->sole();
        $url = route('timetables.teacher-sessions.change-class', $group['slots']->first()->subject_id);
        $data = $base + ['operation' => 'exchange', 'current_teacher' => $teachers[1]->id, 'teacher_id' => $teachers[2]->id,
            'version' => $group['version'], 'exchange_class' => $classes[2]->id, 'exchange_version' => $option['version']];
        $this->postJson($url, ['period_id' => $periods[1]->id] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertNoContent();
        foreach ([1, 2] as $grade) {
            $this->assertDatabaseHas('schedules', ['id' => $ids[$grade][0], 'teacher_id' => $teachers[3 - $grade]->id]);
            $this->assertDatabaseHas('schedules', ['id' => $ids[$grade][1], 'teacher_id' => $teachers[$grade]->id]);
        }
        app(\App\Services\ScheduleSubjectHours::class)->restoreFollow($year, $classes[1]);
        foreach ([1, 2] as $grade) {
            $this->assertDatabaseHas('schedules', ['id' => $ids[$grade][0], 'teacher_id' => $teachers[$grade]->id]);
        }
    }

    public function test_header_swap_and_stop_only_change_the_selected_evening_period(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        [$old, $new] = User::factory()->count(2)->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English'])->all();
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'program' => 'English', 'session' => 'Evening']);
        $year = '2026-2027';
        foreach (['17:30' => '18:30', '18:30' => '19:30'] as $start => $end) {
            $period = \App\Models\EveningStudyPeriod::firstOrCreate(['program' => 'English',
                'starts_at' => $start, 'ends_at' => $end], ['label' => $start]);
            $first ??= $period->id;
            $subject = Subject::create(['name' => 'English '.$start, 'code' => $start, 'school_class_id' => $class->id]);
            DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $class->id,
                'teacher_id' => $old->id, 'subject_id' => $subject->id, 'day' => 'Monday', 'entry_type' => 'academic',
                'room' => 'E01', 'starts_at' => $start, 'ends_at' => $end]);
        }
        $new->update(['teacher_session_programs' => ['evening_1' => ['program' => 'English', 'period' => $first]]]);
        $url = route('timetables.class-records', ['academic_year' => $year, 'class' => $class->id,
            'program' => 'English', 'session' => 'Evening 1']);
        $action = $this->get($url)->assertOk()->assertSee('data-session-label="Evening 1"', false)
            ->assertDontSee('data-session-label="Evening 2"', false)->viewData('headerActions')->sole();
        $base = ['academic_year' => $year, 'class_days' => 'weekday', 'period_id' => $action['period'], 'whole_class' => 1];
        $preview = $this->get(route('timetables.teacher-sessions', $base + ['class_id' => $class->id, 'swap_teacher' => $old->id]))
            ->assertOk()->assertSee('name="period_id"', false);
        $this->assertCount(1, $preview->viewData('swapSlots'));
        $save = route('timetables.teacher-sessions.change-class', $action['subject']);
        $this->postJson($save, $base + ['operation' => 'replace', 'version' => $action['version'],
            'current_teacher' => $old->id, 'teacher_id' => $new->id])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['starts_at' => '17:30', 'teacher_id' => $new->id]);
        $stop = $base + ['operation' => 'unassign', 'current_teacher' => $new->id];
        $this->postJson($save, $stop + ['version' => $action['version']])->assertUnprocessable();
        $current = $this->get($url)->assertOk()->viewData('headerActions')->sole();
        $this->postJson($save, $stop + ['version' => $current['version']])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['starts_at' => '17:30', 'teacher_id' => null]);
        $this->assertDatabaseHas('schedules', ['starts_at' => '18:30', 'teacher_id' => $old->id]);
        $this->get($url)->assertOk()->assertSee('Find teacher')->assertSee('data-stop-confirm', false)
            ->assertDontSee('data-confirm="Stop teaching', false);
        $other = SchoolClass::create(['name' => 'Grade 2', 'section' => 'B', 'program' => 'English', 'session' => 'Evening']);
        DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $other->id,
            'teacher_id' => $old->id, 'day' => 'Monday', 'room' => 'E02', 'starts_at' => '17:30', 'ends_at' => '18:30']);
        $available = $this->get(route('timetables.teacher-sessions', $base + ['class_id' => $class->id, 'swap_teacher' => 0]))
            ->assertOk()->assertSee($new->name)->assertDontSee($old->name)->assertSee('Assign teacher');
        $assign = $base + ['operation' => 'replace', 'current_teacher' => 0,
            'version' => $available->viewData('classAssignments')->first()['version']];
        $this->postJson($save, $assign + ['teacher_id' => $old->id])->assertUnprocessable();
        $this->postJson($save, $assign + ['teacher_id' => $new->id])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['school_class_id' => $class->id, 'starts_at' => '17:30', 'teacher_id' => $new->id]);
        $this->get($url)->assertOk()->assertDontSee('Find teacher')->assertSee($new->name);
    }

    public function test_replacement_frees_the_old_teacher_across_both_evening_periods(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        foreach (['17:30' => '18:30', '18:30' => '19:30'] as $start => $end) {
            $period = \App\Models\EveningStudyPeriod::firstOrCreate(['program' => 'English',
                'starts_at' => $start, 'ends_at' => $end], ['label' => $start]);
            $first ??= $period->id;
        }
        $old = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $new = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'Khmer',
            'teacher_session_programs' => ['evening_1' => ['program' => 'English', 'period' => $first]]]);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'program' => 'English', 'session' => 'Evening']);
        $base = ['whole_class' => 1, 'academic_year' => '2026-2027', 'class_days' => 'weekday'];
        foreach (['Reading', 'Grammar'] as $i => $name) {
            $subject = Subject::create(['name' => $name, 'code' => $name, 'school_class_id' => $class->id]);
            DB::table('schedules')->insert(['academic_year' => $base['academic_year'], 'school_class_id' => $class->id,
                'teacher_id' => $old->id, 'subject_id' => $subject->id, 'day' => 'Monday', 'entry_type' => 'academic',
                'room' => 'E01', 'starts_at' => (17 + $i).':30', 'ends_at' => (18 + $i).':30']);
        }
        foreach ([1 => '17:30', 2 => '18:30'] as $number => $start) {
            $records = $this->get(route('timetables.class-records', ['academic_year' => $base['academic_year'],
                'class' => $class->id, 'program' => 'English', 'session' => 'Evening '.$number]))
                ->assertOk()->assertSeeInOrder(['value="Morning"', 'value="Afternoon"', 'value="Evening 1"', 'value="Evening 2"'], false)
                ->assertDontSee('value="Evening"', false);
            $this->assertSame($start, substr($records->viewData('records')->collapse()->sole()->starts_at, 0, 5));
            foreach (['students', 'teachers', 'classrooms'] as $view) {
                $this->get(route('timetables.index', ['view' => $view, 'academic_year' => $base['academic_year'],
                    'program' => 'English', 'session' => 'Evening '.$number]))
                    ->assertOk()->assertSee('Evening 1')->assertSee('Evening 2');
            }
        }
        $page = $this->get(route('timetables.teacher-sessions', $base + ['class_id' => $class->id,
            'swap_teacher' => $old->id]))->assertOk()->assertSee('Replace teacher for all subjects');
        $group = $page->viewData('classAssignments')->first();
        $this->postJson(route('timetables.teacher-sessions.change-class', $subject), $base + [
            'operation' => 'replace', 'current_teacher' => $old->id, 'teacher_id' => $new->id,
            'version' => $group['version']])->assertNoContent();
        $this->assertDatabaseMissing('schedules', ['teacher_id' => $old->id]);
        $this->assertSame(2, DB::table('schedules')->where('teacher_id', $new->id)->count());
        $this->assertCount(1, $new->refresh()->teacher_session_programs);
    }

    public function test_weekend_sessions_and_subjects_are_independent(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $weekday = ['Morning' => ['program' => 'Khmer', 'period' => null]];
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'teacher_session_programs' => $weekday]);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'English', 'session' => 'Morning']);
        $subject = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id]);
        $url = route('timetables.teacher-sessions.store', $teacher);
        $data = ['class_days' => 'weekend', 'slot' => 'Morning', 'program' => 'English'];
        $this->postJson($url, $data + ['session_subject' => 'Invalid'])->assertJsonValidationErrors('session_subject');
        Subject::create(['name' => 'Writing', 'code' => 'WRITE', 'school_class_id' => $class->id]);
        $this->postJson($url, $data)->assertNoContent();
        $this->assertArrayNotHasKey('subject', $teacher->fresh()->weekend_teaching['sessions']['Morning']);
        $this->get(route('timetables.teacher-sessions', ['academic_year' => '2026-2027', 'class_days' => 'weekend']))
            ->assertOk()->assertSee('Weekend')->assertSee('All subjects')->assertSee('Reading, Writing')
            ->assertDontSee('name="session_subject"', false)
            ->assertSee('Saturday')->assertDontSee('Monday');
        $lesson = new \App\Models\Schedule(['school_class_id' => $class->id, 'subject_id' => $subject->id,
            'day' => 'Saturday', 'starts_at' => '08:00', 'ends_at' => '09:00', 'entry_type' => 'academic']);
        app(\App\Services\LessonManagementService::class)->checkUnassignedTeacher($lesson, $teacher->fresh(), '2026-2027');
        $this->postJson($url, $data + ['operation' => 'stop-session'])->assertNoContent();
        $this->assertNull($teacher->fresh()->weekend_teaching);
        $this->assertSame($weekday, $teacher->fresh()->teacher_session_programs);
    }

    public function test_non_khmer_primary_includes_all_program_subjects_on_both_tabs(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'English', 'session' => 'Morning']);
        foreach (['Grammar', 'Listening'] as $name) {
            Subject::create(['name' => $name, 'code' => $name, 'school_class_id' => $class->id]);
        }
        foreach (['weekday', 'weekend'] as $days) {
            $this->postJson(route('timetables.teacher-sessions.store', $teacher), [
                'class_days' => $days, 'operation' => 'change-primary', 'program' => 'English',
            ])->assertNoContent();
            $this->get(route('timetables.teacher-sessions', ['academic_year' => '2026-2027', 'class_days' => $days]))
                ->assertOk()->assertSee('Grammar, Listening')
                ->assertSee($days === 'weekend' ? 'Editing weekend sessions (Saturday and Sunday)' : 'Editing weekday sessions (Monday to Friday)')
                ->assertSee('data-teacher-days="'.$days.'" aria-pressed="true"', false);
            $subjects = app(\App\Services\TeacherManagementService::class)->timetableSubjects(
                $teacher->fresh(), $days === 'weekend', ['English' => ['Grammar', 'Listening'], 'Khmer' => ['Physics']]
            );
            $this->assertEqualsCanonicalizing(['Grammar', 'Listening'], $subjects->all());
        }
    }

    public function test_language_teacher_swap_is_atomic_and_undoes_all_subjects(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $teacher = User::factory()->create(['role' => 'teacher', 'name' => 'Lead Teacher Smith', 'status' => 'active', 'program' => 'English']);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'program' => 'English', 'session' => 'Morning']);
        foreach (['Saturday' => 'Reading', 'Sunday' => 'Writing'] as $day => $name) {
            $subject = Subject::create(['name' => $name, 'code' => $name, 'school_class_id' => $class->id]);
            DB::table('schedules')->insert(['academic_year' => '2026-2027', 'school_class_id' => $class->id,
                'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'day' => $day, 'entry_type' => 'academic',
                'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => '7B']);
        }
        $weekday = User::factory()->create(['role' => 'teacher', 'name' => 'Weekday Teacher Jones', 'program' => 'English']);
        foreach (Subject::where('school_class_id', $class->id)->get() as $index => $item) {
            DB::table('schedules')->insert(['academic_year' => '2026-2027', 'school_class_id' => $class->id,
                'subject_id' => $item->id, 'teacher_id' => $weekday->id, 'day' => $index ? 'Tuesday' : 'Monday',
                'entry_type' => 'academic', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'E01']);
        }
        $default = $this->get(route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $class->id]))
            ->assertOk()->assertSee('data-swap-days="weekday"', false)->assertDontSee('All days')
            ->assertSee('E01')->assertDontSee('7B')->assertDontSee($teacher->name)->assertDontSee('class-record-Saturday');
        $this->assertSame(1, substr_count($default->getContent(), $weekday->name));
        $page = $this->get(route('timetables.class-records', ['academic_year' => '2026-2027',
            'class' => $class->id, 'class_days' => 'weekend']))->assertOk()
            ->assertSee('data-swap-days="weekend"', false)->assertDontSee($weekday->name)->assertDontSee('class-record-Monday')
            ->assertSee('data-swap-class')->assertSee('Reading')->assertSee('Writing')->assertSee('7B');
        $this->assertSame(1, substr_count($page->getContent(), $teacher->name));
        $this->assertSame(1, substr_count($page->getContent(), 'class="weekly-teacher"'));
        $new = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English',
            'weekend_teaching' => ['program' => 'English', 'sessions' => ['Morning' => ['program' => 'English']]]]);
        $params = ['academic_year' => '2026-2027', 'class_days' => 'weekend', 'whole_class' => 1];
        $list = $this->get(route('timetables.teacher-sessions', $params + ['class_id' => $class->id,
            'swap_teacher' => $teacher->id]))->assertOk()->assertSee('Replace teacher for all subjects')->assertSee($new->name)
            ->assertDontSee($weekday->name);
        $payload = $params + ['current_teacher' => $teacher->id, 'operation' => 'replace', 'teacher_id' => $new->id,
            'version' => $list->viewData('classAssignments')->first()['version']];
        $url = route('timetables.teacher-sessions.change-class', $subject);
        $other = SchoolClass::create(['name' => 'Grade 1', 'section' => 'B', 'program' => 'English', 'session' => 'Morning']);
        $busy = DB::table('schedules')->insertGetId(['academic_year' => '2026-2027', 'school_class_id' => $other->id,
            'teacher_id' => $new->id, 'day' => 'Sunday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => '7C']);
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->assertSame(2, DB::table('schedules')->where('teacher_id', $teacher->id)->count());
        DB::table('schedules')->where('id', $busy)->delete();
        $this->postJson($url, $payload)->assertNoContent();
        $this->assertSame(2, DB::table('schedules')->where('teacher_id', $new->id)->count());
        $this->assertSame(2, DB::table('schedules')->where('teacher_id', $weekday->id)->count());
        $this->assertSame(0, Subject::where('teacher_id', $new->id)->count());
        app(\App\Services\ScheduleSubjectHours::class)->restoreFollow('2026-2027', $class);
        $this->assertSame(2, DB::table('schedules')->where('teacher_id', $teacher->id)->count());
        $this->assertSame(0, Subject::where('teacher_id', $new->id)->count());
    }

    public function test_weekend_morning_swap_only_shows_weekend_commitments(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        [$current, $candidate] = User::factory()->count(2)->create([
            'role' => 'teacher', 'status' => 'active', 'program' => 'English',
        ])->all();
        $year = '2026-2027';
        foreach (['Morning', 'Afternoon', 'Evening'] as $i => $session) {
            $class = SchoolClass::create(['name' => 'Grade 1', 'section' => chr(65 + $i),
                'program' => $i === 2 ? 'Japan' : 'English', 'session' => $session]);
            if (!$i) $target = $class;
            $subject = Subject::create(['name' => 'Reading', 'code' => 'READ'.$i, 'school_class_id' => $class->id]);
            $times = match ($session) {
                'Morning' => [['Saturday', '07:00', '08:00']],
                'Afternoon' => [['Monday', '15:00', '16:00'], ['Monday', '16:00', '17:00']],
                'Evening' => [['Sunday', '18:30', '19:30']],
            };
            foreach ($times as [$day, $start, $end]) {
                DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $class->id,
                    'subject_id' => $subject->id, 'teacher_id' => $i ? $candidate->id : $current->id,
                    'day' => $day, 'entry_type' => 'academic', 'starts_at' => $start, 'ends_at' => $end, 'room' => 'R'.$i]);
            }
        }
        $page = $this->get(route('timetables.teacher-sessions', ['academic_year' => $year, 'class_days' => 'weekend',
            'whole_class' => 1, 'class_id' => $target->id, 'swap_teacher' => $current->id]))->assertOk()
            ->assertSee($candidate->name)->assertSee('Replace teacher for all subjects')
            ->assertSeeInOrder(['07:00–08:00', '18:30–19:30'])
            ->assertSee('Saturday')->assertSee('Sunday')->assertDontSee('Monday')->assertDontSee('15:00–16:00');
        $this->assertSame(1, substr_count($page->getContent(), 'title="Scheduled"'));
        $this->assertSame(1, substr_count($page->getContent(), 'timetable-slot-pending'));
    }

    public function test_two_busy_teachers_can_exchange_only_same_program_classes_and_undo_together(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        foreach ([1 => 'English', 2 => 'English', 3 => 'Chinese'] as $grade => $program) {
            $staff[$grade] = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => $program,
                'teacher_session_programs' => ['Morning' => ['program' => $program, 'period' => null]]]);
            $classes[$grade] = SchoolClass::create(['name' => 'Grade '.$grade, 'program' => $program,
                'section' => 'A', 'session' => 'Morning']);
            foreach (['Monday' => 'Reading', 'Tuesday' => 'Grammar'] as $day => $name) {
                $subject = Subject::create(['name' => $name, 'code' => $grade.$name, 'school_class_id' => $classes[$grade]->id]);
                DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $classes[$grade]->id,
                    'teacher_id' => $staff[$grade]->id, 'subject_id' => $subject->id, 'day' => $day,
                    'entry_type' => 'academic', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'R'.$grade]);
            }
        }
        $base = ['whole_class' => 1, 'academic_year' => $year, 'class_days' => 'weekday'];
        $page = $this->get(route('timetables.teacher-sessions', $base + ['class_id' => $classes[1]->id,
            'swap_teacher' => $staff[1]->id]))->assertOk()->assertSee('Exchange teacher')->assertSee('Grade 2')->assertDontSee('data-confirm');
        $options = $page->viewData('exchangeOptions');
        $this->assertFalse($options->has($staff[3]->id));
        $group = $page->viewData('classAssignments')->first();
        $url = route('timetables.teacher-sessions.change-class', $group['slots']->first()->subject_id);
        $data = $base + ['operation' => 'exchange', 'current_teacher' => $staff[1]->id, 'teacher_id' => $staff[2]->id,
            'version' => $group['version'], 'exchange_class' => $classes[2]->id,
            'exchange_version' => $options->get($staff[2]->id)->sole()['version']];
        $this->postJson($url, ['exchange_class' => $classes[3]->id, 'teacher_id' => $staff[3]->id] + $data)
            ->assertUnprocessable()->assertJsonPath('message', 'Choose a different class in the same program.');
        $this->postJson($url, ['exchange_version' => str_repeat('0', 64)] + $data)->assertUnprocessable();
        $busy = DB::table('schedules')->insertGetId(['academic_year' => $year, 'school_class_id' => $classes[3]->id,
            'teacher_id' => $staff[2]->id, 'day' => 'Tuesday', 'starts_at' => '07:30', 'ends_at' => '08:30', 'room' => 'R4']);
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertDatabaseCount('schedule_follow_changes', 0);
        DB::table('schedules')->where('id', $busy)->delete();
        $check = function ($grade, $person) use ($classes, $staff) {
            $this->assertSame(2, DB::table('schedules')->where('school_class_id', $classes[$grade]->id)
                ->where('teacher_id', $staff[$person]->id)->count());
        };
        $check(1, 1);
        $check(2, 2);
        $this->postJson($url, $data)->assertNoContent();
        $check(1, 2);
        $check(2, 1);
        $check(3, 3);
        app(\App\Services\ScheduleSubjectHours::class)->restoreFollow($year, $classes[1]);
        $check(1, 1);
        $check(2, 2);
    }

    public static function stopChoices(): array
    {
        return [['Morning'], ['Afternoon'], ['Both']];
    }

    public function test_subject_stop_preserves_the_other_week_and_rejects_a_stale_selection(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'Khmer']);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'session' => 'Morning', 'program' => 'Khmer']);
        $subject = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id]);
        foreach (['Monday', 'Saturday'] as $day) {
            DB::table('schedules')->insert(['academic_year' => '2026-2027', 'school_class_id' => $class->id,
                'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'day' => $day, 'entry_type' => 'academic',
                'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => '1A']);
        }
        $page = $this->get(route('timetables.class-records', ['academic_year' => '2026-2027',
            'class' => $class->id, 'class_days' => 'weekend']))->assertOk()->assertSee('data-stop-scope', false);
        $version = $page->viewData('teacherSessions')->get($teacher->id)->get('Reading')->get($subject->id)['version'];
        $url = route('timetables.teacher-sessions.change-class', $subject);
        $payload = ['academic_year' => '2026-2027', 'current_teacher' => $teacher->id, 'operation' => 'stop_sessions',
            'versions' => [$subject->id => $version]];
        $this->postJson($url, $payload + ['class_days' => 'weekday'])->assertUnprocessable();
        $this->postJson($url, $payload + ['class_days' => 'weekend'])->assertNoContent();
        $this->assertSame($teacher->id, $subject->schedules()->where('day', 'Monday')->sole()->teacher_id);
        $this->assertNull($subject->schedules()->where('day', 'Saturday')->sole()->teacher_id);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stopChoices')]
    public function test_weekly_teacher_can_stop_either_or_both_sessions_only_in_the_same_cohort(string $choice): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $group = ClassGroup::create(['name' => 'Grade 8', 'grade' => 8, 'program' => 'Khmer', 'status' => 'active']);
        $year = '2026-2027';
        foreach (['Morning', 'Afternoon', 'Other'] as $key) {
            $morning = $key === 'Morning';
            $class = SchoolClass::create(['name' => 'Grade 8', 'section' => $key === 'Other' ? 'B' : 'A',
                'class_group_id' => $key === 'Other' ? null : $group->id, 'program' => 'Khmer', 'session' => $morning ? 'Morning' : 'Afternoon']);
            $subject = Subject::create(['name' => 'Physics', 'code' => 'PHY-'.$key, 'school_class_id' => $class->id]);
            $subjects[$key] = $subject;
            DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $class->id, 'subject_id' => $subject->id,
                'teacher_id' => $teacher->id, 'day' => $key === 'Other' ? 'Monday' : 'Tuesday', 'entry_type' => 'academic',
                'starts_at' => $morning ? '07:00' : '13:00', 'ends_at' => $morning ? '08:00' : '14:00', 'room' => '8A']);
        }
        $records = route('timetables.class-records', ['academic_year' => $year, 'class' => $subjects['Morning']->school_class_id]);
        $groups = $this->get($records)->assertOk()->assertSee('class="weekly-teacher"', false)
            ->viewData('teacherSessions')->get($teacher->id)->get('Physics');
        $this->assertCount(2, $groups);
        $url = route('timetables.teacher-sessions.change-class', $subjects['Morning']);
        $payload = ['academic_year' => $year, 'current_teacher' => $teacher->id, 'operation' => 'stop_sessions'];
        $versions = $groups->map(fn ($entry) => $entry['version'])->all();
        $invalid = $versions;
        $invalid[$subjects['Afternoon']->id] = str_repeat('x', 64);
        $this->postJson($url, $payload + ['versions' => $invalid])->assertUnprocessable();
        $this->assertSame($teacher->id, $subjects['Morning']->schedules()->sole()->teacher_id);
        $this->postJson($url, $payload + ['versions' => [$subjects['Other']->id => reset($versions)]])->assertUnprocessable();
        $selected = $choice === 'Both' ? $versions : [$subjects[$choice]->id => $versions[$subjects[$choice]->id]];
        $this->postJson($url, $payload + ['versions' => $selected])->assertNoContent();
        $this->assertSame($choice === 'Afternoon' ? $teacher->id : null, $subjects['Morning']->schedules()->sole()->teacher_id);
        $this->assertSame($choice === 'Morning' ? $teacher->id : null, $subjects['Afternoon']->schedules()->sole()->teacher_id);
        $this->assertSame($teacher->id, $subjects['Other']->schedules()->sole()->teacher_id);
    }

    public function test_class_teacher_changes_cover_both_periods_and_preserve_other_classes(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        [$old, $new] = User::factory()->count(2)->create([
            'role' => 'teacher', 'status' => 'active', 'program' => 'Khmer',
            'teacher_session_programs' => ['Morning' => ['program' => 'Khmer', 'period' => null]],
        ])->all();
        foreach ([$old, $new] as $teacher) {
            DB::table('teacher_qualifications')->insert(['teacher_id' => $teacher->id, 'subject_name' => 'Physics', 'slot' => 1]);
        }
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $other = SchoolClass::create(['name' => 'Grade 8', 'section' => 'B', 'program' => 'Khmer', 'session' => 'Morning']);
        $subject = Subject::create(['name' => 'Physics', 'code' => 'PHY', 'school_class_id' => $class->id]);
        DB::table('subjects')->where('id', $subject->id)->update(['teacher_id' => $old->id]);
        $year = '2026-2027';
        $base = ['academic_year' => $year, 'starts_at' => '07:00', 'ends_at' => '08:00', 'entry_type' => 'academic'];
        foreach (['Tuesday', 'Wednesday'] as $day) {
            DB::table('schedules')->insert($base + ['school_class_id' => $class->id, 'subject_id' => $subject->id,
                'day' => $day, 'teacher_id' => $old->id, 'room' => '8A']);
        }
        $busy = DB::table('schedules')->insertGetId($base + ['school_class_id' => $other->id, 'day' => 'Wednesday', 'teacher_id' => $new->id, 'room' => '8B']);
        $url = route('timetables.teacher-sessions.change-class', $subject);
        $list = route('timetables.teacher-sessions', ['academic_year' => $year, 'subject' => 'Physics', 'class_id' => $class->id]);
        $this->actingAs($old)->postJson($url)->assertForbidden();
        $response = $this->actingAs($admin)->get($list)->assertOk()->assertSee(['Unassign', 'Swap teacher', 'Tuesday', 'Wednesday'])->assertDontSee('data-confirm');
        $swapList = $list.'&swap_teacher='.$old->id.'&swap_subject='.$subject->id;
        $preview = $this->get($swapList)->assertOk()->assertSee('Teacher is busy during this lesson.')->assertDontSee('Swap teacher');
        $this->assertSame(1, substr_count($preview->getContent(), 'timetable-slot-pending'));
        $swap = ['academic_year' => $year, 'version' => $response->viewData('classAssignments')->sole()['version'],
            'current_teacher' => $old->id, 'teacher_id' => $new->id, 'operation' => 'replace'];
        $this->postJson($url, $swap)->assertUnprocessable();
        $this->assertSame(2, $subject->schedules()->where('teacher_id', $old->id)->count());
        DB::table('schedules')->where('id', $busy)->update(['day' => 'Monday']);
        $preview = $this->get($swapList)->assertOk()->assertSee('Swap teacher');
        $this->assertSame(2, substr_count($preview->getContent(), 'timetable-slot-pending'));
        $this->postJson($url, $swap)->assertNoContent();
        $this->assertSame(2, $subject->schedules()->where('teacher_id', $new->id)->count());
        $this->postJson($url, $swap)->assertUnprocessable();
        $this->postJson($url, [
            'academic_year' => $year, 'current_teacher' => $new->id, 'operation' => 'unassign',
            'version' => $this->get($list)->viewData('classAssignments')->sole()['version'],
        ])->assertNoContent();
        $this->assertSame(2, $subject->schedules()->whereNull('teacher_id')->count());
        $this->assertNull($subject->refresh()->teacher_id);
        $this->assertDatabaseHas('schedules', ['id' => $busy, 'teacher_id' => $new->id]);
        $this->get($list)->assertOk()->assertSee('Assign all open lessons');
        $this->postJson(route('timetables.schedule-settings.restore-follow'), ['academic_year' => $year, 'class' => $class->id])->assertNoContent();
        $this->assertSame(2, $subject->schedules()->where('teacher_id', $new->id)->count());
        $this->assertSame($new->id, $subject->refresh()->teacher_id);
    }

    public function test_subject_filter_lists_only_active_teachers_qualified_for_that_subject(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $qualified = User::factory()->create(['name' => 'Chemistry Teacher', 'role' => 'teacher', 'status' => 'active']);
        $other = User::factory()->create(['name' => 'Physics Teacher', 'role' => 'teacher', 'status' => 'active']);
        $inactive = User::factory()->create(['name' => 'Inactive Teacher', 'role' => 'teacher', 'status' => 'inactive']);

        DB::table('teacher_qualifications')->insert([
            ['teacher_id' => $qualified->id, 'subject_name' => 'Chemistry', 'slot' => 1],
            ['teacher_id' => $other->id, 'subject_name' => 'Physics', 'slot' => 1],
            ['teacher_id' => $inactive->id, 'subject_name' => 'Chemistry', 'slot' => 1],
        ]);

        $this->actingAs($admin)->get(route('timetables.teacher-sessions', [
            'academic_year' => '2026-2027', 'subject' => 'Chemistry',
        ]))->assertOk()->assertSee($qualified->name)->assertDontSee($other->name)->assertDontSee($inactive->name);
    }

    public function test_editor_orders_sessions_chronologically_regardless_of_saved_order(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        User::factory()->create([
            'role' => 'teacher', 'status' => 'active', 'program' => 'English',
            'teacher_session_programs' => array_fill_keys(
                ['evening_2', 'evening_1', 'Morning', 'Afternoon'],
                ['program' => 'English', 'period' => null]
            ),
        ]);

        $this->actingAs($admin)->get(route('timetables.teacher-sessions', ['academic_year' => '2026-2027']))
            ->assertOk()->assertSeeInOrder([
                'data-teacher-editor="Morning"', 'data-teacher-editor="Afternoon"',
                'data-teacher-editor="evening_1"', 'data-teacher-editor="evening_2"',
            ], false);
    }

    public function test_editor_lists_scheduled_sessions_and_adds_a_valid_assignment(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $existing = ['program' => 'English', 'period' => null, 'attendance_starts_on' => '2026-09-01'];
        $teacher = User::factory()->create([
            'name' => 'Session Test Teacher',
            'role' => 'teacher', 'status' => 'active', 'program' => 'English',
            'teacher_session_programs' => ['Morning' => $existing],
        ]);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon']);
        DB::table('schedules')->insert([
            'school_class_id' => $class->id, 'teacher_id' => $teacher->id,
            'academic_year' => '2026-2027', 'day' => 'Monday', 'starts_at' => '13:00', 'ends_at' => '14:00', 'room' => '8A',
        ]);

        $list = route('timetables.teacher-sessions', ['academic_year' => '2026-2027']);
        $save = route('timetables.teacher-sessions.store', $teacher);
        $this->actingAs($teacher)->get($list)->assertForbidden();
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Khmer'])->assertForbidden();
        $this->actingAs($admin)->get($list)->assertOk()
            ->assertSee($teacher->name)->assertSee('Morning · English')->assertSee('Afternoon · Khmer')
            ->assertSee('10:00–11:00')->assertSee('teacher-session-slot-open')
            ->assertSee('13:00–14:00')->assertSee('teacher-session-slot-busy')
            ->assertDontSee('Evening schedule for '.$teacher->name);
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Chinese'])
            ->assertUnprocessable()->assertJsonValidationErrors('teacher_session_programs');
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Khmer'])->assertNoContent();
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'English'])
            ->assertUnprocessable()->assertJsonValidationErrors('slot');

        $afternoon = $this->get(route('timetables.teacher-sessions', [
            'academic_year' => '2026-2027', 'class_session' => 'Afternoon',
        ]))->assertOk()->getContent();
        $openSession = '/<details class="teacher-session-hours"[^>]*\bopen\b[^>]*>\s*<summary[^>]*>';
        $this->assertMatchesRegularExpression($openSession.'Afternoon/', $afternoon);
        $this->assertDoesNotMatchRegularExpression($openSession.'Morning/', $afternoon);

        $assignments = $teacher->fresh()->teacher_session_programs;
        $this->assertSame($existing, $assignments['Morning']);
        $this->assertSame('Khmer', $assignments['Afternoon']['program']);
    }

    public function test_assigning_an_unassigned_lesson_rechecks_conflicts_and_marks_the_time_scheduled(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teachers = User::factory()->count(2)->create([
            'role' => 'teacher', 'status' => 'active', 'program' => 'Khmer',
            'teacher_session_programs' => ['Morning' => ['program' => 'Khmer', 'period' => null]],
        ]);
        [$free, $busy] = $teachers->all();
        foreach ($teachers as $teacher) {
            DB::table('teacher_qualifications')->insert([
                'teacher_id' => $teacher->id, 'subject_name' => 'Chemistry', 'slot' => 1,
            ]);
        }
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $otherClass = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $subject = Subject::create(['name' => 'Chemistry', 'code' => 'CHEM', 'school_class_id' => $class->id]);
        $year = '2026-2027';
        $slot = ['academic_year' => $year, 'day' => 'Thursday', 'starts_at' => '07:00', 'ends_at' => '08:00'];
        $lessonId = DB::table('schedules')->insertGetId($slot + [
            'school_class_id' => $class->id, 'subject_id' => $subject->id, 'room' => '7A',
        ]);
        $list = route('timetables.teacher-sessions', ['academic_year' => $year, 'subject' => 'Chemistry', 'lesson' => $lessonId]);
        $assign = route('timetables.teacher-sessions.assign-lesson', $lessonId);
        $response = $this->actingAs($admin)->get($list)->assertOk()->assertSee('Assign to this lesson')
            ->assertSee('timetable-slot-pending');
        $payload = ['academic_year' => $year, 'version' => $response->viewData('assignmentVersion')];

        DB::table('schedules')->insert($slot + ['school_class_id' => $otherClass->id, 'teacher_id' => $busy->id, 'room' => '8A']);
        $this->postJson($assign, $payload + ['teacher_id' => $busy->id])
            ->assertUnprocessable()->assertJsonValidationErrors('teacher');
        $this->get($list)->assertSee('Teacher is busy during this lesson.');
        $this->postJson($assign, $payload + ['teacher_id' => $free->id])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => $free->id]);
        $this->postJson($assign, $payload + ['teacher_id' => $busy->id])->assertUnprocessable();
        $assigned = $this->get($list)->assertSee('Assigned to this lesson')->assertDontSee('Assign to this lesson');
        $document = new \DOMDocument;
        @$document->loadHTML($assigned->getContent());
        $xpath = new \DOMXPath($document);
        $thursdaySlot = $xpath->query("//li[@data-edit-teacher='{$free->id}']//details[@open]//tbody/tr[1]/td[4]/span")->item(0);
        $this->assertStringContainsString('teacher-session-slot-busy', $thursdaySlot?->getAttribute('class') ?? '');
        $this->assertStringContainsString('timetable-slot-match', $thursdaySlot?->getAttribute('class') ?? '');
        $this->assertStringNotContainsString('timetable-slot-pending', $thursdaySlot->getAttribute('class'));
        $wednesdaySlot = $xpath->query("//li[@data-edit-teacher='{$free->id}']//details[@open]//tbody/tr[1]/td[3]/span")->item(0);
        $this->assertStringNotContainsString('timetable-slot-match', $wednesdaySlot->getAttribute('class'));

        $records = route('timetables.class-records', ['academic_year' => $year, 'class' => $class->id]);
        $firstStep = $this->get($records)->assertOk()->viewData('undoStep');
        $secondId = DB::table('schedules')->insertGetId(array_replace($slot, ['day' => 'Friday']) + [
            'school_class_id' => $class->id, 'subject_id' => $subject->id, 'room' => '7A',
        ]);
        $secondList = route('timetables.teacher-sessions', ['academic_year' => $year, 'subject' => 'Chemistry', 'lesson' => $secondId]);
        $secondVersion = $this->get($secondList)->assertOk()->viewData('assignmentVersion');
        $this->postJson(route('timetables.teacher-sessions.assign-lesson', $secondId), [
            'academic_year' => $year, 'version' => $secondVersion, 'teacher_id' => $free->id,
        ])->assertNoContent();
        $secondStep = $this->get($records)->assertOk()->viewData('undoStep');
        $undo = route('timetables.schedule-settings.restore-follow');
        $scope = ['academic_year' => $year, 'class' => $class->id];
        $this->postJson($undo, $scope + ['step' => $firstStep])->assertUnprocessable();
        $this->postJson($undo, $scope + ['step' => $secondStep])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $secondId, 'teacher_id' => null, 'teacher_attendance_starts_on' => null]);
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => $free->id]);
        $this->postJson($undo, $scope + ['step' => $firstStep])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => null]);
        $this->get($records)->assertOk()->assertViewHas('undoStep', null);

        DB::table('teacher_profiles')->updateOrInsert(['teacher_id' => $free->id], ['weekly_minutes' => 60]);
        $currentVersion = $this->get($list)->assertOk()->viewData('assignmentVersion');
        $this->postJson($assign, ['academic_year' => $year, 'version' => $currentVersion, 'teacher_id' => $busy->id])
            ->assertUnprocessable()->assertJsonPath('errors.teacher.0', 'Teacher is busy during this lesson.');
        $this->postJson($assign, ['academic_year' => $year, 'version' => $currentVersion, 'teacher_id' => $free->id])
            ->assertNoContent();
        $atLimitVersion = $this->get($secondList)->assertOk()->assertSee('Assign to this lesson')
            ->viewData('assignmentVersion');
        $assignSecond = route('timetables.teacher-sessions.assign-lesson', $secondId);
        $this->postJson($assignSecond, ['academic_year' => $year, 'version' => $atLimitVersion, 'teacher_id' => $free->id])
            ->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $secondId, 'teacher_id' => $free->id]);
    }

    public function test_new_session_stays_empty_until_a_lesson_is_assigned_to_the_teacher(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $other = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'Khmer']);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon', 'teacher_id' => $teacher->id]);
        $subject = Subject::create(['name' => 'Khmer Literature', 'code' => 'KHM-L', 'school_class_id' => $class->id]);
        $room = Classroom::create(['name' => 'Room 8A', 'room_number' => '8A', 'capacity' => 30]);
        $lessonId = DB::table('schedules')->insertGetId([
            'school_class_id' => $class->id, 'teacher_id' => $other->id, 'subject_id' => $subject->id,
            'academic_year' => '2026-2027', 'day' => 'Monday', 'starts_at' => '13:00', 'ends_at' => '14:00',
            'room' => $room->room_number, 'classroom_id' => $room->id,
        ]);

        $this->actingAs($admin)->postJson(route('timetables.teacher-sessions.store', $teacher), [
            'slot' => 'Afternoon', 'program' => 'Khmer',
        ])->assertNoContent();
        $url = route('timetables.index', [
            'view' => 'teachers', 'program' => 'Khmer', 'session' => 'Afternoon',
            'teacher' => $teacher->id, 'academic_year' => '2026-2027',
        ]);
        $lessonMarker = 'data-lesson-id="'.$lessonId.'"';
        $this->get($url)->assertOk()->assertViewHas('selected', $teacher->id)
            ->assertSee('No schedule yet')->assertDontSee($lessonMarker, false);

        DB::table('schedules')->where('id', $lessonId)->update(['teacher_id' => $teacher->id]);

        $this->get($url)->assertOk()->assertDontSee('No schedule yet')
            ->assertSee($lessonMarker, false)->assertSee('8A');
    }

    public function test_editor_can_change_and_stop_primary_and_session_programs(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $this->actingAs($admin);
        $save = route('timetables.teacher-sessions.store', $teacher);

        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        foreach (['Mathematics', 'Chemistry'] as $subject) {
            Subject::create(['name' => $subject, 'code' => $subject, 'school_class_id' => $class->id]);
        }
        $changePrimary = ['operation' => 'change-primary', 'program' => 'Khmer', 'previous_program' => 'English'];
        $this->postJson($save, $changePrimary)->assertUnprocessable()->assertJsonValidationErrors('subjects');
        $this->postJson($save, $changePrimary + ['subjects' => ['Mathematics', 'Mathematics']])
            ->assertUnprocessable()->assertJsonValidationErrors('subjects.1');
        $this->postJson($save, $changePrimary + ['subjects' => ['Mathematics', 'Outside the catalog']])
            ->assertUnprocessable()->assertJsonValidationErrors('subjects.1');
        $this->assertSame('English', $teacher->fresh()->program);
        $this->postJson($save, $changePrimary + ['subjects' => ['Mathematics', 'Chemistry']])->assertNoContent();
        $this->assertSame(['Mathematics', 'Chemistry'], app(\App\Services\TeacherManagementService::class)->primaryQualifications($teacher)->all());
        $this->postJson($save, ['slot' => 'Morning', 'program' => 'English'])->assertNoContent();
        $this->get(route('timetables.teacher-sessions', ['academic_year' => '2026-2027']))->assertOk()
            ->assertSee('Change primary program')->assertSee('Add program to a session')
            ->assertSee('data-khmer-program-subjects', false)->assertSee('value="Chemistry" selected', false)
            ->assertSee('data-teacher-qualifications>Mathematics · Chemistry', false)
            ->assertSee('value="stop-session"', false)->assertSee('value="stop-primary"', false);

        $this->postJson($save, ['operation' => 'change-session', 'slot' => 'Morning', 'program' => 'Khmer', 'previous_program' => 'English'])
            ->assertNoContent();
        $this->postJson($save, ['operation' => 'stop-session', 'slot' => 'Morning', 'previous_program' => 'English'])
            ->assertUnprocessable()->assertJsonValidationErrors('program');
        $this->assertSame('Khmer', $teacher->fresh()->teacher_session_programs['Morning']['program']);
        $this->postJson($save, ['operation' => 'stop-session', 'slot' => 'Morning', 'previous_program' => 'Khmer'])->assertNoContent();
        $this->postJson($save, ['operation' => 'stop-primary', 'previous_program' => 'Khmer'])->assertNoContent();
        $this->assertNull($teacher->fresh()->program);
        $this->assertNull($teacher->fresh()->teacher_session_programs);
    }

    public function test_editor_preserves_lessons_when_removing_their_program_would_leave_them_unassigned(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'English', 'session' => 'Afternoon']);
        $lessonId = DB::table('schedules')->insertGetId([
            'school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'day' => 'Monday', 'room' => '8A',
            'academic_year' => '2026-2027', 'starts_at' => '13:00', 'ends_at' => '14:00',
        ]);

        $this->actingAs($admin)->postJson(route('timetables.teacher-sessions.store', $teacher), [
            'operation' => 'stop-primary', 'previous_program' => 'English',
        ])->assertUnprocessable()->assertJsonValidationErrors('program');
        $this->assertSame('English', $teacher->fresh()->program);
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => $teacher->id, 'cancelled_at' => null]);
    }

    public function test_editor_checks_the_class_groups_program_for_existing_room_bookings(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $group = ClassGroup::create(['name' => 'Grade 8', 'grade' => '8', 'program' => 'English']);
        $session = $group->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '08:00']);
        $room = Classroom::create(['name' => 'Room 8A', 'room_number' => '8A']);
        ClassroomBooking::create([
            'teacher_id' => $teacher->id, 'class_group_id' => $group->id, 'class_session_id' => $session->id,
            'classroom_id' => $room->id, 'day_of_week' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00',
        ]);

        $this->actingAs($admin)->postJson(route('timetables.teacher-sessions.store', $teacher), [
            'operation' => 'stop-primary', 'previous_program' => 'English',
        ])->assertUnprocessable()->assertJsonValidationErrors('program');
        $this->assertSame('English', $teacher->fresh()->program);
    }
}
