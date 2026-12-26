<?php

namespace Tests\Feature;

use App\Models\{ClassGroup, Classroom, Program, SchoolClass, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableProgramFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_search_lists_matching_names_and_opens_the_selected_cohort(): void
    {
        $first = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'program' => 'English', 'session' => 'Morning']);
        $second = SchoolClass::create(['name' => 'Grade 2', 'section' => 'B', 'program' => 'English', 'session' => 'Afternoon']);
        \App\Models\Student::factory()->create(['name' => 'Amy Lee', 'school_class_id' => $first->id]);
        $student = \App\Models\Student::factory()->create(['name' => 'anna Chan', 'school_class_id' => $second->id]);
        \App\Models\Student::factory()->create(['name' => 'Ben Adam', 'school_class_id' => $first->id]);
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $params = ['view' => 'students', 'fragment' => 1, 'student_search' => 'A', 'class' => $first->id];
        $html = $this->getJson(route('timetables.data', $params + ['student_id' => $student->id]))->assertOk()->json('html');
        $this->assertStringContainsString('Amy Lee', $html);
        $this->assertStringContainsString('anna Chan', $html);
        $this->assertStringContainsString('Ben Adam', $html);
        $surname = $this->getJson(route('timetables.data', ['student_search' => 'ad'] + $params))->assertOk()->json('html');
        $this->assertStringContainsString('Ben Adam', $surname);
        $this->assertStringNotContainsString('Amy Lee', $surname);
        $this->assertStringContainsString('Afternoon schedule', $html);
        $this->assertStringContainsString('<dt>Student name</dt><dd>anna Chan</dd>', $html);
        $this->assertStringContainsString('name="student_search"', $html);
        $prefix = $this->getJson(route('timetables.data', ['student_search' => 'An'] + $params))->assertOk()->json('html');
        $this->assertStringContainsString('anna Chan', $prefix);
        $this->assertStringNotContainsString('<dt>Student name</dt>', $prefix);
        $this->assertStringNotContainsString('Amy Lee', $prefix);
        $html = $this->getJson(route('timetables.data', $params + ['session' => 'Morning']))->assertOk()->json('html');
        $this->assertStringContainsString('Amy Lee', $html);
        $this->assertStringNotContainsString('anna Chan', $html);
        $this->actingAs(User::factory()->create(['role' => 'student']));
        unset($params['class']);
        $html = $this->getJson(route('timetables.data', $params))->assertOk()->json('html');
        $this->assertStringNotContainsString('Amy Lee', $html);
        $this->assertStringNotContainsString('name="student_search"', $html);
    }

    public function test_class_records_select_only_programs_available_for_the_week(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $params = ['academic_year' => '2026-2027', 'class_days' => 'weekend'];
        foreach (['Khmer' => 'weekday', 'English' => 'weekend', 'Chinese' => 'weekend'] as $program => $days) {
            $group = ClassGroup::create(['name' => $program, 'program' => $program, 'grade' => 4, 'status' => 'active', 'class_days' => $days]);
            SchoolClass::create(['name' => $program, 'section' => 'A', 'program' => $program, 'session' => 'Morning', 'class_group_id' => $group->id]);
            if ($program === 'English') {
                $this->get(route('timetables.class-records', $params + ['program' => 'Khmer']))
                    ->assertOk()->assertDontSee('All programs')
                    ->assertSee('value="English" selected', false)
                    ->assertViewHas('weekPrograms', fn ($options) => $options->all() === ['English']);
            }
        }
        $this->get(route('timetables.class-records', $params + ['program' => 'Chinese']))
            ->assertOk()->assertViewHas('weekPrograms', fn ($options) => $options->all() === ['Chinese', 'English'])
            ->assertViewHas('selectedClass', fn ($class) => $class->program === 'Chinese');
    }

    public function test_classroom_fragment_filters_rooms_and_lessons_by_grade_and_session(): void
    {
        $oldRoom = Classroom::create(['name' => 'Grade Ten Room', 'room_number' => '10A']);
        $matchingRoom = Classroom::create(['name' => 'Grade Seven Room', 'room_number' => '7A']);
        foreach ([
            [10, 'Afternoon', $oldRoom, 'Grade Ten Lesson'],
            [7, 'Morning', $matchingRoom, 'Grade Seven Morning Lesson'],
            [7, 'Afternoon', $matchingRoom, 'Grade Seven Afternoon Lesson'],
        ] as [$grade, $session, $room, $name]) {
            $class = SchoolClass::create(['name' => "Grade $grade", 'section' => 'A', 'program' => 'Khmer', 'session' => $session]);
            $subject = \App\Models\Subject::create(['name' => $name, 'school_class_id' => $class->id, 'code' => str_replace(' ', '-', $name)]);
            $lessonIds[$name] = DB::table('schedules')->insertGetId([
                'school_class_id' => $class->id, 'classroom_id' => $room->id, 'subject_id' => $subject->id,
                'academic_year' => '2026-2027', 'day' => 'Monday', 'room' => $room->room_number,
                'starts_at' => $session === 'Morning' ? '07:00' : '13:00', 'ends_at' => $session === 'Morning' ? '08:00' : '14:00',
            ]);
        }

        $html = $this->actingAs(User::factory()->create(['role' => 'administrator']))->getJson(route('timetables.data', [
            'fragment' => 1, 'view' => 'classrooms', 'program' => 'Khmer', 'grade' => 7, 'session' => 'Afternoon',
            'classroom' => $oldRoom->id, 'academic_year' => '2026-2027',
        ]))->assertOk()->json('html');
        $this->assertStringContainsString('<dt>Grade</dt><dd>7</dd>', $html);
        $this->assertStringContainsString('<dt>Session</dt><dd>Afternoon</dd>', $html);
        $this->assertStringContainsString('<dt>Week</dt><dd>Weekday</dd>', $html);
        $this->assertStringContainsString('<dt>Program</dt><dd>Khmer</dd>', $html);
        $this->assertStringContainsString('name="class_days"', $html);
        $this->assertStringContainsString('name="grade"', $html);
        $this->assertStringContainsString('name="session"', $html);
        $this->assertStringContainsString('value="'.$matchingRoom->id.'" selected>7A', $html);
        $this->assertStringContainsString('Grade Seven Afternoon Lesson', $html);
        $this->assertStringNotContainsString('Grade Ten Room', $html);
        $this->assertStringNotContainsString('Morning schedule', $html);
        $this->assertStringContainsString(route('timetables.lessons.edit', $lessonIds['Grade Seven Afternoon Lesson']), $html);
        $this->assertStringNotContainsString(route('timetables.lessons.edit', $lessonIds['Grade Seven Morning Lesson']), $html);

        DB::table('schedules')->where('id', $lessonIds['Grade Ten Lesson'])->update(['day' => 'Saturday']);
        $weekend = $this->getJson(route('timetables.data', [
            'fragment' => 1, 'view' => 'classrooms', 'class_days' => 'weekend', 'program' => 'English',
            'classroom' => $matchingRoom->id, 'academic_year' => '2026-2027',
        ]))->assertOk()->json('html');
        $this->assertStringContainsString('<dt>Grade</dt><dd>10</dd>', $weekend);
        $this->assertStringContainsString('<dt>Week</dt><dd>Weekend</dd>', $weekend);
        $this->assertStringContainsString('value="Khmer" selected', $weekend);
        $this->assertStringNotContainsString('All programs', $weekend);
        $this->assertStringNotContainsString('<option value="English"', $weekend);
        $this->assertStringContainsString('Grade Ten Lesson', $weekend);
        $this->assertStringContainsString('class="day-saturday"', $weekend);
        $this->assertStringContainsString('class="day-sunday"', $weekend);
        $this->assertStringContainsString('timetable-session-heading session-afternoon', $weekend);
        $this->assertStringContainsString('13:00&ndash;14:00', $weekend);
        $this->assertStringNotContainsString('Grade Seven Room', $weekend);
        $this->assertStringNotContainsString('weekday-timetable', $weekend);

        $allWeek = route('timetables.data', [
            'fragment' => 1, 'view' => 'classrooms', 'classroom' => $oldRoom->id, 'academic_year' => '2026-2027',
        ]);
        $html = $this->getJson($allWeek)->assertOk()->json('html');
        $this->assertStringContainsString('weekend-timetable', $html);
        $this->assertStringNotContainsString('weekday-timetable', $html);

        DB::table('schedules')->where('id', $lessonIds['Grade Seven Morning Lesson'])->update(['classroom_id' => $oldRoom->id]);
        $html = $this->getJson($allWeek)->assertOk()->json('html');
        $this->assertStringContainsString('weekday-timetable', $html);
        $this->assertStringContainsString('weekend-timetable', $html);
    }

    public function test_evening_only_room_skips_empty_daytime_sessions_with_all_sessions_selected(): void
    {
        $room = Classroom::create(['name' => 'Evening Room', 'room_number' => 'E01']);
        $class = SchoolClass::create(['name' => 'Grade 4', 'section' => 'A', 'program' => 'English', 'session' => 'Evening']);
        DB::table('schedules')->insert([
            'school_class_id' => $class->id, 'classroom_id' => $room->id, 'room' => $room->room_number,
            'academic_year' => '2026-2027', 'entry_type' => 'relaxation', 'day' => 'Monday',
            'starts_at' => '17:30', 'ends_at' => '18:30',
        ]);
        $html = $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->getJson(route('timetables.data', [
                'fragment' => 1, 'view' => 'classrooms', 'classroom' => $room->id, 'academic_year' => '2026-2027',
            ]))->assertOk()->json('html');
        $this->assertStringContainsString('Evening schedule', $html);
        $this->assertStringNotContainsString('Morning schedule', $html);
        $this->assertStringNotContainsString('Afternoon schedule', $html);
    }

    public function test_upper_grade_stream_filters_classes_and_keeps_saved_hours_after_reset(): void
    {
        $classes = [];
        foreach ([[11, 'social_science'], [12, 'science'], [12, 'social_science']] as [$grade, $stream]) {
            $section = $stream === 'science' ? 'B' : 'A';
            $group = ClassGroup::create([
                'name' => "$grade $stream", 'grade' => $grade, 'section' => $section, 'program' => 'Khmer', 'stream' => $stream, 'status' => 'active',
            ]);
            $classes[$grade][$stream] = SchoolClass::create([
                'name' => "$grade $stream", 'section' => $section, 'program' => 'Khmer', 'session' => 'Morning', 'class_group_id' => $group->id,
            ]);
        }
        $social = $classes[12]['social_science'];
        $homeroom = User::factory()->create(['name' => 'Shared Homeroom Teacher', 'role' => 'teacher']);
        $social->classGroup->update(['homeroom_teacher_id' => $homeroom->id]);
        $sibling = SchoolClass::create([
            'name' => '12 Social Afternoon', 'section' => 'A', 'program' => 'Khmer',
            'session' => 'Afternoon', 'class_group_id' => $social->class_group_id,
        ]);
        $history = \App\Models\Subject::create([
            'name' => 'History', 'code' => 'WEEK-HISTORY', 'school_class_id' => $social->id, 'required_weekly_minutes' => 0,
        ]);
        DB::table('schedules')->insert([
            'school_class_id' => $social->id, 'subject_id' => $history->id, 'day' => 'Monday',
            'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => '12A',
        ]);
        $math = \App\Models\Subject::create(['name' => 'Mathematics', 'code' => 'WEEK-MATH', 'school_class_id' => $social->id]);
        DB::table('schedules')->insert([
            'school_class_id' => $social->id, 'subject_id' => $math->id, 'day' => 'Monday',
            'starts_at' => '08:00', 'ends_at' => '10:00', 'room' => '12A',
        ]);
        $params = ['academic_year' => '2026-2027', 'grade' => '12', 'stream' => 'social_science', 'session' => 'Morning', 'class' => $classes[12]['science']->id];
        $url = route('timetables.class-records', $params);

        $this->actingAs(User::factory()->create(['role' => 'administrator']))->get($url)->assertOk()
            ->assertSee('name="stream"', false)->assertViewHas('matching', fn ($classes) => $classes->pluck('id')->values()->all() === [$social->id])
            ->assertSee('1/1 h')->assertSee('Shared Homeroom Teacher');

        $this->postJson(route('timetables.reset-class'), ['class' => $social->id, 'academic_year' => $params['academic_year'], 'password' => '2829'])->assertOk();
        $this->get($url)->assertOk()->assertSeeInOrder(['History', '0/1 h'])
            ->assertSee('08:00–09:00')->assertSee('09:00–10:00')->assertDontSee('Shared Homeroom Teacher');
        $this->get(route('timetables.class-records', ['academic_year' => $params['academic_year'], 'class' => $sibling->id]))
            ->assertOk()->assertSee('Shared Homeroom Teacher');
        $mainTimetable = route('timetables.index', ['view' => 'students', 'class' => $social->id, 'academic_year' => $params['academic_year']]);
        $this->get($mainTimetable)->assertOk()->assertSee('data-class-draft-grid', false)->assertDontSee('Teacher unassigned');
        $batch = DB::table('timetable_class_resets')->where('timetable_owner_id', $social->id)->value('batch');
        $draft = route('timetables.reset-class.draft', $batch);
        $this->putJson($draft, ['slot' => 'Monday-420', 'subject_id' => $math->id])->assertNoContent();
        $this->get($url)->assertOk()->assertSeeInOrder(['Mathematics', '1/2 h']);
        $this->get($mainTimetable)->assertOk()->assertSeeInOrder(['Draft weekly schedule', 'Mathematics', 'Teacher unassigned']);
        $available = User::factory()->create(['name' => 'Available Math Teacher', 'role' => 'teacher', 'status' => 'active', 'program' => 'Khmer']);
        $busy = User::factory()->create(['name' => 'Busy Math Teacher', 'role' => 'teacher', 'status' => 'active', 'program' => 'Khmer']);
        foreach ([$available, $busy] as $teacher) {
            app(\App\Services\TeacherManagementService::class)->saveProfile($teacher, ['Mathematics'], null, [[
                'weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false,
            ]]);
        }
        DB::table('schedules')->insert([
            'school_class_id' => $sibling->id, 'teacher_id' => $busy->id, 'day' => 'Monday',
            'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => '12B',
        ]);
        $picker = route('timetables.reset-class.teachers', ['batch' => $batch, 'slot' => 'Monday-420']);
        $this->getJson($picker)->assertOk()->assertJsonPath('subject', 'Mathematics')
            ->assertJsonCount(2, 'teachers')->assertJsonPath('teachers.0.id', $available->id)
            ->assertJsonPath('teachers.0.availability', 'free')->assertJsonPath('teachers.0.subjects.Khmer.0', 'Mathematics')
            ->assertJsonPath('teachers.1.id', $busy->id)->assertJsonPath('teachers.1.availability', 'busy')
            ->assertJsonPath('teachers.1.assignable', false);
        $availability = fn (User $teacher) => $picker.'/'.$teacher->id.'/availability?program=Khmer&session=Morning';
        $this->get($availability($available))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows[0]['from'] === '07:00'
                && $rows[0]['cells']['Monday'] === 'free' && $rows[0]['cells']['Tuesday'] === 'unavailable');
        $this->get($availability($busy))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows[0]['cells']['Monday'] === 'busy');
        $this->putJson($picker, ['subject_id' => $math->id, 'teacher_id' => $busy->id])
            ->assertUnprocessable()->assertJsonValidationErrors('teacher_id');
        $this->putJson($picker, ['subject_id' => $math->id, 'teacher_id' => $available->id])->assertNoContent();
        $this->get($availability($available))->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows[0]['cells']['Monday'] === 'busy');
        $this->get($mainTimetable)->assertOk()->assertSeeInOrder(['Draft weekly schedule', 'Mathematics', $available->name]);
        $this->putJson($draft, ['slot' => 'Monday-480', 'subject_id' => $math->id])->assertNoContent();
        $this->putJson($draft, ['slot' => 'Monday-540', 'subject_id' => $math->id])
            ->assertUnprocessable()->assertJsonValidationErrors('subject_id');
        $transfer = route('timetables.reset-class.transfer', $batch);
        $this->get($url)->assertOk()->assertSee('Mathematics · 2 h')->assertDontSee('Mathematics · Monday');
        $this->putJson($transfer, ['recipient' => $history->id, 'donor' => $math->id])
            ->assertNoContent();
        $snapshot = json_decode(DB::table('timetable_class_resets')->where('batch', $batch)->value('snapshot'), true);
        $this->assertSame($history->id, $snapshot['draft_subjects']['Monday-480']);
        $this->get($url)->assertOk()->assertSee('2/3 h')
            ->assertViewHas('weeklySubjects', fn ($subjects) => $subjects[$history->id]['minutes'] === 60
                && $subjects[$history->id]['target'] === 120 && $subjects[$math->id]['minutes'] === 60
                && $subjects[$math->id]['target'] === 60);
        $this->putJson($transfer, ['recipient' => $math->id, 'donor' => $history->id])->assertNoContent();
        $this->get($url)->assertOk()->assertViewHas('weeklySubjects', fn ($subjects) => $subjects->sum('target') === 180
            && $subjects[$math->id]['target'] === 120 && $subjects[$history->id]['target'] === 60);
        $this->assertSame(0, \App\Models\Schedule::where('school_class_id', $social->id)->count());
        $this->postJson(route('timetables.restore'), ['batch' => $batch])->assertOk();
        $this->assertSame($history->id, \App\Models\Schedule::where('school_class_id', $social->id)->orderBy('starts_at')->first()->subject_id);
        $this->get($mainTimetable)->assertOk()->assertDontSee('data-class-draft-grid', false);
        $this->get($url)->assertOk()->assertSee('Shared Homeroom Teacher');
    }

    public function test_stream_filter_is_only_available_for_upper_grade_khmer_classes(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $khmerGroup = ClassGroup::create([
            'name' => '12 Khmer', 'grade' => 12, 'program' => 'Khmer', 'stream' => 'science',
            'class_days' => 'weekday', 'status' => 'active',
        ]);
        $khmerClass = SchoolClass::create([
            'name' => '12 Khmer', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning',
            'class_group_id' => $khmerGroup->id,
        ]);
        $englishGroup = ClassGroup::create([
            'name' => '12 English', 'grade' => 12, 'program' => 'English', 'class_days' => 'weekday', 'status' => 'active',
        ]);
        $englishClass = SchoolClass::create([
            'name' => '12 English', 'section' => 'A', 'program' => 'English', 'session' => 'Morning',
            'class_group_id' => $englishGroup->id,
        ]);

        $khmerRecords = route('timetables.class-records', [
            'academic_year' => '2026-2027', 'class_days' => 'weekday', 'program' => 'Khmer',
            'grade' => '12', 'class' => $khmerClass->id,
        ]);
        $this->get($khmerRecords)->assertOk()->assertSee('name="stream"', false);

        $englishRecords = route('timetables.class-records', [
            'academic_year' => '2026-2027', 'class_days' => 'weekday', 'program' => 'English',
            'grade' => '12', 'stream' => 'social_science', 'class' => $englishClass->id,
        ]);
        $this->get($englishRecords)->assertOk()->assertDontSee('name="stream"', false)
            ->assertViewHas('filters', fn ($filters) => ! isset($filters['stream']))
            ->assertViewHas('matching', fn ($classes) => $classes->pluck('id')->values()->all() === [$englishClass->id]);
    }

    public function test_new_program_appears_in_teacher_menu_and_filters_teachers(): void
    {
        Program::create(['name' => 'Japanese', 'sessions' => ['Evening']]);
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Japanese']);
        User::factory()->create(['role' => 'teacher', 'program' => 'English']);
        $this->actingAs($admin)->get(route('timetables.index', ['view' => 'teachers', 'program' => 'Japanese']))
            ->assertOk()->assertSee('Japanese')->assertViewHas('selected', $teacher->id)
            ->assertViewHas('teachers', fn ($teachers) => $teachers->modelKeys() === [$teacher->id]);
    }

    public function test_program_filters_cohorts_rooms_and_shared_room_lessons_and_resets_stale_choices(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $rooms = [];
        $classes = [];
        foreach (['Khmer', 'English'] as $index => $program) {
            $grade = $index + 1;
            $group = ClassGroup::create(['name' => 'Grade '.$grade, 'grade' => $grade, 'program' => $program, 'status' => 'active']);
            $classes[$program] = SchoolClass::create(['name' => 'Grade '.$grade, 'section' => $program, 'program' => $program, 'session' => 'Morning', 'class_group_id' => $group->id]);
            $rooms[$program] = Classroom::create(['name' => $program.' room', 'room_number' => 'FILTER-'.$index, 'capacity' => 30]);
            DB::table('schedules')->insert(['school_class_id' => $classes[$program]->id, 'classroom_id' => $rooms[$program]->id, 'entry_type' => 'relaxation', 'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => $rooms[$program]->room_number]);
        }
        DB::table('schedules')->insert(['school_class_id' => $classes['English']->id, 'classroom_id' => $rooms['Khmer']->id, 'entry_type' => 'relaxation', 'day' => 'Tuesday', 'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => $rooms['Khmer']->room_number]);
        $this->actingAs($admin)->get(route('timetables.index', ['program' => 'Khmer', 'class' => $classes['English']->id]))
            ->assertOk()->assertViewHas('studentClasses', fn ($classes) => $classes->count() === 1 && $classes->first()->program === 'Khmer')
            ->assertViewHas('selected', $classes['Khmer']->id)->assertDontSee('View schedule');
        $html = $this->getJson(route('timetables.data', ['program' => 'Khmer', 'fragment' => 1]))
            ->assertOk()->json('html');
        $this->assertStringContainsString('id="shared-timetable"', $html);
        $this->assertStringContainsString('value="'.$classes['Khmer']->id.'" selected', $html);
        $this->assertStringNotContainsString('value="'.$classes['English']->id.'"', $html);
        $this->assertStringContainsString('data-class-records-open', $html);
        $this->assertStringContainsString('data-class-records-open data-program="Khmer"', $html);
        $recordsUrl = route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $classes['English']->id]);
        $homeroom = User::factory()->create(['name' => 'Homeroom Example', 'role' => 'teacher']);
        $classes['English']->classGroup->update(['homeroom_teacher_id' => $homeroom->id]);
        $reading = \App\Models\Subject::create([
            'name' => 'English Reading', 'code' => 'HOM-READ', 'school_class_id' => $classes['English']->id,
            'teacher_id' => $homeroom->id,
        ]);
        DB::table('schedules')->where('school_class_id', $classes['English']->id)->where('day', 'Monday')
            ->update(['subject_id' => $reading->id, 'teacher_id' => $homeroom->id, 'entry_type' => 'academic']);
        $inactive = ClassGroup::create(['name' => '12F Khmer', 'grade' => 12, 'section' => 'F', 'program' => 'Khmer', 'status' => 'inactive']);
        $retiredClass = SchoolClass::create(['name' => '12F Khmer', 'section' => 'F', 'program' => 'Khmer', 'session' => 'Morning', 'class_group_id' => $inactive->id]);
        $this->get($recordsUrl)->assertOk()
            ->assertDontSee('12F Khmer')
            ->assertSeeInOrder(['Homeroom teacher', $homeroom->name, 'English Reading'])
            ->assertViewHas('selectedClass', fn ($class) => $class->is($classes['English']))
            ->assertViewHas('records', fn ($records) => $records->keys()->sort()->values()->all() === ['Monday', 'Tuesday']);
        $this->get(route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $retiredClass->id]))
            ->assertOk()->assertDontSee('12F Khmer');
        $this->get($recordsUrl.'&classroom='.$rooms['Khmer']->id.'&program=English&session=Morning')
            ->assertOk()->assertViewHas('records', fn ($records) => $records->keys()->all() === ['Tuesday'])
            ->assertSee('1 subject')->assertSee('1 teacher')
            ->assertViewHas('weeklySubjects', fn ($subjects) => $subjects->values()->all() === [
                ['name' => 'English Reading', 'minutes' => 60, 'target' => 60, 'teachers' => ['Homeroom Example']],
            ]);
        $this->get($recordsUrl.'&grade=12')->assertOk()->assertSee('No classes match these filters.');
        $this->get($recordsUrl.'&grade=1&classroom='.$rooms['English']->id)->assertOk()
            ->assertViewHas('rooms', fn ($choices) => $choices->modelKeys() === [$rooms['Khmer']->id])
            ->assertViewHas('selectedClass', fn ($class) => $class->is($classes['Khmer']))
            ->assertViewHas('filters', fn ($filters) => ! isset($filters['classroom']));
        $this->get(route('timetables.index', ['view' => 'classrooms', 'program' => 'Khmer', 'classroom' => $rooms['English']->id]))
            ->assertOk()->assertViewHas('rooms', fn ($choices) => $choices->modelKeys() === [$rooms['Khmer']->id])
            ->assertViewHas('selected', $rooms['Khmer']->id)
            ->assertViewHas('lessons', fn ($lessons) => $lessons->count() === 1 && $lessons->first()->school_class_id === $classes['Khmer']->id);
        $this->getJson(route('timetables.data', ['view' => 'classrooms', 'program' => 'Chinese']))
            ->assertOk()->assertJsonMissingPath('error');
        $this->get(route('timetables.index', ['view' => 'classrooms', 'program' => 'Chinese']))
            ->assertOk()->assertSee('No classrooms in this program')->assertViewHas('selected', null)
            ->assertViewHas('lessons', fn ($lessons) => $lessons->isEmpty());
        $this->actingAs(User::factory()->create(['role' => 'teacher']))->get($recordsUrl)->assertForbidden();
    }
}
