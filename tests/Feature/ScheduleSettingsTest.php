<?php

namespace Tests\Feature;

use App\Models\{ClassGroup, CurriculumProfile, SchoolClass, Subject, User};
use App\Support\KhmerLessonDuration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ScheduleSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_can_reserve_evening_hours_or_fill_a_single_vacancy_directly(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $year = '2026-2027';
        $group = ClassGroup::create(['name' => 'C01', 'grade' => 1, 'program' => 'Japan', 'class_days' => 'weekday', 'status' => 'active']);
        $group->sessions()->create(['session' => 'Evening', 'starts_at' => '17:30', 'ends_at' => '18:30']);
        $class = SchoolClass::create(['name' => 'C01', 'section' => '', 'class_group_id' => $group->id, 'program' => 'Japan', 'session' => 'Evening']);
        $other = SchoolClass::create(['name' => 'C02', 'section' => '', 'class_group_id' => $group->id, 'program' => 'Japan', 'session' => 'Evening']);
        $room = \App\Models\Classroom::create(['name' => 'Room A', 'room_number' => 'A']);
        foreach (['Grammar', 'Writing', 'Listening'] as $name) {
            Subject::create(['name' => $name, 'code' => $name, 'school_class_id' => $other->id, 'required_weekly_minutes' => 60]);
        }
        $old = Subject::create(['name' => 'Grammar', 'code' => 'OLD', 'school_class_id' => $class->id,
            'schedule_targets' => [$year => ['weekday' => 0]]]);
        foreach (['Monday', 'Wednesday', 'Friday'] as $day) {
            $ids[$day] = DB::table('schedules')->insertGetId(['school_class_id' => $class->id, 'classroom_id' => $room->id,
                'subject_id' => $old->id, 'entry_type' => 'academic', 'academic_year' => $year, 'day' => $day,
                'starts_at' => '17:30', 'ends_at' => '18:30', 'room' => 'A', 'cancelled_at' => now(), 'vacated_by_subject_stop' => true]);
        }
        $scope = ['academic_year' => $year, 'class_days' => 'weekday', 'class' => $class->id, 'program' => 'Japan'];
        $records = route('timetables.class-records', $scope);
        $this->get($records)->assertOk()->assertSee('data-evening-hours')->assertSee('data-catalog-slot="'.$ids['Monday'].'"', false);
        $url = route('timetables.class-records.catalog');
        $direct = $scope + ['name' => 'Grammar', 'slot' => $ids['Monday']];
        $this->putJson($url, ['program' => 'English'] + $direct)->assertJsonValidationErrors('name');
        $this->putJson($url, $direct)->assertNoContent();
        $this->assertSame(['Monday'], $old->schedules()->pluck('day')->all());
        $this->assertSame(60, $old->fresh()->scheduleTarget($year, 'weekday'));
        $this->putJson($url, $direct)->assertJsonValidationErrors('name');
        $this->putJson($url, $scope + ['name' => 'Writing', 'hours' => 3])->assertJsonValidationErrors('hours');
        $this->putJson($url, $scope + ['name' => 'Writing', 'hours' => 2])->assertNoContent();
        $writing = $class->subjects()->where('name', 'Writing')->firstOrFail();
        $this->get($records)->assertOk()->assertSee('data-evening-subject="'.$writing->id.'"', false);
        $this->assertSame(0, $writing->schedules()->count());
        $this->putJson($url, $scope + ['name' => 'Listening', 'slot' => $ids['Friday']])->assertJsonValidationErrors('hours');
        $this->putJson($url, $scope + ['name' => 'Writing', 'slot' => $ids['Friday']])->assertNoContent();
        $this->assertSame(['Friday'], $writing->schedules()->pluck('day')->all());
        $this->assertSame(120, $writing->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(1, \App\Models\Schedule::vacatedSlots()->count());
    }

    public function test_removing_a_class_subject_transfers_all_its_hours_and_only_matching_lessons(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $teacher = User::factory()->create(['role' => 'teacher']);
        $group = ClassGroup::create(['name' => 'Grade 1', 'grade' => 1, 'program' => 'English', 'status' => 'active']);
        $group->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);
        $room = \App\Models\Classroom::create(['name' => 'Room A', 'room_number' => 'A']);
        $year = '2026-2027';
        foreach (['A', 'B'] as $section) {
            $classes[$section] = SchoolClass::create(['name' => 'Grade 1', 'section' => $section, 'class_group_id' => $group->id, 'program' => 'English', 'session' => 'Morning']);
            $tests[$section] = Subject::create(['name' => 'Test', 'code' => 'TEST-'.$section, 'school_class_id' => $classes[$section]->id,
                'schedule_targets' => [$year => ['weekday' => 120, 'weekend' => 60]]]);
        }
        $from = $tests['A'];
        $to = Subject::create(['name' => 'Speaking', 'code' => 'SPK', 'school_class_id' => $classes['A']->id, 'required_weekly_minutes' => 180]);
        foreach (['Tuesday', 'Friday', 'Saturday'] as $day) {
            DB::table('schedules')->insert(['school_class_id' => $classes['A']->id, 'classroom_id' => $room->id,
                'subject_id' => $from->id, 'teacher_id' => $teacher->id, 'entry_type' => 'academic',
                'academic_year' => $year, 'day' => $day, 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'A']);
        }
        $scope = ['academic_year' => $year, 'class_days' => 'weekday', 'class' => $classes['A']->id];
        $records = route('timetables.class-records', $scope);
        $this->get($records)->assertOk()->assertSee('Remove Test')->assertSee('Speaking · 3 h → 5 h');
        $url = route('timetables.class-records.remove-subject');
        $payload = $scope + ['subject' => $from->id, 'minutes' => 120, 'recipient' => $to->id, 'recipient_minutes' => 180];
        $this->putJson($url, ['recipient' => $tests['B']->id] + $payload)->assertJsonValidationErrors('subject');
        $recipientTeacher = User::factory()->create(['role' => 'teacher', 'program' => 'English', 'status' => 'active']);
        foreach (['Monday', 'Tuesday', 'Friday'] as $day) {
            DB::table('teacher_working_periods')->insert(['teacher_id' => $recipientTeacher->id,
                'weekday' => $day, 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => $day === 'Tuesday']);
        }
        DB::table('schedules')->insert(['school_class_id' => $classes['A']->id, 'classroom_id' => $room->id,
            'subject_id' => $to->id, 'teacher_id' => $recipientTeacher->id, 'entry_type' => 'academic',
            'academic_year' => $year, 'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'A']);
        $this->putJson($url, $payload)->assertNoContent()->assertHeader('X-Unassigned-Lessons', '1');
        $this->assertDatabaseHas('schedules', [
            'subject_id' => $to->id, 'day' => 'Tuesday', 'starts_at' => '07:00', 'classroom_id' => $room->id,
            'teacher_id' => null, 'teacher_attendance_starts_on' => null, 'cancelled_at' => null,
        ]);
        $this->putJson($url, $payload)->assertJsonValidationErrors('subject');
        $this->get($records)->assertOk()->assertDontSee('Remove Test')->assertSee('3/5 h');
        $this->assertSame(0, $from->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(300, $to->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(60, $from->fresh()->scheduleTarget($year, 'weekend'));
        $this->assertSame(120, $tests['B']->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(['Saturday'], $from->schedules()->pluck('day')->all());
        $hours = app(\App\Services\ScheduleSubjectHours::class);
        $settings = fn () => collect($hours->programHours($year, 'English', 'weekday'))
            ->firstWhere('owner', $classes['A']->id)['allocations']->all();
        $this->assertEquals(['Test' => 2, 'Speaking' => 3], $settings());
        $this->get(route('timetables.schedule-settings', [
            'academic_year' => $year, 'program' => 'English', 'class_days' => 'weekday',
        ]))->assertOk()->assertSee('data-catalog-subject="Test"', false)
            ->assertSeeInOrder(['<strong>5 h</strong>', '<li>Speaking</li>'], false)
            ->assertDontSee('<strong>3 h</strong>', false);
        $hours->changeProgramSubject([
            'academic_year' => $year, 'program' => 'English', 'class_days' => 'weekday',
            'operation' => 'stop', 'name' => 'Test', 'grade' => 'all', 'session' => 'all',
        ]);
        $this->assertEquals(['Speaking' => 3], $settings());
        $this->assertSame(300, $to->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertEqualsCanonicalizing(['Monday', 'Friday'], $to->schedules()->where('teacher_id', $recipientTeacher->id)
            ->where('classroom_id', $room->id)->pluck('day')->all());
    }

    public function test_catalog_placement_rebalances_a_full_week_and_rejects_stale_lessons(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $group = ClassGroup::create(['name' => 'Grade 1', 'grade' => 1, 'program' => 'English', 'class_days' => 'weekday', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'class_group_id' => $group->id, 'program' => 'English', 'session' => 'Morning']);
        $group->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);
        $room = \App\Models\Classroom::create(['name' => 'Room A', 'room_number' => 'A']);
        $year = '2026-2027';
        $scope = ['academic_year' => $year, 'program' => 'English', 'class' => $class->id];
        foreach (['Writing' => 600, 'Reading' => 600, 'Test' => 60] as $name => $minutes) {
            $subjects[$name] = Subject::create(['name' => $name, 'code' => $name, 'school_class_id' => $class->id,
                'schedule_targets' => [$year => ['weekday' => $minutes]]]);
        }
        foreach (\App\Services\TeacherManagementService::DAYS as $day) {
            foreach ([7, 8, 9, 10] as $hour) {
                DB::table('schedules')->insert(['school_class_id' => $class->id, 'classroom_id' => $room->id,
                    'subject_id' => $subjects[$hour < 9 ? 'Writing' : 'Reading']->id, 'entry_type' => 'academic',
                    'academic_year' => $year, 'day' => $day, 'starts_at' => sprintf('%02d:00', $hour),
                    'ends_at' => sprintf('%02d:00', $hour + 1), 'room' => 'A']);
            }
        }
        $this->get(route('timetables.schedule-settings', $scope))->assertOk()->assertSee('data-catalog-subject="Test"', false);
        $records = route('timetables.class-records', $scope);
        $html = $this->get($records)->assertOk()->assertSee('20/21 h')->assertSee('data-hour-drop="English"', false)->getContent();
        $this->assertMatchesRegularExpression('/data-remove-class-subject[^>]*data-subject="'.$subjects['Test']->id.'"[^>]*>\s*<button[^>]*>Remove Test/', $html);
        $remove = route('timetables.class-records.remove-subject');
        $request = $scope + ['class_days' => 'weekday', 'subject' => $subjects['Test']->id, 'minutes' => 60];
        $this->putJson($remove, ['subject' => $subjects['Reading']->id, 'minutes' => 600] + $request)
            ->assertJsonValidationErrors('subject');
        $this->putJson($remove, $request)->assertNoContent();
        $this->get($records)->assertOk()->assertSee('20/20 h')->assertDontSee('Remove Test');
        $this->get(route('timetables.schedule-settings', $scope))->assertOk()->assertSee('data-catalog-subject="Test"', false);
        $this->assertSame(0, $subjects['Test']->fresh()->scheduleTarget($year, 'weekday'));
        $this->get(route('timetables.schedule-settings', $scope))->assertOk()
            ->assertSee('20 h study')->assertDontSee('<li>Test</li>', false);
        $this->assertDatabaseCount('schedules', 20);
        preg_match_all('/value="(\d+)" data-name="[^"]+"\s+data-version="([a-f0-9]+)"/', $html, $matches, PREG_SET_ORDER);
        $this->assertCount(20, $matches);
        $slots = collect([$matches[0], $matches[2]])->map(fn ($m) => ['id' => $m[1], 'version' => $m[2]])->all();
        $url = route('timetables.class-records.allocate');
        $payload = $scope + ['name' => 'Test', 'hours' => 2, 'slots' => $slots];
        $this->putJson($url, ['hours' => 1] + $payload)->assertJsonValidationErrors('slots');
        $this->putJson($url, $payload)->assertNoContent();
        $this->putJson($url, $payload)->assertJsonValidationErrors('slots');
        $this->get($records)->assertOk()->assertSee('20/20 h');
        $this->assertSame(120, $subjects['Test']->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(540, $subjects['Writing']->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(540, $subjects['Reading']->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(2, $subjects['Test']->schedules()->where('classroom_id', $room->id)->count());
        $this->putJson($url, ['hours' => 21] + $payload)->assertJsonValidationErrors('hours');
        $remaining = collect($matches)->except([0, 2])->values()->map(fn ($m) => ['id' => $m[1], 'version' => $m[2]])->all();
        $this->putJson($url, ['hours' => 18, 'slots' => $remaining] + $payload)->assertNoContent();
        $this->assertSame(1200, $subjects['Test']->fresh()->scheduleTarget($year, 'weekday'));
        $this->get($records)->assertOk()->assertSee('20/20 h');
    }

    public function test_subject_swap_preserves_slots_and_rejects_stale_or_incompatible_lessons(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $group = ClassGroup::create(['name' => 'C01', 'grade' => 1, 'program' => 'Japan', 'class_days' => 'weekday', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'C01', 'section' => '', 'class_group_id' => $group->id, 'program' => 'Japan', 'session' => 'Evening']);
        $scope = ['class' => $class->id, 'academic_year' => '2026-2027', 'class_days' => 'weekday'];
        $teacher = User::factory()->create(['role' => 'teacher']);
        foreach (['Monday' => 'Reading', 'Friday' => 'Writing'] as $day => $name) {
            $subject = Subject::create(['name' => $name, 'code' => $name, 'school_class_id' => $class->id, 'required_weekly_minutes' => 60]);
            $id = DB::table('schedules')->insertGetId(['school_class_id' => $class->id, 'subject_id' => $subject->id,
                'academic_year' => $scope['academic_year'], 'entry_type' => 'academic', 'day' => $day, 'teacher_id' => $teacher->id,
                'starts_at' => '17:30', 'ends_at' => '18:30', 'room' => $day === 'Monday' ? 'A' : 'B']);
            $lessons[] = ['id' => $id, 'subject' => $subject->id, 'day' => $day];
        }
        $records = route('timetables.class-records', $scope);
        $this->get($records)->assertOk()->assertSee('data-subject-swap');
        $url = route('timetables.class-records.swap');
        $payload = $scope + ['lessons' => $lessons];
        DB::table('schedules')->where('id', $id)->update(['ends_at' => '19:30']);
        $this->putJson($url, $payload)->assertJsonValidationErrors('lessons');
        DB::table('schedules')->where('id', $id)->update(['ends_at' => '18:30']);
        $this->putJson($url, $payload)->assertNoContent();
        $this->putJson($url, $payload)->assertJsonValidationErrors('lessons');
        $this->get($records)->assertOk()->assertSeeInOrder(['data-day="Monday"', 'data-record-lesson-subject="Writing"',
            'data-day="Friday"', 'data-record-lesson-subject="Reading"'], false);
        foreach ($lessons as $i => $lesson) {
            $this->assertDatabaseHas('schedules', ['id' => $lesson['id'], 'day' => $lesson['day'], 'teacher_id' => $teacher->id,
                'room' => $i ? 'B' : 'A', 'subject_id' => $lessons[1 - $i]['subject']]);
            $payload['lessons'][$i]['subject'] = $lessons[1 - $i]['subject'];
        }
        $class->update(['program' => 'Khmer']);
        $this->get($records)->assertOk()->assertDontSee('data-subject-swap');
        $this->putJson($url, $payload)->assertJsonValidationErrors('lessons');
    }

    public function test_class_records_show_the_grade_beside_a_coded_class_name(): void
    {
        $group = ClassGroup::create(['name' => 'C01', 'grade' => 1, 'program' => 'Japan', 'class_days' => 'weekday', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'C01', 'section' => '', 'class_group_id' => $group->id, 'program' => 'Japan', 'session' => 'Evening']);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->get(route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $class->id]))
            ->assertOk()->assertSeeInOrder(['class-record-cohort', 'C01', 'Grade 1', 'Weekly hours']);
    }

    public function test_catalog_add_is_available_across_grades_without_scheduling_until_drop(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        $scope = ['academic_year' => $year, 'program' => 'English', 'class_days' => 'weekday'];
        foreach ([1 => 'Morning', 2 => 'Afternoon', 3 => 'Evening'] as $grade => $session) {
            $group = ClassGroup::create(['name' => "Grade $grade", 'grade' => $grade, 'program' => 'English', 'class_days' => 'weekday', 'status' => 'active']);
            $classes[$grade] = SchoolClass::create(['name' => "Grade $grade", 'section' => 'A', 'class_group_id' => $group->id, 'program' => 'English', 'session' => $session]);
            if ($grade === 1) $group->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);
        }
        $class = $classes[1];
        $room = \App\Models\Classroom::create(['name' => 'Room A', 'room_number' => 'A']);
        $reading = Subject::create(['school_class_id' => $class->id, 'name' => 'Reading', 'code' => 'R', 'required_weekly_minutes' => 60]);
        DB::table('schedules')->insert(['school_class_id' => $class->id, 'classroom_id' => $room->id,
            'subject_id' => $reading->id, 'entry_type' => 'academic', 'academic_year' => $year,
            'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'A']);
        $url = route('timetables.schedule-settings.program-subject');
        $all = $scope + ['name' => 'Test', 'grade' => 'all', 'session' => 'all'];
        $this->postJson($url, $all + ['operation' => 'add'])->assertOk()
            ->assertSee('data-catalog-subject="Test"', false)->assertDontSee('Hours / week');
        $subjects = Subject::where('name', 'Test')->get()->keyBy('school_class_id');
        $this->assertCount(3, $subjects);
        foreach ($subjects as $subject) $this->assertSame(0, $subject->scheduleTarget($year, 'weekday'));
        $lesson = $reading->schedules()->firstOrFail();
        $this->putJson(route('timetables.class-records.allocate'), $scope + [
            'name' => 'Test', 'class' => $class->id, 'hours' => 1,
            'slots' => [['id' => $lesson->id, 'version' => app(\App\Services\LessonManagementService::class)->version($lesson)]],
        ])->assertNoContent();
        $this->assertSame($subjects[$class->id]->id, $lesson->fresh()->subject_id);
        $this->get(route('timetables.schedule-settings', $scope))->assertOk()
            ->assertSee('data-catalog-subject="Reading"', false);
        $this->assertSame(0, $subjects[$classes[2]->id]->fresh()->scheduleTarget($year, 'weekday'));
        $this->postJson($url, $all + ['operation' => 'stop', 'confirm' => 1])->assertOk()
            ->assertDontSee('data-catalog-subject="Test"', false);
    }

    public function test_stop_checklist_includes_class_removed_afternoon_subjects(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        $scope = ['academic_year' => $year, 'program' => 'English', 'class_days' => 'weekday'];
        $group = ClassGroup::create(['name' => 'Grade 2', 'grade' => 2, 'program' => 'English', 'class_days' => 'weekday', 'status' => 'active']);
        foreach (['Morning', 'Afternoon', 'Evening'] as $session) {
            $class = SchoolClass::create(['name' => 'Grade 2', 'section' => $session[0], 'class_group_id' => $group->id,
                'program' => 'English', 'session' => $session]);
            $subjects[$session] = Subject::create(['name' => 'Test', 'code' => 'Test-'.$session, 'school_class_id' => $class->id,
                'schedule_targets' => $session === 'Afternoon'
                    ? [$year => ['weekday' => 0], 'settings' => [$year => ['weekday' => 60]]]
                    : [$year => ['weekday' => 60]]]);
        }
        $this->get(route('timetables.schedule-settings', $scope))->assertOk()
            ->assertSee('name="names[]" value="Test"', false)->assertSee('"Afternoon":[2]');
        $this->postJson(route('timetables.schedule-settings.program-subject'), $scope + [
            'operation' => 'stop', 'names' => ['Test'], 'session' => 'Afternoon', 'grade' => '2', 'confirm' => 1,
        ])->assertOk()->assertDontSee('"Afternoon":[2]');
        $this->assertSame(60, $subjects['Evening']->fresh()->scheduleTarget($year, 'weekday'));
        $this->postJson(route('timetables.schedule-settings.program-subject'), $scope + [
            'operation' => 'stop', 'names' => ['Test'], 'session' => 'all', 'grade' => '2', 'confirm' => 1,
        ])->assertOk()->assertDontSee('data-catalog-subject="Test"', false);
        foreach ($subjects as $subject) {
            $this->assertSame(0, $subject->fresh()->scheduleTarget($year, 'weekday'));
        }
    }

    public function test_bulk_stop_preserves_unchecked_subjects_other_grades_and_history(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $year = '2026-2027';
        foreach ([1, 2] as $grade) {
            $group = ClassGroup::create(['name' => "Grade $grade", 'grade' => $grade, 'program' => 'Japan', 'class_days' => 'weekday', 'status' => 'active']);
            $class = SchoolClass::create(['name' => "Grade $grade", 'section' => '', 'class_group_id' => $group->id, 'program' => 'Japan', 'session' => 'Evening']);
            foreach (['Monday' => 'Reading', 'Tuesday' => 'Grammar', 'Friday' => 'Writing'] as $day => $name) {
                $subject = Subject::create(['name' => $name, 'code' => $name.$grade, 'school_class_id' => $class->id,
                    'schedule_targets' => [$year => ['weekday' => 60]]]);
                DB::table('schedules')->insert(['school_class_id' => $class->id, 'subject_id' => $subject->id,
                    'academic_year' => $year, 'day' => $day, 'starts_at' => '17:30', 'ends_at' => '18:30', 'room' => 'A']);
            }
        }
        $url = route('timetables.schedule-settings.program-subject');
        $data = ['academic_year' => $year, 'program' => 'Japan', 'class_days' => 'weekday', 'grade' => '1',
            'session' => 'Evening', 'operation' => 'stop', 'names' => ['Reading', 'Grammar']];
        $this->postJson($url, $data)->assertJsonValidationErrors('confirm');
        $data['confirm'] = 1;
        $this->postJson($url, ['session' => 'invalid'] + $data)->assertJsonValidationErrors('session');
        $this->postJson($url, ['operation' => 'add', 'hours' => 1] + $data)->assertJsonValidationErrors('names');
        $this->postJson($url, ['session' => 'all'] + $data)->assertOk()->assertSee('data-check-all')->assertSee('name="names[]"', false)
            ->assertSee('data-evening-stop>', false)->assertSee('All sessions')->assertDontSee('Choose session')
            ->assertSee('Stop selected (0)');
        $this->assertDatabaseCount('schedules', 6);
        $this->assertSame(2, \App\Models\Schedule::vacatedSlots()->count());
        $this->assertSame(3, \App\Models\Schedule::where('school_class_id', $class->id)->count());
        $this->assertSame(['Friday'], \App\Models\Schedule::where('school_class_id', '!=', $class->id)->pluck('day')->all());
    }

    public function test_settings_label_evening_periods_using_the_selected_weeks_lessons(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $program = 'Japan';
        \App\Models\Program::firstOrCreate(['name' => $program], ['sessions' => ['Evening']]);
        foreach (['17:30' => '18:30', '18:30' => '19:30'] as $start => $end) {
            \App\Models\EveningStudyPeriod::firstOrCreate(['program' => $program, 'starts_at' => $start, 'ends_at' => $end],
                ['label' => $start === '17:30' ? 'Evening 1' : 'Evening 2']);
        }
        $class = SchoolClass::create(['name' => 'C01', 'section' => '', 'program' => $program, 'session' => 'Evening']);
        $subject = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id]);
        $scope = ['academic_year' => '2026-2027', 'program' => $program];
        $lesson = ['school_class_id' => $class->id, 'subject_id' => $subject->id, 'academic_year' => $scope['academic_year'],
            'entry_type' => 'academic', 'room' => 'A'];
        DB::table('schedules')->insert($lesson + ['day' => 'Monday', 'starts_at' => '17:30', 'ends_at' => '18:30']);
        DB::table('schedules')->insert($lesson + ['day' => 'Saturday', 'starts_at' => '18:30', 'ends_at' => '19:30']);
        $url = route('timetables.schedule-settings', $scope);
        $this->get($url)->assertOk()->assertSee('Japan · Evening 1')->assertDontSee('Evening 2');
        $this->get($url.'&class_days=weekend')->assertOk()->assertSee('Japan · Evening 2');
        DB::table('schedules')->insert($lesson + ['day' => 'Tuesday', 'starts_at' => '18:30', 'ends_at' => '19:30']);
        $this->get($url)->assertOk()->assertDontSee('Evening 1 / Evening 2')
            ->assertSeeInOrder(['Japan · Evening 1', '1 h study', 'Reading', 'Japan · Evening 2', '1 h study', 'Reading']);
        $writing = Subject::create(['name' => 'Writing', 'code' => 'WRITE', 'school_class_id' => $class->id]);
        DB::table('schedules')->insert(['subject_id' => $writing->id, 'day' => 'Friday',
            'starts_at' => '18:30', 'ends_at' => '19:30'] + $lesson);
        foreach ([1 => 60, 2 => 120] as $number => $minutes) {
            $this->get(route('timetables.class-records', $scope + ['class' => $class->id, 'session' => 'Evening '.$number]))
                ->assertOk()->assertSee('data-week-minutes="'.$minutes.'"', false)
                ->assertSee('Reading <strong>1 h</strong>', false)
                ->assertDontSee('Weekly totals include all sessions')
                ->assertViewHas('periodMinutes', fn ($values) => $values->count() === $number);
        }
    }

    public function test_catalog_drop_replaces_only_one_lesson_in_a_full_evening_session(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        $group = ClassGroup::create(['name' => 'Grade 1', 'grade' => 1, 'program' => 'English', 'class_days' => 'weekday', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => '', 'program' => 'English', 'session' => 'Evening', 'class_group_id' => $group->id]);
        $group->sessions()->create(['session' => 'Evening', 'starts_at' => '17:30', 'ends_at' => '19:30']);
        $room = \App\Models\Classroom::create(['name' => 'Room A', 'room_number' => 'A']);
        $reading = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id,
            'schedule_targets' => [$year => ['weekday' => 600]]]);
        foreach (['17:30' => '18:30', '18:30' => '19:30'] as $start => $end) {
            \App\Models\EveningStudyPeriod::firstOrCreate(['program' => 'English', 'starts_at' => $start, 'ends_at' => $end],
                ['label' => $start === '17:30' ? 'Evening 1' : 'Evening 2']);
            foreach (\App\Services\TeacherManagementService::DAYS as $day) {
                DB::table('schedules')->insert(['school_class_id' => $class->id, 'classroom_id' => $room->id,
                    'subject_id' => $reading->id, 'entry_type' => 'academic', 'academic_year' => $year,
                    'day' => $day, 'starts_at' => $start, 'ends_at' => $end, 'room' => 'A']);
            }
        }
        $scope = ['academic_year' => $year, 'program' => 'English', 'class_days' => 'weekday'];
        $this->postJson(route('timetables.schedule-settings.program-subject'), $scope + [
            'operation' => 'add', 'name' => 'Test', 'grade' => 'all', 'session' => 'all',
        ])->assertOk();
        $lesson = $reading->schedules()->where('day', 'Monday')->where('starts_at', '17:30')->firstOrFail();
        $version = app(\App\Services\LessonManagementService::class)->version($lesson);
        $records = route('timetables.class-records', $scope + ['class' => $class->id, 'session' => 'Evening 1']);
        $this->get($records)->assertOk()->assertSee('data-allocate-hours')->assertSee($version);
        $this->putJson(route('timetables.class-records.allocate'), $scope + ['class' => $class->id, 'name' => 'Test',
            'hours' => 1, 'slots' => [['id' => $lesson->id, 'version' => $version]]])->assertNoContent();
        $this->get($records)->assertOk()->assertSee('Test <strong>1 h</strong>', false)->assertSee('Reading <strong>4 h</strong>', false);
        $this->assertSame(5, $reading->schedules()->where('starts_at', '18:30')->count());
        $this->get($records)->assertOk()->assertSee('data-evening-transfer')->assertSee('Give all 1 h to');

        $second = route('timetables.class-records', $scope + ['class' => $class->id, 'session' => 'Evening 2']);
        $move = function ($lessons, $name) use ($scope, $class) {
            $this->putJson(route('timetables.class-records.allocate'), $scope + [
                'class' => $class->id, 'name' => $name, 'hours' => $lessons->count(),
                'slots' => $lessons->map(fn ($slot) => [
                    'id' => $slot->id, 'version' => app(\App\Services\LessonManagementService::class)->version($slot),
                ])->all(),
            ])->assertNoContent();
        };
        $move($reading->schedules()->where('starts_at', '18:30')->limit(1)->get(), 'Test');
        $this->get($second)->assertOk()->assertSee('data-evening-transfer')->assertSee('Take 1 hour from');
        $move($reading->schedules()->where('starts_at', '18:30')->limit(1)->get(), 'Test');
        $this->get($second)->assertOk()->assertSee('Give all 2 h to');
        $move($class->subjects()->where('name', 'Test')->firstOrFail()->schedules()->where('starts_at', '18:30')->get(), 'Reading');
        $this->assertSame(5, $reading->schedules()->where('starts_at', '18:30')->count());
        $this->assertSame(4, $reading->schedules()->where('starts_at', '17:30')->count());
    }

    public function test_evening_placement_fills_only_the_chosen_day(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $group = ClassGroup::create(['name' => 'C01', 'grade' => 1, 'program' => 'Japan', 'class_days' => 'weekday', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'C01', 'section' => '', 'class_group_id' => $group->id, 'program' => 'Japan', 'session' => 'Evening']);
        $group->sessions()->create(['session' => 'Evening', 'starts_at' => '17:30', 'ends_at' => '18:30']);
        $room = \App\Models\Classroom::create(['name' => 'Room A', 'room_number' => 'A']);
        $year = '2026-2027';
        $subject = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id,
            'schedule_targets' => [$year => ['weekday' => 60]]]);
        $unused = Subject::create(['name' => 'test1', 'code' => 'UNUSED', 'school_class_id' => $class->id,
            'schedule_targets' => [$year => ['weekday' => 60]]]);
        $scope = ['academic_year' => $year, 'class_days' => 'weekday', 'class' => $class->id];
        $records = route('timetables.class-records', $scope);
        $remove = route('timetables.class-records.remove-subject');
        $this->get($records)->assertOk()->assertSee('Remove test1')->assertDontSee('Give all');
        $this->putJson($remove, $scope + ['subject' => $unused->id, 'minutes' => 60])->assertNoContent();
        $this->get($records)->assertOk()->assertDontSee('Remove test1');
        $this->assertSame(0, $unused->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertSame(60, $subject->fresh()->scheduleTarget($year, 'weekday'));
        foreach (['Tuesday', 'Thursday', 'Friday', 'Monday'] as $day) {
            $ids[$day] = DB::table('schedules')->insertGetId(['school_class_id' => $class->id, 'classroom_id' => $room->id,
                'subject_id' => $subject->id, 'entry_type' => 'academic', 'academic_year' => $year, 'day' => $day,
                'starts_at' => '17:30', 'ends_at' => '18:30', 'room' => 'A', 'cancelled_at' => now(), 'vacated_by_subject_stop' => true]);
        }
        $this->get($records)->assertOk()->assertSee('data-evening-subject="'.$subject->id.'"', false)->assertSee('Remove Reading')->assertDontSee('data-fill-stopped');
        $fill = route('timetables.class-records.fill');
        $payload = $scope + ['subject' => $subject->id];
        $this->putJson($fill, $payload + ['slots' => array_values($ids)])->assertJsonValidationErrors('slots');
        $payload['slots'] = [$ids['Thursday']];
        $this->putJson($fill, $payload)->assertNoContent();
        $this->assertSame(['Thursday'], $subject->schedules()->pluck('day')->all());
        $this->putJson($remove, $scope + ['subject' => $subject->id, 'minutes' => 60])->assertJsonValidationErrors('subject');
        $this->get($records)->assertOk()->assertSee('data-evening-slot="'.$ids['Tuesday'].'"', false)
            ->assertDontSee('data-evening-subject="'.$subject->id.'"', false)
            ->assertDontSee('data-evening-slot="'.$ids['Thursday'].'"', false);
        $this->putJson($fill, $payload)->assertJsonValidationErrors('slots');
        $payload['slots'] = [$ids['Tuesday']];
        $this->putJson($fill, $payload)->assertJsonValidationErrors('slots');
        $this->assertSame(60, $subject->fresh()->scheduleTarget($year, 'weekday'));

        $writing = Subject::create(['name' => 'Writing', 'code' => 'WRITE', 'school_class_id' => $class->id,
            'schedule_targets' => [$year => ['weekday' => 120]]]);
        $payload['subject'] = $writing->id;
        $this->putJson($fill, $payload)->assertNoContent();
        $this->get($records)->assertOk()->assertSeeInOrder(['data-evening-subject="'.$writing->id.'"', 'Writing', '1/2 h', '</button>'], false);
        $payload['slots'] = [$ids['Friday']];
        $this->putJson($fill, $payload)->assertNoContent();
        $this->get($records)->assertOk()->assertDontSee('data-evening-subject')->assertSee('data-evening-slot="'.$ids['Monday'].'"', false);
        $payload['slots'] = [$ids['Monday']];
        $this->putJson($fill, $payload)->assertJsonValidationErrors('slots');
    }

    public function test_added_subject_fills_only_vacated_periods_and_preserves_history(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $group = ClassGroup::create(['name' => 'Grade 1', 'grade' => 1, 'program' => 'English', 'class_days' => 'weekday', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'class_group_id' => $group->id, 'program' => 'English', 'session' => 'Morning']);
        $group->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);
        $room = \App\Models\Classroom::create(['name' => 'Room A', 'room_number' => 'A']);
        $old = Subject::create(['name' => 'Grammar', 'code' => 'GRAM', 'school_class_id' => $class->id, 'required_weekly_minutes' => 120]);
        $other = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id, 'required_weekly_minutes' => 60]);
        $year = '2026-2027';
        foreach (['Monday','Tuesday','Friday'] as $day) {
            $ids[] = DB::table('schedules')->insertGetId(['school_class_id' => $class->id, 'classroom_id' => $room->id,
                'subject_id' => $day === 'Friday' ? $other->id : $old->id, 'entry_type' => 'academic',
                'academic_year' => $year, 'day' => $day, 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'A']);
        }
        $scope = ['academic_year' => $year, 'class_days' => 'weekday'];
        $settings = route('timetables.schedule-settings.program-subject');
        $params = $scope + ['program' => 'English', 'grade' => '1', 'session' => 'Morning'];
        $this->postJson($settings, $params + ['operation' => 'stop', 'name' => 'Grammar', 'confirm' => 1])->assertOk();
        $records = route('timetables.class-records', $scope + ['class' => $class->id, 'classroom' => $room->id]);
        $this->get($records)->assertOk()->assertSee('No subject')->assertDontSee('Grammar')->assertDontSee('data-fill-stopped');
        $this->postJson($settings, $params + ['operation' => 'add', 'name' => 'Writing', 'hours' => 1])->assertOk();
        $new = Subject::where('name', 'Writing')->firstOrFail();
        $this->get($records)->assertOk()->assertSee('data-fill-stopped="'.$new->id.'"', false)->assertSee('Fill all 2 empty periods');
        $fill = route('timetables.class-records.fill');
        $request = $scope + ['class' => $class->id, 'subject' => $new->id, 'slots' => array_slice($ids, 0, 2)];
        $this->putJson($fill, ['slots' => $ids] + $request)->assertJsonValidationErrors('slots');
        $busy = DB::table('schedules')->insertGetId(['school_class_id' => $class->id, 'classroom_id' => $room->id,
            'entry_type' => 'relaxation', 'academic_year' => $year, 'day' => 'Tuesday',
            'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'A']);
        $this->putJson($fill, $request)->assertJsonValidationErrors('slots');
        $this->assertSame(0, $new->schedules()->count());
        $this->assertSame(60, $new->fresh()->scheduleTarget($year, 'weekday'));
        DB::table('schedules')->where('id', $busy)->update(['cancelled_at' => now()]);
        $this->putJson($fill, $request)->assertNoContent();
        $this->get($records)->assertOk()->assertDontSee('No subject')->assertSee('2/2 h')->assertSee('Reading');
        $this->assertSame(120, $new->fresh()->scheduleTarget($year, 'weekday'));
        $this->assertEqualsCanonicalizing(['Monday', 'Tuesday'], $new->schedules()->whereNull('teacher_id')->where('classroom_id', $room->id)->pluck('day')->all());
        $this->assertSame(2, DB::table('schedules')->whereNotNull('cancelled_at')->where('subject_id', $old->id)->count());
        $this->putJson($fill, $request)->assertJsonValidationErrors('slots');
    }

    public function test_program_subjects_apply_by_grade_session_and_week_and_stop_without_deleting_history(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        foreach ([[1,'Morning','weekday'], [2,'Morning','weekday'], [1,'Evening','weekday'], [1,'Morning','weekend']] as $i => [$grade,$session,$week]) {
            $group = ClassGroup::create(['name' => "Group $i", 'section' => chr(65 + $i), 'grade' => $grade, 'program' => 'English', 'class_days' => $week, 'status' => 'active']);
            $classes[] = SchoolClass::create(['name' => "Grade $grade", 'section' => chr(65 + $i),
                'class_group_id' => $group->id, 'program' => 'English', 'session' => $session]);
        }
        $url = route('timetables.schedule-settings.program-subject');
        $params = ['academic_year' => '2026-2027', 'program' => 'English', 'class_days' => 'weekday',
            'name' => 'Creative writing', 'grade' => 'all', 'session' => 'Morning'];
        $add = ['operation' => 'add', 'hours' => 2] + $params;
        $this->postJson($url, ['program' => 'Khmer'] + $add)->assertJsonValidationErrors('program');
        $this->postJson($url, $add)->assertOk()->assertSee('Creative writing')->assertSee('Stop subject');
        $this->assertEqualsCanonicalizing([$classes[0]->id, $classes[1]->id], Subject::where('name', $params['name'])->pluck('school_class_id')->all());
        $this->postJson($url, $add)->assertJsonValidationErrors('name');
        $subject = Subject::where('school_class_id', $classes[0]->id)->firstOrFail();
        $this->assertSame(120, $subject->scheduleTarget('2026-2027', 'weekday'));
        $this->assertSame(0, $subject->scheduleTarget('2026-2027', 'weekend'));
        $this->assertSame(0, $subject->scheduleTarget('2027-2028', 'weekday'));
        $records = route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $classes[0]->id]);
        $this->get($records)->assertOk()->assertSee('Creative writing');
        foreach (['2026-2027', '2027-2028'] as $year) {
            DB::table('schedules')->insert(['school_class_id' => $classes[0]->id, 'subject_id' => $subject->id,
                'academic_year' => $year, 'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'A']);
        }
        $stop = ['operation' => 'stop', 'grade' => '1', 'session' => 'all'] + $params;
        $this->postJson($url, $stop)->assertJsonValidationErrors('confirm');
        $this->postJson($url, $stop + ['confirm' => 1])->assertOk();
        $this->assertNotNull(DB::table('schedules')->where('academic_year', '2026-2027')->value('cancelled_at'));
        $this->assertNull(DB::table('schedules')->where('academic_year', '2027-2028')->value('cancelled_at'));
        $this->get($records)->assertOk()->assertDontSee('Creative writing');
        $this->assertSame(120, Subject::where('school_class_id', $classes[1]->id)->first()->scheduleTarget('2026-2027', 'weekday'));
        $this->postJson($url, $add)->assertOk();
        $this->assertSame(2, Subject::where('name', $params['name'])->count());
    }

    public function test_class_records_filter_cohorts_days_and_hours_by_week(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        foreach (['weekday' => 'A', 'weekend' => 'B', 'mixed' => 'C'] as $type => $section) {
            $group = $type === 'mixed' ? null : ClassGroup::create(['name' => 'Grade 8 '.$section,
                'grade' => 8, 'program' => 'English', 'section' => $section, 'class_days' => $type, 'status' => 'active']);
            $classes[$type] = SchoolClass::create(['name' => 'Grade 8', 'section' => $section,
                'class_group_id' => $group?->id, 'program' => 'English', 'session' => 'Morning']);
        }
        $mixed = $classes['mixed'];
        $subject = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $mixed->id]);
        foreach (['Monday', 'Saturday'] as $day) {
            DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $mixed->id,
                'subject_id' => $subject->id, 'day' => $day, 'entry_type' => 'academic',
                'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => '8C']);
        }
        $url = route('timetables.class-records');
        foreach (['weekday' => ['Monday', 'Saturday'], 'weekend' => ['Saturday', 'Monday']] as $type => [$show, $hide]) {
            $response = $this->get($url.'?'.http_build_query(['academic_year' => $year, 'class_days' => $type, 'class' => $mixed->id]))
                ->assertOk()->assertSee('name="class_days"', false)->assertSee('class-record-'.$show)->assertDontSee('class-record-'.$hide);
            $this->assertEqualsCanonicalizing([$classes[$type]->id, $mixed->id], $response->viewData('matching')->modelKeys());
            $this->assertSame(60, $response->viewData('weeklySubjects')->get($subject->id)['minutes']);
        }
        $this->getJson($url.'?academic_year='.$year.'&class_days=invalid')->assertJsonValidationErrors('class_days');
        $weekend = ['academic_year' => $year, 'class_days' => 'weekend', 'program' => 'English'];
        $this->postJson(route('timetables.schedule-settings.program-subject'), $weekend + [
            'operation' => 'stop', 'name' => 'Reading', 'grade' => '8', 'session' => 'Morning', 'confirm' => 1,
        ])->assertOk()->assertDontSee('Reading');
        $this->assertNull(DB::table('schedules')->where('day', 'Monday')->value('cancelled_at'));
        $this->assertNotNull(DB::table('schedules')->where('day', 'Saturday')->value('cancelled_at'));
        $this->get(route('timetables.class-records', $weekend + ['class' => $mixed->id]))
            ->assertOk()->assertViewHas('selectedClass', fn ($class) => $mixed->is($class))->assertDontSee('Reading');
        $this->postJson(route('timetables.schedule-settings.program-subject'), $weekend + [
            'operation' => 'add', 'name' => 'Reading', 'grade' => '8', 'session' => 'all', 'hours' => 2,
        ])->assertOk()->assertSee('2 h study');
        $this->assertSame(120, $subject->fresh()->scheduleTarget($year, 'weekend'));
        $this->assertNull($subject->fresh()->scheduleTarget($year, 'weekday'));
        $this->get(route('timetables.lessons.create', ['single' => 1, 'school_class_id' => $mixed->id,
            'day' => 'Saturday', 'academic_year' => $year]))->assertOk()->assertSee('Reading')
            ->assertSee('data-day-type="weekend" selected>Saturday', false);
    }

    public function test_weekend_language_hours_use_one_hour_per_subject_and_keep_weekday_targets(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Morning']]);
        foreach (['English', 'Japan', 'Chinese'] as $program) {
            $class = SchoolClass::create(['name' => 'Grade 1', 'section' => $program[0], 'program' => $program, 'session' => 'Morning']);
            foreach (['Grammar', 'Listening', 'Reading', 'Speaking', 'Vocabulary', 'Writing'] as $i => $name) {
                $subject = Subject::create(['name' => $program.' '.$name, 'code' => $program.$i,
                    'school_class_id' => $class->id, 'required_weekly_minutes' => in_array($i, [2, 5]) ? 240 : 180]);
                foreach ([$i < 3 ? 'Saturday' : 'Sunday', $i < 3 ? 'Monday' : 'Tuesday'] as $day) {
                    DB::table('schedules')->insert(['academic_year' => '2026-2027', 'school_class_id' => $class->id,
                        'subject_id' => $subject->id, 'day' => $day, 'entry_type' => 'academic', 'room' => $program,
                        'starts_at' => sprintf('%02d:00', 7 + $i % 3), 'ends_at' => sprintf('%02d:00', 8 + $i % 3)]);
                }
            }
            $url = route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $class->id]);
            $weekend = $this->get($url.'&class_days=weekend')->assertOk()->assertSee('6/6 h')->assertDontSee('1/4 h');
            $this->assertSame(12, substr_count($weekend->getContent(), '1/1 h'));
            $this->get($url.'&class_days=weekday')->assertOk()->assertSee('6/20 h')->assertSee('1/4 h')->assertSee('1/3 h');
            $settings = route('timetables.schedule-settings', ['academic_year' => '2026-2027', 'program' => $program]);
            $this->get($settings.'&class_days=weekend')->assertOk()->assertSee($program.' Reading')
                ->assertSee('6 h study')->assertSee('<strong>1 h</strong>', false)->assertDontSee('20 h study')
                ->assertDontSee('data-schedule-subject-form')->assertDontSee('Khmer Literature');
            $this->get($settings.'&class_days=weekday')->assertOk()->assertSee('20 h study')
                ->assertSee('<strong>4 h</strong>', false)->assertDontSee('6 h study');
        }
        $settings = route('timetables.schedule-settings', ['academic_year' => '2026-2027']);
        $this->get($settings.'&program=Khmer&class_days=weekend')->assertOk()
            ->assertSee('No classes for this program and week.')->assertDontSee('English Reading');
        $this->getJson($settings.'&program=Unknown&class_days=invalid')->assertJsonValidationErrors(['program', 'class_days']);
    }

    public function test_settings_use_the_week_of_the_class_even_before_lessons_are_scheduled(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $group = ClassGroup::create(['name' => 'Grade 2', 'grade' => 2, 'program' => 'English', 'class_days' => 'weekend', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Grade 2', 'section' => 'B', 'program' => 'English', 'session' => 'Morning', 'class_group_id' => $group->id]);
        Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id, 'required_weekly_minutes' => 240]);
        $settings = route('timetables.schedule-settings', ['academic_year' => '2026-2027', 'program' => 'English']);
        $this->get($settings.'&class_days=weekday')->assertOk()->assertDontSee('Reading');
        $this->get($settings.'&class_days=weekend')->assertOk()->assertSee('Reading')->assertSee('1 h study');
    }

    public function test_restore_reinstates_original_allocations_and_keeps_lessons_and_catalog(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $params = ['academic_year' => '2026-2027'];
        $restore = route('timetables.schedule-settings.restore-hours');

        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->postJson($restore, $params + ['confirm' => true])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson($restore, $params)->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->post(route('timetables.schedule-settings.subjects.store'), $params + ['name' => 'Digital Art'])->assertOk();
        $this->post(route('timetables.schedule-settings.transfer-hour'), $params + [
            'grade' => 7, 'donor' => 'Mathematics', 'name' => 'Digital Art',
        ])->assertOk()->assertSeeInOrder(['Grade 7', '<strong>3 h</strong>', '<li>Mathematics</li>'], false);
        $math = $class->subjects()->where('name', 'Mathematics')->firstOrFail();
        DB::table('schedules')->insert([
            'school_class_id' => $class->id, 'subject_id' => $math->id, 'academic_year' => $params['academic_year'],
            'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '09:00', 'room' => '7A',
        ]);

        $records = route('timetables.class-records', $params + ['class' => $class->id]);
        $this->get($records)->assertOk()->assertSee('data-follow-hours', false);
        $this->post($restore, $params + ['confirm' => true])->assertOk()
            ->assertSeeInOrder(['Grade 7', '<strong>4 h</strong>', '<li>Mathematics</li>'], false);
        $this->get($records)->assertOk()->assertDontSee('data-follow-hours', false);
        $this->assertSame(240, (int) $math->refresh()->required_weekly_minutes);
        $this->assertSame(120, KhmerLessonDuration::minutes($math));
        $this->assertSame(0, (int) $class->subjects()->where('name', 'Digital Art')->value('required_weekly_minutes'));
        $this->assertDatabaseHas('schedule_catalog_subjects', ['name' => 'Digital Art']);
        $this->assertDatabaseHas('schedules', ['subject_id' => $math->id, 'ends_at' => '09:00']);
        $backup = Storage::disk('local')->files('timetable-backups');
        $this->assertCount(1, $backup);
        $tables = json_decode(Storage::disk('local')->get($backup[0]), true, flags: JSON_THROW_ON_ERROR)['tables'];
        $this->assertSame(['curriculum_profiles', 'curriculum_requirements', 'school_classes', 'subjects'], array_keys($tables));
    }

    public function test_follow_requires_a_selected_hour_and_keeps_the_remaining_block(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        foreach (['A', 'B'] as $section) {
            $class = SchoolClass::create(['name' => 'Grade 7', 'section' => $section, 'program' => 'Khmer', 'session' => 'Morning']);
            app(\App\Services\KhmerCurriculumService::class)->configure($class);
            $math = $class->subjects()->where('name', 'Mathematics')->firstOrFail();
            $classes[$section] = $class;
            $lessons[$section] = DB::table('schedules')->insertGetId([
                'school_class_id' => $class->id, 'subject_id' => $math->id, 'academic_year' => $year,
                'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '09:00', 'room' => '7'.$section,
            ]);
        }
        $this->post(route('timetables.schedule-settings.subjects.store'), ['academic_year' => $year, 'name' => 'Chinese'])->assertOk();
        $this->postJson(route('timetables.schedule-settings.save-hours'), [
            'academic_year' => $year,
            'transfers' => [['group' => '7:', 'donor' => 'Mathematics', 'name' => 'Chinese']],
        ])->assertNoContent();
        SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon']);
        $this->get(route('timetables.class-records', ['academic_year' => $year, 'class' => $classes['A']->id]))
            ->assertOk()->assertSee('data-follow-picker', false)->assertSee('Choose hour')->assertSee('All classes in this grade or stream')
            ->assertSeeInOrder(['7A Morning', '7A Afternoon', '7B Morning']);
        $follow = route('timetables.schedule-settings.follow');
        $params = ['academic_year' => $year, 'group' => '7:'];
        $this->postJson($follow, $params + ['section' => '*'])->assertUnprocessable()->assertJsonValidationErrors('lesson');
        $this->assertNull(DB::table('schedules')->where('id', $lessons['A'])->value('cancelled_at'));
        $this->postJson($follow, $params + [
            'section' => 'A', 'lesson' => $lessons['A'], 'recipient' => 'Chinese', 'starts_at' => '07:00',
        ])->assertNoContent();
        $this->assertNull(DB::table('schedules')->where('id', $lessons['B'])->value('cancelled_at'));
        $this->postJson($follow, $params + [
            'section' => 'B', 'lesson' => $lessons['B'], 'recipient' => 'Chinese', 'starts_at' => '08:00',
        ])->assertNoContent();

        foreach ($classes as $section => $class) {
            $this->assertNotNull(DB::table('schedules')->where('id', $lessons[$section])->value('cancelled_at'));
            $active = \App\Models\Schedule::where('school_class_id', $class->id)->with('subject')->orderBy('starts_at')->get();
            $this->assertSame($section === 'A' ? ['Chinese', 'Mathematics'] : ['Mathematics', 'Chinese'], $active->pluck('subject.name')->all());
            $this->assertSame(['07:00', '08:00'], $active->pluck('starts_at')->map(fn ($time) => substr($time, 0, 5))->all());
            $this->assertSame(['08:00', '09:00'], $active->pluck('ends_at')->map(fn ($time) => substr($time, 0, 5))->all());
        }

        $restore = route('timetables.schedule-settings.restore-follow');
        $this->get(route('timetables.class-records', ['academic_year' => $year, 'class' => $classes['A']->id]))
            ->assertOk()->assertSee('data-can-restore-follow', false);
        $this->postJson($restore, ['academic_year' => $year, 'class' => $classes['A']->id])->assertNoContent();
        $this->assertNull(DB::table('schedules')->where('id', $lessons['A'])->value('cancelled_at'));
        $this->assertNotNull(DB::table('schedules')->where('id', $lessons['B'])->value('cancelled_at'));
        $this->assertSame(240, $classes['A']->subjects()->where('name', 'Mathematics')->value('required_weekly_minutes'));
        $this->assertSame(0, $classes['A']->subjects()->where('name', 'Chinese')->value('required_weekly_minutes'));
        $this->assertSame(1, \App\Models\Schedule::where('school_class_id', $classes['A']->id)->count());

        // Older schedules may reference a shared subject from another class.
        $sharedMathId = $classes['A']->subjects()->where('name', 'Mathematics')->value('id');
        DB::table('schedules')->where('school_class_id', $classes['B']->id)->where('starts_at', '07:00')
            ->update(['subject_id' => $sharedMathId]);
        DB::table('schedule_follow_changes')->where('school_class_id', $classes['B']->id)->delete();
        $this->postJson(route('timetables.schedule-settings.restore-hours'), ['academic_year' => $year, 'confirm' => true])->assertOk();
        $this->postJson($restore, ['academic_year' => $year, 'class' => $classes['B']->id])->assertNoContent();
        $this->assertNull(DB::table('schedules')->where('id', $lessons['B'])->value('cancelled_at'));
        $this->assertSame(240, $classes['B']->subjects()->where('name', 'Mathematics')->value('required_weekly_minutes'));
    }

    public function test_class_hour_transfer_splits_the_selected_block_and_preserves_twenty_hours(): void
    {
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $class = SchoolClass::create(['name' => 'Grade 10', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        app(\App\Services\KhmerCurriculumService::class)->configure($class);
        $english = $class->subjects()->where('name', 'English')->firstOrFail();
        $biology = $class->subjects()->where('name', 'Biology')->firstOrFail();
        $params = ['academic_year' => '2026-2027', 'class' => $class->id];
        $lesson = DB::table('schedules')->insertGetId([
            'school_class_id' => $class->id, 'subject_id' => $english->id, 'academic_year' => $params['academic_year'],
            'day' => 'Friday', 'starts_at' => '09:00', 'ends_at' => '11:00', 'room' => '10A',
        ]);
        $slot = "$lesson-$english->id-10:00";
        $this->get(route('timetables.class-records', $params))->assertOk()->assertSee('data-class-transfer', false)->assertSee($slot);
        $url = route('timetables.class-transfer');
        $data = $params + ['slot' => $slot, 'subject' => $biology->id];
        $this->postJson($url, ['subject' => $english->id] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertNoContent();
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertEquals(60, $english->refresh()->required_weekly_minutes);
        $this->assertEquals(120, $biology->refresh()->required_weekly_minutes);
        $this->assertEquals(1200, $class->subjects()->sum('required_weekly_minutes'));
        $this->assertDatabaseHas('schedules', ['starts_at' => '10:00', 'subject_id' => $biology->id, 'cancelled_at' => null]);
        $this->assertDatabaseHas('schedules', ['ends_at' => '10:00', 'subject_id' => $english->id, 'cancelled_at' => null]);
        $change = DB::table('schedule_follow_changes')->where('school_class_id', $class->id)->sole();
        $snapshot = json_decode($change->snapshot, true);
        $deadline = now()->setTimestamp($snapshot['changed_at'] + 86400);
        $this->travelTo($deadline->copy()->subSecond(), function () use ($params, $change, $deadline) {
            $this->get(route('timetables.class-records', $params))->assertOk()
                ->assertSee('data-can-restore-follow="'.$change->id.'"', false)
                ->assertSee('Until '.$deadline->format('d M, g:i:s A'))
                ->assertSee('data-undo-remaining="1000"', false);
        });
        $this->travelTo($deadline, function () use ($params, $change, $biology, $snapshot) {
            $this->get(route('timetables.class-records', $params))->assertOk()->assertDontSee('data-can-restore-follow', false);
            $this->postJson(route('timetables.schedule-settings.restore-follow'), $params + ['step' => (string) $change->id])
                ->assertUnprocessable()->assertJsonValidationErrors('class');
            $this->assertEquals(120, $biology->refresh()->required_weekly_minutes);
            $this->assertDatabaseHas('schedules', ['starts_at' => '10:00', 'subject_id' => $biology->id, 'cancelled_at' => null]);
            unset($snapshot['changed_at']);
            DB::table('schedule_follow_changes')->where('id', $change->id)->update(['snapshot' => json_encode($snapshot)]);
            $this->get(route('timetables.class-records', $params))->assertOk()->assertDontSee('data-can-restore-follow', false);
        });
        app(\App\Services\ScheduleSubjectHours::class)->restoreFollow($params['academic_year'], $class);
        $this->assertEquals(120, $english->refresh()->required_weekly_minutes);
        $this->assertDatabaseHas('schedules', ['id' => $lesson, 'cancelled_at' => null]);
    }

    public function test_replace_uses_the_selected_english_period(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon']);
        app(\App\Services\KhmerCurriculumService::class)->configure($class);
        $english = $class->subjects()->where('name', 'English')->firstOrFail();
        foreach (['Monday', 'Tuesday', 'Thursday'] as $day) {
            $lessons[$day] = DB::table('schedules')->insertGetId([
                'school_class_id' => $class->id, 'subject_id' => $english->id, 'academic_year' => $year,
                'day' => $day, 'starts_at' => '14:00', 'ends_at' => '15:00', 'room' => '7A',
            ]);
        }
        $this->post(route('timetables.schedule-settings.subjects.store'), ['academic_year' => $year, 'name' => 'Chinese'])->assertOk();
        $this->postJson(route('timetables.schedule-settings.save-hours'), [
            'academic_year' => $year,
            'transfers' => [['group' => '7:', 'donor' => 'English', 'name' => 'Chinese']],
        ])->assertNoContent();
        $page = $this->get(route('timetables.class-records', ['academic_year' => $year, 'class' => $class->id]))->assertOk();
        $this->assertSame(3, substr_count($page->getContent(), 'Replace with Chinese'));

        $this->postJson(route('timetables.schedule-settings.follow'), [
            'academic_year' => $year, 'group' => '7:', 'section' => 'A',
            'lesson' => $lessons['Thursday'], 'recipient' => 'Chinese', 'starts_at' => '14:00',
        ])->assertNoContent();

        $active = \App\Models\Schedule::where('school_class_id', $class->id)
            ->with('subject')->get()->pluck('subject.name', 'day');
        $this->assertSame('Chinese', $active['Thursday']);
        $this->assertSame('English', $active['Monday']);
        $this->assertSame('English', $active['Tuesday']);
        $this->assertSame(120, $english->refresh()->required_weekly_minutes);

        $catalogTeacher = User::factory()->create(['role' => 'teacher', 'name' => 'Catalog Teacher']);
        $chinese = $class->subjects()->where('name', 'Chinese')->firstOrFail();
        DB::table('subjects')->where('id', $chinese->id)->update(['teacher_id' => $catalogTeacher->id]);
        $recordsUrl = route('timetables.class-records', ['academic_year' => $year, 'class' => $class->id]);
        $this->get($recordsUrl)->assertOk()->assertSee('Unassigned · 7A')->assertDontSee($catalogTeacher->name)
            ->assertSee('class="class-record-week-time" style="grid-area: 3 / 1">14:00–15:00', false)
            ->assertSee('class="class-record-week-heading" style="grid-area: 1 / 2">Monday', false)
            ->assertSee('class="class-record-lesson" style="grid-area: 3 / 2 / 4"', false)
            ->assertViewHas('weeklyTeacherCount', 0)
            ->assertViewHas('weeklySubjects', fn ($subjects) => $subjects->get($chinese->id)['teachers'] === []);
        \App\Models\Schedule::where('school_class_id', $class->id)->where('subject_id', $chinese->id)
            ->update(['teacher_id' => $catalogTeacher->id]);
        $this->get($recordsUrl)->assertOk()->assertSee($catalogTeacher->name)
            ->assertViewHas('weeklyTeacherCount', 1)
            ->assertViewHas('weeklySubjects', fn ($subjects) => $subjects->get($chinese->id)['teachers'] === [$catalogTeacher->name]);

        $this->postJson(route('timetables.schedule-settings.restore-hours'), [
            'academic_year' => $year, 'confirm' => true,
        ])->assertOk();
        $this->assertSame(180, $english->refresh()->required_weekly_minutes);
        $this->postJson(route('timetables.schedule-settings.restore-follow'), [
            'academic_year' => $year, 'class' => $class->id,
        ])->assertNoContent();
        $this->assertSame(180, $english->refresh()->required_weekly_minutes);
        $this->assertNull(DB::table('schedules')->where('id', $lessons['Thursday'])->value('cancelled_at'));
        $this->assertSame(0, $class->subjects()->where('name', 'Chinese')->value('required_weekly_minutes'));
    }

    public function test_grade_can_transfer_an_hour_from_math_to_a_new_or_existing_subject(): void
    {
        $profile = CurriculumProfile::create(['program' => 'Khmer', 'grade' => 7, 'stream' => '']);
        $profile->requirements()->createMany([
            ['name' => 'Mathematics', 'weekly_minutes' => 240, 'lesson_minutes' => 120, 'position' => 1],
            ['name' => 'English', 'weekly_minutes' => 960, 'lesson_minutes' => 60, 'position' => 2],
        ]);
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $url = route('timetables.schedule-settings.transfer-hour');
        $params = ['academic_year' => '2026-2027', 'grade' => 7, 'name' => 'Digital Art'];
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson($url, $params + ['donor' => 'Mathematics'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->post(route('timetables.schedule-settings.subjects.store'), $params)->assertOk()
            ->assertSee('Digital Art, available to add')
            ->assertSee('Mathematics, already in this grade');
        $this->post($url, $params + ['donor' => 'Mathematics'])->assertOk()
            ->assertSee('Digital Art, already in this grade')
            ->assertSeeInOrder(['Grade 7', '<strong>1 h</strong>', '<li>Digital Art</li>', '<strong>3 h</strong>', '<li>Mathematics</li>'], false);

        $math = $class->subjects()->where('name', 'Mathematics')->firstOrFail();
        $this->assertSame(180, (int) $math->required_weekly_minutes);
        $this->assertSame(60, KhmerLessonDuration::minutes($math));
        $this->post($url, $params + ['donor' => 'English'])->assertOk()
            ->assertSeeInOrder(['Grade 7', '<strong>2 h</strong>', '<li>Digital Art</li>'], false);
        $this->assertSame(1200, (int) $profile->requirements()->sum('weekly_minutes'));
        $this->assertSame(120, (int) $class->subjects()->where('name', 'Digital Art')->value('required_weekly_minutes'));
        $this->postJson($url, $params + ['donor' => 'Digital Art'])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_khmer_catalog_removal_protects_assigned_subjects_and_removes_unused_selections_together(): void
    {
        $profile = CurriculumProfile::updateOrCreate(['program' => 'Khmer', 'grade' => 10, 'stream' => '']);
        $profile->requirements()->create(['name' => 'English', 'weekly_minutes' => 120, 'lesson_minutes' => 60, 'position' => 1]);
        foreach (['English', 'Digital Art', 'Drama', 'Music'] as $name) {
            DB::table('schedule_catalog_subjects')->insert(['name' => $name, 'name_key' => strtolower($name)]);
        }
        $url = route('timetables.schedule-settings.subjects.remove');
        $params = ['academic_year' => '2026-2027'];
        $selected = $params + ['names' => ['Digital Art', 'Drama']];
        $this->actingAs(User::factory()->create(['role' => 'teacher']))->postJson($url, $selected)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->get(route('timetables.schedule-settings', $params))->assertOk()
            ->assertSee('Remove subject')->assertSee('data-select-unused')->assertSee('value="English" disabled', false);
        $this->postJson($url, $params + ['names' => ['Digital Art', 'English']])->assertJsonValidationErrors('names');
        $this->assertDatabaseCount('schedule_catalog_subjects', 4);
        $this->postJson($url, $selected)->assertOk()->assertDontSee('Digital Art')->assertDontSee('Drama')->assertSee('Music');
        $this->assertDatabaseCount('schedule_catalog_subjects', 2);
        $this->assertDatabaseHas('schedule_catalog_subjects', ['name' => 'English']);
    }

    public function test_administrator_can_add_a_catalog_subject_without_assigning_it_to_a_grade(): void
    {
        $params = ['academic_year' => '2026-2027'];
        $store = route('timetables.schedule-settings.subjects.store');
        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->postJson($store, $params + ['name' => 'Digital Art'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->post($store, $params + ['name' => 'Digital   Art'])->assertOk()
            ->assertSeeInOrder(['All subjects', '(1)', 'Digital Art', 'Grade 7']);

        $this->postJson($store, $params + ['name' => 'digital art'])->assertUnprocessable()
            ->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('schedule_catalog_subjects', 1);
        $this->assertDatabaseCount('subjects', 0);
        $this->get(route('timetables.schedule-settings', $params))->assertOk()
            ->assertSeeInOrder(['All subjects', '(1)', 'Digital Art', 'Grade 7']);
    }

    public function test_schedule_settings_combines_sections_and_shows_unscheduled_curriculum_subjects(): void
    {
        $profile = CurriculumProfile::updateOrCreate(['program' => 'Khmer', 'grade' => 10, 'stream' => '']);
        $profile->requirements()->updateOrCreate(['name' => 'English'], ['weekly_minutes' => 120, 'lesson_minutes' => 60, 'position' => 1]);

        foreach (['A', 'B'] as $section) {
            $class = SchoolClass::create([
                'name' => 'Grade 10', 'section' => $section, 'program' => 'Khmer', 'session' => 'Morning',
            ]);
            $subject = Subject::create([
                'name' => 'Khmer Literature', 'code' => 'SETTINGS-'.$section, 'school_class_id' => $class->id, 'required_weekly_minutes' => 240,
            ]);
            Subject::create([
                'name' => 'Legacy Music', 'code' => 'SETTINGS-MUSIC-'.$section, 'school_class_id' => $class->id, 'required_weekly_minutes' => 0,
            ]);
            DB::table('schedules')->insert([
                'school_class_id' => $class->id, 'subject_id' => $subject->id, 'day' => 'Monday',
                'starts_at' => '07:00', 'ends_at' => $section === 'A' ? '11:00' : '10:12', 'room' => '10'.$section,
                'academic_year' => '2026-2027',
            ]);
        }

        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->get(route('timetables.schedule-settings', ['academic_year' => '2026-2027']))
            ->assertOk()
            ->assertSeeInOrder(['All subjects', '(3)', 'English', 'Khmer Literature', 'Legacy Music', 'Grade 7'])
            ->assertSeeInOrder(['Grade 7', 'Grade 8', 'Grade 9', 'Grade 10', '<strong>2 h</strong>', '<li>English</li>', '<strong>4 h</strong>', '<li>Khmer Literature</li>', 'Grade 11', 'Grade 12'], false)
            ->assertSee(ClassGroup::STREAMS['science'])
            ->assertSee(ClassGroup::STREAMS['social_science'])
            ->assertDontSee('Grade 10 A')
            ->assertDontSee('Grade 10 B');
    }
}
