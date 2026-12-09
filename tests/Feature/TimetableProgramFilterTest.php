<?php

namespace Tests\Feature;

use App\Models\{ClassGroup, Classroom, Program, SchoolClass, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableProgramFilterTest extends TestCase
{
    use RefreshDatabase;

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
        $params = ['academic_year' => '2026-2027', 'grade' => '12', 'stream' => 'social_science', 'class' => $classes[12]['science']->id];
        $url = route('timetables.class-records', $params);

        $this->actingAs(User::factory()->create(['role' => 'administrator']))->get($url)->assertOk()
            ->assertSee('name="stream"', false)->assertViewHas('matching', fn ($classes) => $classes->pluck('id')->values()->all() === [$social->id])
            ->assertSee('1/1 h');
        $this->postJson(route('timetables.reset-class'), ['class' => $social->id, 'academic_year' => $params['academic_year'], 'password' => '2829'])->assertOk();
        $this->get($url)->assertOk()->assertSeeInOrder(['History', '0/1 h'])
            ->assertSee('08:00–09:00')->assertSee('09:00–10:00');
        $batch = DB::table('timetable_class_resets')->where('timetable_owner_id', $social->id)->value('batch');
        $draft = route('timetables.reset-class.draft', $batch);
        $this->putJson($draft, ['slot' => 'Monday-420', 'subject_id' => $math->id])->assertNoContent();
        $this->get($url)->assertOk()->assertSeeInOrder(['Mathematics', '1/2 h']);
        $this->putJson($draft, ['slot' => 'Monday-480', 'subject_id' => $math->id])->assertNoContent();
        $this->putJson($draft, ['slot' => 'Monday-540', 'subject_id' => $math->id])
            ->assertUnprocessable()->assertJsonValidationErrors('subject_id');
        $transfer = route('timetables.reset-class.transfer', $batch);
        $this->putJson($transfer, ['recipient' => $history->id, 'donor' => $math->id])
            ->assertUnprocessable()->assertJsonValidationErrors('donor');
        $this->putJson($transfer, ['recipient' => $history->id, 'donor' => $math->id, 'slot' => 'Monday-480'])
            ->assertNoContent();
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
        $recordsUrl = route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $classes['English']->id]);
        $homeroom = User::factory()->create(['name' => 'Homeroom Example', 'role' => 'teacher']);
        $classes['English']->classGroup->update(['homeroom_teacher_id' => $homeroom->id]);
        $reading = \App\Models\Subject::create([
            'name' => 'English Reading', 'code' => 'HOM-READ', 'school_class_id' => $classes['English']->id,
            'teacher_id' => $homeroom->id,
        ]);
        DB::table('schedules')->where('school_class_id', $classes['English']->id)->where('day', 'Monday')
            ->update(['subject_id' => $reading->id, 'entry_type' => 'academic']);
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
