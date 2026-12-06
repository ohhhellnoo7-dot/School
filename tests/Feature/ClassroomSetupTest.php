<?php

namespace Tests\Feature;

use App\Models\{Building, ClassGroup, ClassSession, Classroom, Schedule, SchoolClass, Subject, User};
use App\Services\TeacherManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassroomSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_account_session_program_appears_in_schedule_only_after_a_class_lesson_is_saved(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-05'));
        $f = $this->fixture('Japan', 'Evening');
        $teacher = $f['teacher'];
        \App\Models\Program::updateOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $period = null;
        foreach (['17:30' => '18:30', '18:30' => '19:30', '19:30' => '20:30'] as $start => $end) {
            $period = \App\Models\EveningStudyPeriod::firstOrCreate(
                ['program' => 'Japan', 'starts_at' => $start, 'ends_at' => $end],
                ['label' => 'Japanese evening'],
            );
        }
        $teacher->update(['program' => 'Khmer']);
        $khmerClass = SchoolClass::create(['name' => 'Khmer Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        Subject::create(['name' => 'History', 'code' => 'KH-HISTORY', 'school_class_id' => $khmerClass->id]);
        app(TeacherManagementService::class)->saveProfile($teacher, ['History'], 1200, [
            ['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false],
        ]);
        $editUrl = route('modules.edit', ['users', $teacher->id]);
        $this->get($editUrl)->assertOk()->assertSeeInOrder(['Morning', 'Busy', 'Afternoon', 'Free'])
            ->assertSee('Khmer (current)')->assertSee('Evening 3');
        $this->put(route('modules.update', ['users', $teacher->id]), [
            'name' => $teacher->name, 'email' => $teacher->email, 'role' => 'teacher',
            'teacher_session_programs' => ['Morning' => 'Khmer', 'Afternoon' => 'English', 'evening_3' => 'Japan'],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($period->id, $teacher->fresh()->teacher_session_programs['evening_3']['period']);
        $this->get($editUrl)->assertOk()->assertSee('data-session-program-label >Japan</small>', false);
        $this->put(route('teacher-management.update', $teacher), [
            'name' => $teacher->name, 'email' => $teacher->email, 'gender' => 'other', 'program' => 'Khmer', 'status' => 'active',
            'subject1' => 'History', 'working_sessions' => 'Morning', 'weekly_hours' => 20,
            'update_secondary_qualifications' => 1, 'secondary_qualifications' => ['Japan' => [$f['subject']->name]],
        ])->assertSessionHasNoErrors();
        $schedule = route('teachers.schedule', $teacher);
        $this->get($schedule)->assertOk()->assertViewHas('lessons', fn ($lessons) => $lessons->isEmpty())
            ->assertViewHas('programs', []);

        $data = $this->data($f);
        $data['class_teacher_id'] = $teacher->id;
        $data['evening_period'] = $period->id;
        $data['slots'][0]['starts_at'] = '19:30';
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors();
        $this->get($schedule)->assertOk()->assertViewHas('programs', ['Japan'])
            ->assertViewHas('lessons', fn ($lessons) => $lessons->count() === 1 && $lessons->first()->teacher_id === $teacher->id);
        $attendance = app(\App\Services\TeacherScanAttendance::class);
        $this->assertFalse($attendance->sessions($teacher->fresh(), '2026-11-30')->has('Evening'));
        $evening = $attendance->sessions($teacher->fresh(), '2026-12-07')->get('Evening');
        $this->assertSame('19:30', $evening['start']->format('H:i'));
        $this->assertSame('20:30', $evening['end']->format('H:i'));
        $this->get(route('employee-salaries.teacher-reports', ['program' => 'Japan', 'session' => 'Evening']))
            ->assertOk()->assertSee($teacher->name);
        $this->get(route('employee-salaries.show', $teacher))->assertOk()
            ->assertSee('The current timetable includes 0 daytime and 1 evening sessions.');
    }

    public function test_japan_class_can_have_different_teachers_in_separate_evening_periods(): void
    {
        $f = $this->fixture('Japan', 'Evening');
        \App\Models\Program::updateOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $first = \App\Models\EveningStudyPeriod::firstOrCreate(['program' => 'Japan', 'starts_at' => '17:30', 'ends_at' => '18:30'], ['label' => 'Evening 1']);
        $second = \App\Models\EveningStudyPeriod::firstOrCreate(['program' => 'Japan', 'starts_at' => '18:30', 'ends_at' => '19:30'], ['label' => 'Evening 2']);
        $data = $this->data($f);
        $data['class_teacher_id'] = $f['teacher']->id;
        $data['evening_period'] = $first->id;
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors();
        $room = Classroom::where('room_number', 'NEW1')->sole();
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Japan', 'status' => 'active']);
        app(TeacherManagementService::class)->saveProfile($teacher, [$f['subject']->name], 1200, []);
        $data['existing_classroom_id'] = $room->id;
        $data['class_teacher_id'] = $teacher->id;
        $data['evening_period'] = $second->id;
        $data['slots'][0]['starts_at'] = '18:30';
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('schedules', ['school_class_id' => $f['class']->id, 'teacher_id' => $f['teacher']->id, 'starts_at' => '17:30']);
        $this->assertDatabaseHas('schedules', ['school_class_id' => $f['class']->id, 'teacher_id' => $teacher->id, 'starts_at' => '18:30']);
        $this->assertSame($f['teacher']->id, $f['class']->fresh()->teacher_id);
        $data['evening_period'] = $first->id;
        $data['slots'][0]['starts_at'] = '17:30';
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
    }

    public function test_japan_teacher_can_add_evening_two_work_without_losing_evening_one(): void
    {
        $f = $this->fixture('Japan', 'Evening');
        \App\Models\Program::updateOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $period = \App\Models\EveningStudyPeriod::firstOrCreate(['program' => 'Japan', 'starts_at' => '18:30', 'ends_at' => '19:30'], ['label' => 'Evening 2']);
        app(TeacherManagementService::class)->saveProfile($f['teacher'], [$f['subject']->name], 1200, [
            ['weekday' => 'Monday', 'start_time' => '17:30', 'end_time' => '18:30', 'unavailable' => false],
        ]);
        $otherGroup = ClassGroup::create(['name' => 'Evening one class', 'program' => 'Japan', 'grade' => 8, 'section' => 'B', 'status' => 'active']);
        SchoolClass::create(['name' => 'Evening one class', 'section' => 'B', 'program' => 'Japan', 'session' => 'Evening', 'class_group_id' => $otherGroup->id, 'teacher_id' => $f['teacher']->id]);
        $query = ['school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id, 'class_teacher_id' => $f['teacher']->id,
            'day' => 'Monday', 'starts_at' => '18:30', 'ends_at' => '19:30', 'academic_year' => '2026-2027'];
        $this->getJson(route('classrooms.setup-options', $query))->assertOk()->assertJsonPath('teachers.0.available', true);
        $this->assertFalse(app(TeacherManagementService::class)->onDuty($f['teacher'], 'Monday', '18:30', '19:30'));
        $data = $this->data($f);
        $data['class_teacher_id'] = $f['teacher']->id;
        $data['evening_period'] = $period->id;
        $data['slots'][0]['starts_at'] = '18:30';
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue(app(TeacherManagementService::class)->onDuty($f['teacher'], 'Monday', '18:30', '19:30'));
        $this->assertTrue(app(TeacherManagementService::class)->onDuty($f['teacher'], 'Monday', '17:30', '18:30'));
        \Illuminate\Support\Facades\DB::table('teacher_working_periods')->insert([
            'teacher_id' => $f['teacher']->id, 'weekday' => 'Tuesday', 'start_time' => '18:30', 'end_time' => '19:30', 'unavailable' => true,
        ]);
        $query['day'] = 'Tuesday';
        $this->getJson(route('classrooms.setup-options', $query))->assertOk()->assertJsonPath('teachers.0.available', false);
    }

    public function test_existing_classroom_selection_saves_lessons_without_new_room_details(): void
    {
        $f = $this->fixture();
        $room = Classroom::create(['room_number' => 'SHARED', 'name' => 'Existing room', 'building' => 'A', 'capacity' => 40, 'status' => 'active']);
        $data = $this->data($f);
        foreach (['room_number', 'name', 'building', 'capacity', 'status'] as $field) unset($data[$field]);
        $data['existing_classroom_id'] = $room->id;
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect(route('classrooms.show', $room));
        $this->assertDatabaseCount('classrooms', 1);
        $this->assertDatabaseHas('classrooms', ['id' => $room->id, 'name' => 'Existing room', 'room_number' => 'SHARED']);
        $this->assertDatabaseHas('schedules', ['classroom_id' => $room->id, 'school_class_id' => $f['class']->id]);
    }

    public function test_missing_japan_evening_times_are_added_without_changing_custom_times(): void
    {
        $this->fixture('Japan', 'Evening');
        \App\Models\Program::updateOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        \App\Models\EveningStudyPeriod::where('program', 'Japan')->delete();
        $migration = require database_path('migrations/2026_11_13_000001_add_missing_program_evening_periods.php');
        $migration->up();
        $migration->up();
        $periods = \App\Models\EveningStudyPeriod::options('Japan');
        $this->assertCount(2, $periods);
        $this->assertSame(['17:30', '18:30'], array_column($periods, 'starts_at'));
        $this->assertSame(['18:30', '19:30'], array_column($periods, 'ends_at'));
        $this->get(route('classrooms.create'))->assertOk()->assertViewHas('eveningStudyPeriods', fn ($items) => $items['Japan']->count() === 2);
        \App\Models\EveningStudyPeriod::where('program', 'Japan')->delete();
        \App\Models\EveningStudyPeriod::create(['program' => 'Japan', 'label' => 'Custom time', 'starts_at' => '20:00', 'ends_at' => '21:00']);
        $migration->up();
        $this->assertSame(['20:00'], array_column(\App\Models\EveningStudyPeriod::options('Japan'), 'starts_at'));
    }

    public function test_admin_can_add_a_third_evening_time_and_schedule_a_class_in_it(): void
    {
        $f = $this->fixture('Chinese', 'Evening');
        $response = $this->postJson(route('evening-study-periods.store'), ['program' => 'Chinese', 'label' => 'Evening 3', 'starts_at' => '19:30', 'ends_at' => '20:30'])->assertCreated();
        $id = $response->json('id');
        $this->assertDatabaseHas('evening_study_periods', ['id' => $id, 'program' => 'Chinese', 'label' => 'Evening 3']);
        app(TeacherManagementService::class)->saveProfile($f['teacher'], [$f['subject']->name], 1200, [
            ['weekday' => 'Monday', 'start_time' => '19:30', 'end_time' => '20:30', 'unavailable' => false],
        ]);
        $data = $this->data($f);
        $data['evening_period'] = $id;
        $data['slots'][0]['starts_at'] = '19:30';
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('schedules', ['school_class_id' => $f['class']->id, 'starts_at' => '19:30', 'ends_at' => '20:30']);
        $room = Classroom::where('room_number', 'NEW1')->sole();
        $this->get(route('classrooms.show', ['classroom' => $room, 'program' => 'Chinese', 'session' => 'Evening', 'evening_period' => $id, 'date' => '2026-11-02']))
            ->assertOk()->assertSee('Evening 3')->assertSee('7:30 PM')->assertViewHas('attendanceClasses', fn ($classes) => $classes->modelKeys() === [$f['class']->id]);
    }

    public function test_evening_times_reject_overlap_invalid_duration_and_unauthorized_users(): void
    {
        $this->fixture('Chinese', 'Evening');
        $data = ['program' => 'Chinese', 'label' => 'Extra', 'starts_at' => '18:00', 'ends_at' => '19:00'];
        $this->postJson(route('evening-study-periods.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('starts_at');
        $data['starts_at'] = '20:00'; $data['ends_at'] = '19:00';
        $this->postJson(route('evening-study-periods.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $data['ends_at'] = '20:30';
        $this->postJson(route('evening-study-periods.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('ends_at');
        $this->actingAs(User::factory()->create(['role' => 'teacher']))->postJson(route('evening-study-periods.store'), $data)->assertForbidden();
    }

    public function test_evening_times_are_scoped_to_their_program(): void
    {
        $f = $this->fixture('Chinese', 'Evening');
        \App\Models\Program::firstOrCreate(['name' => 'English'], ['sessions' => ['Evening']]);
        $id = $this->postJson(route('evening-study-periods.store'), ['program' => 'English', 'label' => 'English late class', 'starts_at' => '20:00', 'ends_at' => '21:00'])->assertCreated()->json('id');
        $data = $this->data($f); $data['evening_period'] = $id;
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $this->assertArrayNotHasKey($id, \App\Models\EveningStudyPeriod::options('Chinese'));
        $this->assertArrayHasKey($id, \App\Models\EveningStudyPeriod::options('English'));
    }

    public function test_english_teacher_can_teach_different_evening_periods(): void
    {
        $f = $this->fixture('English', 'Evening');
        foreach ([['17:30', '18:30'], ['18:30', '19:30']] as $index => [$start, $end]) {
            \App\Models\EveningStudyPeriod::firstOrCreate(['program' => 'English', 'starts_at' => $start, 'ends_at' => $end], ['label' => 'Time '.$index]);
        }
        $room = Classroom::create(['room_number' => 'ENG1', 'name' => 'English room', 'building' => 'A', 'capacity' => 40, 'status' => 'active']);
        $existing = new Schedule(['school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id, 'teacher_id' => $f['teacher']->id, 'classroom_id' => $room->id, 'room' => 'ENG1', 'day' => 'Monday', 'starts_at' => '17:30', 'ends_at' => '18:30', 'entry_type' => 'academic', 'academic_year' => '2026-2027']);
        $existing->saveQuietly();
        $other = SchoolClass::create(['name' => 'Other English class', 'section' => 'B', 'program' => 'English', 'session' => 'Evening', 'class_group_id' => $f['class']->class_group_id]);
        $lesson = new Schedule(['teacher_id' => $f['teacher']->id, 'classroom_id' => $room->id, 'day' => 'Monday', 'starts_at' => '18:30', 'ends_at' => '19:30', 'academic_year' => '2026-2027']);
        app(TeacherManagementService::class)->validateEnglishSession($f['teacher'], $lesson, $other);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $lesson->starts_at = '17:30'; $lesson->ends_at = '18:30';
        app(TeacherManagementService::class)->validateEnglishSession($f['teacher'], $lesson, $other);
    }

    public function test_inline_section_picker_supports_section_z(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson(route('class-groups.store'), [
            'name' => 'Grade 7 Z', 'program' => 'Khmer', 'grade' => 7, 'section' => 'Z',
            'capacity' => 30, 'status' => 'active', 'curriculum' => 'History',
        ])->assertCreated();
        $this->assertDatabaseHas('class_groups', ['program' => 'Khmer', 'grade' => 7, 'section' => 'Z']);
        $this->get(route('classrooms.create'))->assertOk()->assertSee('data-section-picker', false)
            ->assertSee('type="radio" name="section" value="Z"', false);
    }

    public function test_senior_grades_save_the_selected_stream_and_display_it_in_planner(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        foreach ([11 => 'science', 12 => 'social_science'] as $grade => $stream) {
            $data = ['name' => 'Senior '.$grade, 'program' => 'Khmer', 'grade' => $grade, 'section' => 'Z', 'capacity' => 30, 'status' => 'active', 'curriculum' => 'History'];
            $this->postJson(route('class-groups.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('stream');
            $this->postJson(route('class-groups.store'), $data + ['stream' => $stream])->assertCreated();
            $group = ClassGroup::where('name', 'Senior '.$grade)->sole();
            $this->assertSame($stream, $group->stream);
            $this->assertStringContainsString(ClassGroup::STREAMS[$stream], $group->display_name);
            $this->get(route('classrooms.create'))->assertOk()->assertSee(ClassGroup::STREAMS[$stream]);
        }
        $this->postJson(route('class-groups.store'), ['name' => 'Junior', 'program' => 'Khmer', 'grade' => 10, 'section' => 'Z', 'capacity' => 30, 'status' => 'active', 'stream' => 'science'])->assertCreated();
        $this->assertNull(ClassGroup::where('name', 'Junior')->sole()->stream);
    }

    public function test_khmer_senior_sections_assign_the_correct_stream(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        foreach ([11, 12] as $grade) {
            foreach (['A', 'B', 'C', 'D', 'E'] as $section) {
                $expected = in_array($section, ['A', 'B', 'C'], true) ? 'social_science' : 'science';
                $this->postJson(route('class-groups.store'), [
                    'name' => 'Grade '.$grade.' '.$section, 'program' => 'Khmer', 'grade' => $grade, 'section' => $section,
                    'capacity' => 30, 'status' => 'active',
                ])->assertCreated();
                $group = ClassGroup::where('program', 'Khmer')->where('grade', $grade)->where('section', $section)->sole();
                $this->assertSame($expected, $group->stream);
                $this->assertStringContainsString(ClassGroup::STREAMS[$expected], $group->schoolClasses()->firstOrFail()->label);
            }
        }
    }

    public function test_planner_only_lists_active_student_classes_including_empty_classes(): void
    {
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $f = $this->fixture('Japan', 'Evening');
        $legacy = SchoolClass::create(['name' => 'C01', 'section' => '', 'program' => 'Japan', 'session' => 'Evening']);
        $inactiveGroup = ClassGroup::create(['name' => 'Inactive class', 'program' => 'Japan', 'grade' => 8, 'status' => 'inactive']);
        SchoolClass::create(['name' => 'Inactive class', 'section' => '', 'program' => 'Japan', 'session' => 'Evening', 'class_group_id' => $inactiveGroup->id]);

        $classes = app(\App\Services\ClassroomSetupService::class)->formData()['plannerClasses'];
        $this->assertSame([$f['class']->id], $classes->pluck('id')->all());
        $this->assertDatabaseCount('students', 0);
        $this->get(route('classrooms.create'))->assertOk()->assertViewHas('plannerClasses', fn ($classes) => $classes->pluck('id')->all() === [$f['class']->id]);

        $data = $this->data($f);
        $data['school_class_id'] = $legacy->id;
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
    }

    public function test_planner_lists_all_buildings_and_room_commitments_across_programs(): void
    {
        $f = $this->fixture();
        Building::firstOrCreate(['code' => 'A'], ['name' => 'Building A']);
        Building::firstOrCreate(['code' => 'EMPTY'], ['name' => 'Empty building']);
        $room = Classroom::create(['room_number' => 'AVAILABLE', 'name' => 'Shared room', 'building' => 'A', 'capacity' => 40, 'status' => 'active']);
        $data = $this->data($f);
        $data['room_number'] = 'BUSY';
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors();
        $this->get(route('classrooms.create'))->assertOk()
            ->assertSee('Empty building')->assertSee('data-availability-classroom', false)->assertDontSee('Classrooms by building')
            ->assertViewHas('plannerRooms', function ($rooms) use ($room) {
                $this->assertCount(0, $rooms->firstWhere('id', $room->id)['commitments']);
                $busy = $rooms->firstWhere('number', 'BUSY');
                $this->assertSame('Monday', $busy['commitments'][0]['day']);
                $this->assertSame('07:00', $busy['commitments'][0]['start']);
                $this->assertSame('2026-2027', $busy['commitments'][0]['year']);
                $this->assertStringContainsString('Khmer', $busy['commitments'][0]['label']);
                return true;
            });
    }

    private function fixture(string $program = 'Khmer', string $session = 'Morning'): array
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => $program, 'status' => 'active']);
        [$start, $end] = match ($session) {
            'Morning' => ['07:00', '11:00'], 'Afternoon' => ['13:00', '17:00'], default => ['17:30', '19:30'],
        };
        $group = ClassGroup::firstOrCreate(['grade' => 7, 'section' => 'A', 'program' => $program], ['name' => 'Grade 7', 'status' => 'active']);
        ClassSession::create(['class_group_id' => $group->id, 'session' => $session, 'starts_at' => $start, 'ends_at' => $end]);
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => $program, 'session' => $session, 'class_group_id' => $group->id]);
        $subject = Subject::create(['name' => $program === 'Khmer' ? 'History' : $program, 'code' => uniqid('SUB'), 'school_class_id' => $class->id, 'lesson_minutes' => 60]);
        app(TeacherManagementService::class)->saveProfile($teacher, [$subject->name], 1200, [
            ['weekday' => 'Monday', 'start_time' => $start, 'end_time' => $end, 'unavailable' => false],
        ]);
        $this->actingAs($admin);
        return compact('admin', 'teacher', 'class', 'subject', 'start', 'end');
    }

    private function data(array $f): array
    {
        return ['room_number' => 'NEW1', 'name' => 'New Room', 'building' => 'A', 'capacity' => 40, 'status' => 'active',
            'plan_enabled' => 1, 'program' => $f['class']->program, 'session' => $f['class']->session,
            'school_class_id' => $f['class']->id, 'day' => 'Monday', 'academic_year' => '2026-2027',
            'slots' => [['starts_at' => $f['start'], 'subject_id' => $f['subject']->id, 'teacher_id' => $f['teacher']->id]]];
    }

    public function test_awaiting_setup_card_can_delete_only_its_unused_session(): void
    {
        $f = $this->fixture();
        $morning = ClassSession::where('class_group_id', $f['class']->class_group_id)->sole();
        $afternoon = ClassSession::create([
            'class_group_id' => $morning->class_group_id, 'session' => 'Afternoon', 'starts_at' => '13:00', 'ends_at' => '17:00',
        ]);
        $index = route('classrooms.index');
        $deleteMorning = route('classrooms.pending.destroy', $morning);
        $this->get($index)->assertOk()->assertSee($deleteMorning, false)->assertSee('Delete classroom');
        $this->actingAs($f['teacher'])->delete($deleteMorning)->assertForbidden();
        $this->actingAs($f['admin'])->from($index)->delete($deleteMorning)
            ->assertRedirect($index)->assertSessionHasNoErrors();
        $this->assertModelMissing($morning);
        $this->assertModelExists($afternoon);
        $this->assertModelExists($f['class']);

        $f['class']->update(['session' => 'Afternoon', 'teacher_id' => $f['teacher']->id]);
        $this->from($index)->delete(route('classrooms.pending.destroy', $afternoon))->assertSessionHasErrors('class_session');
        $this->assertModelExists($afternoon);
    }

    public function test_weekday_teacher_can_add_weekend_work_with_a_separate_teaching_limit(): void
    {
        $f = $this->fixture('English');
        $f['subject']->update(['required_weekly_minutes' => 60]);
        app(TeacherManagementService::class)->saveProfile($f['teacher'], [$f['subject']->name], 60, [
            ['weekday' => 'Monday', 'start_time' => $f['start'], 'end_time' => $f['end'], 'unavailable' => false],
            ['weekday' => 'Sunday', 'start_time' => $f['start'], 'end_time' => $f['end'], 'unavailable' => true],
        ]);
        $data = $this->data($f);
        $this->post(route('classrooms.store'), array_replace($data, ['room_number' => 'WEEKDAY']))
            ->assertSessionHasNoErrors();
        $query = ['school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id,
            'day' => 'Saturday', 'starts_at' => $f['start'], 'ends_at' => '08:00', 'academic_year' => $data['academic_year']];
        $this->getJson(route('classrooms.setup-options', $query))->assertOk()->assertJsonPath('teachers.0.available', true);
        $this->getJson(route('classrooms.setup-options', array_replace($query, ['day' => 'Sunday'])))
            ->assertOk()->assertJsonPath('teachers.0.reasons', ['Outside working hours or unavailable']);
        $data['day'] = 'Saturday';
        $data['slots'][0]['day'] = 'Saturday';
        $data['class_days'] = 'weekday';
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $data['class_days'] = 'weekend';
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('schedules', ['school_class_id' => $f['class']->id, 'day' => 'Saturday']);
        $periods = app(\App\Services\EmployeeSalaryCalculator::class)->weekendWorkPeriods([$f['teacher']->id]);
        $this->assertSame(60, TeacherManagementService::workingMinutes($periods->get($f['teacher']->id)));
        $this->getJson(route('classrooms.setup-options', array_replace($query, [
            'starts_at' => '08:00', 'ends_at' => '09:00', 'classroom_id' => Classroom::where('room_number', 'NEW1')->sole()->id,
        ])))
            ->assertOk()->assertJsonPath('teachers.0.reasons', ['Weekly teaching limit reached']);
        $data['day'] = $data['slots'][0]['day'] = 'Sunday';
        $data['room_number'] = 'SUNDAY';
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors([
            'slots.0.teacher_id' => '07:00: English has a weekend limit of 1 hours per week. Only 0 hours remain.',
        ]);
    }

    public function test_evening_class_can_save_independent_weekend_study_hours(): void
    {
        $f = $this->fixture('English', 'Evening');
        $f['teacher']->update(['name' => 'Chea Sovann']);
        $f['class']->classGroup->update(['class_days' => 'weekend']);
        $this->get(route('classrooms.index', ['class_days' => 'weekend', 'date' => '2026-11-28']))
            ->assertOk()->assertSee('data-show-with-rooms', false)
            ->assertSee('data-awaiting-class="'.$f['class']->class_group_id.'"', false)
            ->assertSee('Assign room and lessons');
        $subjects = collect([$f['subject']]);
        foreach (['English Reading', 'English Writing', 'English Listening'] as $name) {
            $subjects->push($f['class']->subjects()->create([
                'name' => $name, 'code' => uniqid('SUB'), 'lesson_minutes' => 60, 'required_weekly_minutes' => 0,
            ]));
        }
        app(TeacherManagementService::class)->saveProfile($f['teacher'], $subjects->pluck('name')->all(), 1200, [
            ['weekday' => 'Saturday', 'start_time' => '13:30', 'end_time' => '14:30', 'unavailable' => false],
            ['weekday' => 'Sunday', 'start_time' => '07:00', 'end_time' => '10:00', 'unavailable' => false],
        ]);
        $data = $this->data($f);
        $data['day'] = 'Sunday';
        $data['class_days'] = 'weekend';
        $data['weekend_hours'] = [
            'Saturday' => ['starts_at' => '13:30', 'hours' => 1],
            'Sunday' => ['starts_at' => '07:00', 'hours' => 3],
        ];
        $expected = [['Saturday', '13:30', '14:30'], ['Sunday', '07:00', '08:00'], ['Sunday', '08:00', '09:00'], ['Sunday', '09:00', '10:00']];
        $data['slots'] = $subjects->map(fn ($subject, $index) => [
            'day' => $expected[$index][0], 'starts_at' => $expected[$index][1],
            'subject_id' => $subject->id, 'teacher_id' => $f['teacher']->id,
        ])->all();
        $weekdayTeacher = User::factory()->create(['role' => 'teacher', 'program' => 'English', 'status' => 'active']);
        $weekdayRoom = Classroom::create(['room_number' => 'WEEKDAY', 'name' => 'Weekday room', 'building' => 'A', 'capacity' => 40, 'status' => 'active']);
        \Illuminate\Support\Facades\DB::table('schedules')->insert([
            'school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id, 'teacher_id' => $weekdayTeacher->id,
            'classroom_id' => $weekdayRoom->id, 'room' => 'WEEKDAY', 'day' => 'Monday', 'starts_at' => '17:30', 'ends_at' => '18:30',
            'entry_type' => 'academic', 'academic_year' => '2026-2027',
        ]);

        $invalid = $data;
        $invalid['slots'][3]['starts_at'] = '09:30';
        $this->post(route('classrooms.store'), $invalid)->assertSessionHasErrors('slots');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $this->assertDatabaseCount('schedules', 1);

        $weekendRoom = route('classrooms.index', ['class_days' => 'weekend', 'academic_year' => '2026-2027']);
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect($weekendRoom.'#classroom-view');
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-29 06:55'));
        $this->get($weekendRoom)->assertOk()->assertSee('Chea Sovann')->assertSee('Sunday · 07:00–10:00');
        $sunday = $weekendRoom.'&date=2026-11-29';
        $this->get($sunday)->assertOk()->assertSee('room-teacher-attendance is-unmarked', false);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-29 07:30'));
        $this->get($sunday)->assertOk()->assertSee('room-teacher-attendance is-absent', false);
        $attendance = \App\Models\TeacherAttendance::where('teacher_id', $f['teacher']->id)->whereDate('date', '2026-11-29')->sole();
        $attendance->recorded_by = $f['admin']->id;
        foreach (['present', 'absent', 'late', 'excused'] as $status) {
            $attendance->fill(['status' => $status])->save();
            $this->get($sunday)->assertOk()->assertSee('room-teacher-attendance is-'.$status, false);
            $this->get(route('dashboard', ['date' => '2026-11-29']))->assertOk()
                ->assertViewHas('teacherAttendanceCounts', fn ($counts) => $counts->get($status) === 1)
                ->assertViewHas('teacherAttendanceTotal', 1);
        }
        foreach ($expected as $index => [$day, $start, $end]) {
            $this->assertDatabaseHas('schedules', [
                'subject_id' => $subjects[$index]->id, 'day' => $day, 'starts_at' => $start, 'ends_at' => $end,
            ]);
        }
        $room = Classroom::where('room_number', 'NEW1')->sole();
        $this->get(route('classrooms.show', [
            'classroom' => $room, 'program' => 'English', 'session' => 'Evening', 'date' => '2026-11-29', 'time' => '09:15',
        ]))->assertOk()->assertSee('English Listening');
        $detail = ['classroom' => $room, 'program' => 'English', 'session' => 'Evening', 'date' => '2026-11-28', 'time' => '21:47'];
        $this->get(route('classrooms.show', $detail + ['class_days' => 'weekend']))
            ->assertOk()->assertSee('<th>Saturday</th>', false)->assertSee('<th>Sunday</th>', false)->assertSee('English Listening');
        $this->get(route('classrooms.show', $detail + ['class_days' => 'weekday']))
            ->assertOk()->assertSee('<th>Monday</th>', false)->assertDontSee('English Listening');
        $student = \App\Models\Student::factory()->create(['name' => 'Roster Check Student', 'school_class_id' => $f['class']->id, 'status' => 'active']);
        $this->get(route('classrooms.show', $detail + ['class_days' => 'weekend']))
            ->assertOk()->assertSee($student->name);
        $f['class']->classGroup->update(['class_days' => null]);
        $this->get(route('classrooms.show', $detail + ['class_days' => 'weekend']))
            ->assertOk()->assertSee('English Listening')->assertSee('No students are enrolled in a weekend class for this room.')
            ->assertDontSee($student->name);
        $card = 'data-room-card="'.$room->id.'"';
        $this->get(route('classrooms.index', ['class_days' => 'weekend', 'date' => '2026-11-28', 'time' => '21:47']))
            ->assertOk()->assertSee($card, false)->assertSee('data-weekend-room-schedule', false)
            ->assertSeeInOrder(['Chea Sovann', 'Saturday · 13:30–14:30', 'Sunday · 07:00–10:00'])
            ->assertDontSee('4 scheduled weekend lessons');
        $this->get(route('classrooms.index', ['class_days' => 'weekend', 'date' => '2025-11-29']))
            ->assertOk()->assertSee($card, false)->assertSee('Timetable year 2026-2027');
        $this->get(route('classrooms.index', ['class_days' => 'weekend', 'date' => '2025-11-29', 'academic_year' => '2025-2026']))
            ->assertOk()->assertDontSee($card, false);
        $this->getJson(route('classrooms.data', ['class_days' => 'weekday', 'date' => '2026-11-29']))
            ->assertOk()->assertJsonPath('html', fn ($html) => !str_contains($html, $card));
        $this->get(route('timetables.index', ['class' => $f['class']->id, 'academic_year' => '2026-2027']))
            ->assertOk()->assertSee('Weekend lessons')->assertSee('English Listening');
    }

    public function test_weekday_and_weekend_classes_can_share_a_grade_and_are_filtered_separately(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->get(route('class-groups.create'))->assertOk()->assertSee('class-days-weekend', false);
        $data = ['program' => 'English', 'grade' => 7, 'capacity' => 30, 'status' => 'active', 'curriculum' => 'English Reading'];
        foreach (['weekday', 'weekend'] as $days) {
            $response = $this->postJson(route('class-groups.store'), $data + ['name' => 'Grade 7 '.$days, 'class_days' => $days]);
            $response->assertCreated()->assertJsonPath('classes.0.class_days', $days);
        }
        $this->get(route('class-groups.index', ['class_days' => 'weekend']))
            ->assertOk()->assertViewHas('classGroups', fn ($groups) => $groups->pluck('name')->all() === ['Grade 7 weekend']);
        $this->postJson(route('class-groups.store'), array_replace($data, [
            'program' => 'Khmer', 'section' => 'A', 'name' => 'Khmer weekend', 'class_days' => 'weekend',
        ]))->assertUnprocessable()->assertJsonValidationErrors('class_days');
    }

    public function test_khmer_rejects_weekend_plans_and_weekend_slots(): void
    {
        $f = $this->fixture();
        foreach (['Saturday', 'Sunday'] as $day) {
            $data = $this->data($f);
            $data['class_days'] = 'weekend';
            $data['day'] = $day;
            $data['slots'][0]['day'] = $day;
            $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
            $data['class_days'] = 'weekday';
            $data['day'] = 'Monday';
            $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
        }
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $this->assertDatabaseCount('schedules', 0);
    }

    public function test_room_card_shows_teacher_only_during_the_current_lesson(): void
    {
        $f = $this->fixture('Chinese', 'Evening');
        $this->post(route('classrooms.store'), $this->data($f))->assertSessionHasNoErrors();
        foreach (['17:29' => false, '17:30' => true, '18:29' => true, '18:30' => false] as $time => $visible) {
            $response = $this->getJson(route('classrooms.data', ['date' => '2026-11-02', 'time' => $time]));
            $response->assertOk();
            $html = $response->json('html');
            if ($visible) {
                $this->assertStringContainsString('data-current-teacher', $html);
                $this->assertStringContainsString(e($f['teacher']->name), $html);
                $this->assertStringContainsString('17:30&ndash;18:30', $html);
            } else {
                $this->assertStringNotContainsString('data-current-teacher', $html);
            }
        }
    }

    public function test_new_building_is_saved_and_appears_in_room_form_and_dashboard_filter(): void
    {
        $f = $this->fixture();
        $data = $this->data($f);
        $data['plan_enabled'] = 0;
        $data['building'] = '__new';
        $data['new_building_name'] = 'Science Building';
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $building = Building::where('name', 'Science Building')->firstOrFail();
        $this->assertDatabaseHas('classrooms', ['room_number' => 'NEW1', 'building' => $building->code]);
        $this->get(route('classrooms.create'))->assertOk()->assertSee('Science Building')->assertSee('Program & lesson setup', false);
        $this->get(route('classrooms.index', ['building' => $building->code]))->assertOk()->assertSee('NEW1')->assertSee('Science Building');
    }

    public function test_room_and_hourly_lessons_are_saved_for_each_program_and_session(): void
    {
        foreach ([['Khmer', 'Morning'], ['Khmer', 'Afternoon'], ['English', 'Morning'], ['English', 'Afternoon'], ['English', 'Evening'], ['Chinese', 'Evening']] as $index => [$program, $session]) {
            $f = $this->fixture($program, $session);
            $data = $this->data($f);
            $data['room_number'] = 'NEW'.$index;
            $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
            $room = Classroom::where('room_number', $data['room_number'])->firstOrFail();
            $this->assertDatabaseHas('schedules', ['classroom_id' => $room->id, 'school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id, 'teacher_id' => $f['teacher']->id, 'starts_at' => $f['start']]);
        }
    }

    public function test_second_slot_conflict_rolls_back_new_building_room_and_first_lesson(): void
    {
        $f = $this->fixture();
        $data = $this->data($f);
        $data['building'] = '__new';
        $data['new_building_name'] = 'Rollback Building';
        $data['slots'][] = $data['slots'][0];
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots.1.teacher_id');
        $this->assertDatabaseMissing('buildings', ['name' => 'Rollback Building']);
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $this->assertSame(0, Schedule::count());
    }

    public function test_lessons_for_multiple_weekdays_are_saved_together(): void
    {
        $f = $this->fixture();
        app(TeacherManagementService::class)->saveProfile($f['teacher'], ['History'], 1200, [
            ['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false],
            ['weekday' => 'Tuesday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false],
        ]);
        $data = $this->data($f);
        $data['slots'][0]['day'] = 'Monday';
        $data['slots'][] = array_replace($data['slots'][0], ['day' => 'Tuesday']);
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        foreach (['Monday', 'Tuesday'] as $day) {
            $this->assertDatabaseHas('schedules', ['subject_id' => $f['subject']->id, 'teacher_id' => $f['teacher']->id, 'day' => $day]);
        }
        $this->assertSame(2, Schedule::count());
    }

    public function test_creating_class_without_students_makes_curriculum_available_for_planning(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $this->post(route('class-groups.store'), [
            'name' => 'Japanese Beginners', 'program' => 'Japan', 'grade' => 1,
            'capacity' => 30, 'status' => 'active',
            'curriculum' => "Japanese Writing\nJapanese Reading",
        ])->assertSessionHasNoErrors()->assertRedirect();
        $class = SchoolClass::where('program', 'Japan')->where('session', 'Evening')->firstOrFail();
        $this->assertSame(0, $class->students()->count());
        $this->assertEqualsCanonicalizing(['Japanese Writing', 'Japanese Reading'], $class->subjects()->pluck('name')->all());
        $this->get(route('classrooms.create'))->assertOk()->assertSee('Japanese Writing')->assertSee('Japanese Beginners');
        $this->get(route('students.create'))->assertOk()->assertSee('Japanese Beginners')->assertSee('data-program="Japan"', false);
    }

    public function test_inline_class_creation_returns_the_new_class_and_curriculum_without_redirecting(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $this->postJson(route('class-groups.store'), [
            'name' => 'Japan Beginners', 'program' => 'Japan', 'grade' => 1, 'capacity' => 30,
            'status' => 'active', 'curriculum' => "Japanese Writing\nJapanese Vocabulary",
        ])->assertCreated()->assertJsonCount(1, 'classes')->assertJsonPath('classes.0.program', 'Japan')
            ->assertJsonPath('classes.0.session', 'Evening')->assertJsonCount(2, 'classes.0.subjects');
        $this->assertDatabaseHas('school_classes', ['name' => 'Japan Beginners', 'program' => 'Japan']);
    }

    public function test_duplicate_class_name_in_another_grade_returns_validation_instead_of_database_error(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $data = ['name' => 'C03', 'program' => 'Japan', 'grade' => 3, 'capacity' => 30, 'status' => 'active'];
        $this->postJson(route('class-groups.store'), $data)->assertCreated();
        $data['grade'] = 4;
        $this->postJson(route('class-groups.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertSame(1, ClassGroup::where('name', 'C03')->count());
        $this->assertSame(1, SchoolClass::where('name', 'C03')->count());
    }

    public function test_teacher_options_only_include_the_selected_program(): void
    {
        $f = $this->fixture();
        $other = User::factory()->create(['role' => 'teacher', 'program' => 'English', 'status' => 'active']);
        $response = $this->getJson(route('classrooms.setup-options', [
            'school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id,
            'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'academic_year' => '2026-2027',
        ]))->assertOk();
        $ids = collect($response->json('teachers'))->pluck('id')->all();
        $this->assertContains($f['teacher']->id, $ids);
        $this->assertNotContains($other->id, $ids);
    }

    public function test_japanese_class_uses_one_teacher_for_all_planned_weekdays(): void
    {
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $f = $this->fixture('Japan', 'Evening');
        $secondSubject = Subject::create(['name' => 'Japanese Writing', 'code' => 'JP-WRITING', 'school_class_id' => $f['class']->id]);
        app(TeacherManagementService::class)->saveProfile($f['teacher'], ['Japan', 'Japanese Writing'], 1200, [
            ['weekday' => 'Monday', 'start_time' => $f['start'], 'end_time' => $f['end'], 'unavailable' => false],
            ['weekday' => 'Tuesday', 'start_time' => $f['start'], 'end_time' => $f['end'], 'unavailable' => false],
        ]);
        $other = User::factory()->create(['role' => 'teacher', 'program' => 'Japan', 'status' => 'active']);
        $data = $this->data($f);
        $data['class_teacher_id'] = $f['teacher']->id;
        $data['slots'][0]['day'] = 'Monday';
        $data['slots'][0]['teacher_id'] = $other->id;
        $data['slots'][] = array_replace($data['slots'][0], ['day' => 'Tuesday', 'subject_id' => $secondSubject->id]);
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([$f['teacher']->id], Schedule::pluck('teacher_id')->unique()->values()->all());
        $this->assertSame($f['teacher']->id, $f['class']->fresh()->teacher_id);
        $this->assertSame(2, Schedule::count());
        $this->getJson(route('classrooms.setup-options', [
            'school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id,
            'day' => 'Wednesday', 'starts_at' => $f['start'], 'ends_at' => $f['end'], 'academic_year' => '2026-2027',
        ]))->assertOk()->assertJsonCount(1, 'teachers')->assertJsonPath('teachers.0.id', $f['teacher']->id);
    }

    public function test_japanese_teacher_cannot_be_assigned_to_a_second_class(): void
    {
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $f = $this->fixture('Japan', 'Evening');
        SchoolClass::create(['name' => 'Another class', 'section' => '', 'program' => 'Japan', 'session' => 'Evening', 'teacher_id' => $f['teacher']->id]);
        $data = $this->data($f);
        $data['class_teacher_id'] = $f['teacher']->id;
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $this->assertSame(0, Schedule::count());
    }

    public function test_japan_teachers_do_not_receive_designated_free_periods(): void
    {
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $f = $this->fixture('Japan', 'Evening');
        $rules = app(TeacherManagementService::class);
        $rules->saveProfile($f['teacher'], ['Japan'], 1200, collect(TeacherManagementService::DAYS)->map(fn ($day) => [
            'weekday' => $day, 'start_time' => $f['start'], 'end_time' => $f['end'], 'unavailable' => false,
        ])->all());
        $this->assertFalse($rules->eligibleForBreaks($f['teacher']));
        $data = $this->data($f);
        $data['class_teacher_id'] = $f['teacher']->id;
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertCount(0, $rules->breaks($f['teacher']));
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $rules->proposeBreaks($f['teacher']);
    }

    public function test_japan_weekly_plan_rejects_reusing_a_subject_on_another_day(): void
    {
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $f = $this->fixture('Japan', 'Evening');
        $data = $this->data($f);
        $data['class_teacher_id'] = $f['teacher']->id;
        $data['slots'][0]['day'] = 'Monday';
        $data['slots'][] = array_replace($data['slots'][0], ['day' => 'Tuesday']);
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $this->assertSame(0, Schedule::count());
    }

    public function test_editing_existing_room_does_not_count_its_own_lesson_as_busy_or_extra_workload(): void
    {
        $f = $this->fixture();
        $data = $this->data($f);
        $this->post(route('classrooms.store'), $data)->assertSessionHasNoErrors();
        $room = Classroom::where('room_number', 'NEW1')->firstOrFail();
        \Illuminate\Support\Facades\DB::table('teacher_profiles')->where('teacher_id', $f['teacher']->id)->update(['weekly_minutes' => 60]);
        $query = ['school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id, 'day' => 'Monday',
            'starts_at' => '07:00', 'ends_at' => '08:00', 'academic_year' => '2026-2027'];
        $rows = collect($this->getJson(route('classrooms.setup-options', $query))->assertOk()->json('teachers'));
        $this->assertFalse($rows->firstWhere('id', $f['teacher']->id)['available']);
        $query['classroom_id'] = $room->id;
        $rows = collect($this->getJson(route('classrooms.setup-options', $query))->assertOk()->json('teachers'));
        $this->assertTrue($rows->firstWhere('id', $f['teacher']->id)['available']);
        $this->put(route('classrooms.update', $room), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, Schedule::count());
        $this->assertSame(1, Classroom::count());
    }

    public function test_program_filter_includes_rooms_with_lessons_without_reservations(): void
    {
        $f = $this->fixture();
        $this->post(route('classrooms.store'), $this->data($f))->assertSessionHasNoErrors();
        $service = app(\App\Services\ClassroomAvailabilityService::class);
        foreach (['06:00' => 'upcoming', '07:30' => 'busy', '12:00' => 'available'] as $time => $status) {
            $rooms = $service->forMoment('2026-11-02 '.$time, ['program' => 'Khmer', 'session' => 'Morning', 'grade' => 7]);
            $this->assertSame(['NEW1'], $rooms->pluck('classroom.room_number')->all());
            $this->assertSame($status, $rooms->first()['status']);
        }
        $this->assertCount(0, $service->forMoment('2026-11-02 07:30', ['program' => 'English']));
        $this->assertCount(0, $service->forMoment('2026-11-02 07:30', ['program' => 'Khmer', 'grade' => 8]));
    }

    public function test_room_program_details_count_active_students_once_across_weekday_lessons(): void
    {
        $f = $this->fixture();
        app(TeacherManagementService::class)->saveProfile($f['teacher'], ['History'], 1200, [
            ['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false],
            ['weekday' => 'Tuesday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false],
        ]);
        $this->post(route('classrooms.store'), $this->data($f))->assertSessionHasNoErrors();
        \App\Models\Student::factory()->count(2)->create(['school_class_id' => $f['class']->id, 'status' => 'active']);
        \App\Models\Student::factory()->create(['school_class_id' => $f['class']->id, 'status' => 'inactive']);
        $lesson = Schedule::firstOrFail()->replicate();
        $lesson->day = 'Tuesday';
        $lesson->saveQuietly();
        $rooms = app(\App\Services\ClassroomAvailabilityService::class)->forMoment('2026-11-07 12:00');
        $details = $rooms->first()['programDetails']['Khmer'];
        $this->assertSame(2, $details['students']);
        $this->assertCount(1, $details['classes']);
        $this->get(route('classrooms.index'))->assertOk()->assertSee('data-room-program="Khmer"', false)->assertSee('data-enrolled-count="2"', false);
        $homerooms = app(\App\Services\KhmerHomerooms::class);
        $this->assertSame(1, $homerooms->assignMissing()['assigned']);
        $this->assertSame(0, $homerooms->assignMissing()['assigned']);
        $this->assertSame(2000, $homerooms->allowance($f['teacher']->id, today()));
        $this->assertSame(0, $homerooms->allowance($f['teacher']->id, today()->subMonthNoOverflow()));
        $this->get(route('classrooms.show', [
            'classroom' => $lesson->classroom_id,
            'academic_year' => $lesson->academic_year,
            'program' => 'Khmer',
            'session' => 'Morning',
        ]))->assertOk()->assertSee('data-room-teacher-switch=', false)->assertSee('Homeroom teacher');
    }

    public function test_teacher_options_include_busy_and_free_teachers_with_real_schedule_data(): void
    {
        $f = $this->fixture();
        $busy = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer', 'status' => 'active']);
        app(TeacherManagementService::class)->saveProfile($busy, ['History'], 1200, [['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false]]);
        (new Schedule(['subject_id' => $f['subject']->id, 'school_class_id' => $f['class']->id, 'teacher_id' => $busy->id,
            'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'BUSY', 'entry_type' => 'academic', 'academic_year' => '2026-2027']))->saveQuietly();
        $response = $this->getJson(route('classrooms.setup-options', ['school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id, 'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'academic_year' => '2026-2027']))->assertOk();
        $rows = collect($response->json('teachers'));
        $this->assertTrue($rows->firstWhere('id', $f['teacher']->id)['available']);
        $busyRow = $rows->firstWhere('id', $busy->id);
        $this->assertFalse($busyRow['available']);
        $this->assertContains('Busy teaching', $busyRow['reasons']);
        $this->assertSame('History', $busyRow['lessons'][0]['subject']);
        $this->assertSame('07:00', $busyRow['working'][0]['start']);
    }

    public function test_tampered_program_or_subject_cannot_create_room_or_lesson(): void
    {
        $f = $this->fixture();
        $data = $this->data($f);
        $data['program'] = 'Chinese';
        $this->post(route('classrooms.store'), $data)->assertSessionHasErrors('slots');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
    }

    public function test_non_admin_cannot_read_teacher_options_or_create_rooms(): void
    {
        $f = $this->fixture();
        $this->actingAs(User::factory()->create(['role' => 'student']))
            ->getJson(route('classrooms.setup-options'))->assertForbidden();
        $this->post(route('classrooms.store'), $this->data($f))->assertForbidden();
    }

    public function test_break_and_off_duty_teachers_are_not_assignable(): void
    {
        $f = $this->fixture();
        $rules = app(TeacherManagementService::class);
        $periods = collect($rules::DAYS)->map(fn ($day) => ['weekday' => $day, 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false])->all();
        $rules->saveProfile($f['teacher'], ['History'], 1200, $periods);
        $rules->saveBreaks($f['teacher'], [
            ['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '08:00'],
            ['weekday' => 'Wednesday', 'start_time' => '07:00', 'end_time' => '08:00'],
            ['weekday' => 'Friday', 'start_time' => '07:00', 'end_time' => '08:00'],
        ]);
        $params = ['school_class_id' => $f['class']->id, 'subject_id' => $f['subject']->id, 'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'academic_year' => '2026-2027'];
        $rows = collect($this->getJson(route('classrooms.setup-options', $params))->assertOk()->json('teachers'));
        $row = $rows->firstWhere('id', $f['teacher']->id);
        $this->assertFalse($row['available']);
        $this->assertContains('Scheduled break', $row['reasons']);
        $this->assertCount(3, $row['breaks']);
        $this->post(route('classrooms.store'), $this->data($f))->assertSessionHasErrors('slots.0.teacher_id');
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NEW1']);
        $params['starts_at'] = '13:00'; $params['ends_at'] = '14:00';
        $row = collect($this->getJson(route('classrooms.setup-options', $params))->assertOk()->json('teachers'))->firstWhere('id', $f['teacher']->id);
        $this->assertFalse($row['available']);
        $this->assertContains('Outside working hours or unavailable', $row['reasons']);
    }

    public function test_khmer_mathematics_saves_as_a_consecutive_two_hour_block(): void
    {
        $f = $this->fixture();
        $f['subject']->update(['name' => 'Mathematics']);
        app(TeacherManagementService::class)->saveProfile($f['teacher'], ['Mathematics'], 1200, [['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false]]);
        $this->post(route('classrooms.store'), $this->data($f))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('schedules', ['subject_id' => $f['subject']->id, 'starts_at' => '07:00', 'ends_at' => '09:00']);
    }
}
