<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\AcademicYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PromotionTest extends TestCase
{
    use RefreshDatabase;

    public function test_grade_twelve_history_covers_every_program_even_before_graduation(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $history = route('promotions.graduates');
        $graduates = [];
        foreach (['Khmer', 'Chinese', 'English', 'Japan'] as $program) {
            $data = ['name' => 'Grade 12', 'program' => $program, 'section' => 'Z'];
            $group = ClassGroup::create($data + ['grade' => 12, 'status' => 'active']);
            $class = SchoolClass::create($data + ['class_group_id' => $group->id, 'session' => 'Morning']);
            $graduates[$program] = Student::factory()->create(['school_class_id' => $class->id]);
        }
        $this->get($history)->assertOk()->assertViewHas('programs', fn ($programs) => ! array_diff(array_keys($graduates), $programs->all()));
        foreach ($graduates as $program => $student) {
            $this->get(route('promotions.index', compact('program')), ['X-Promotion-Preview' => '1'])
                ->assertOk()->assertSee('aria-current="page"', false)
                ->assertSee($student->name)->assertDontSee('<html', false);
            $token = $this->get(route('promotions.index', compact('program')))->assertOk()->viewData('token');
            $this->post(route('promotions.pass'), ['program' => $program, 'confirm' => 1, 'snapshot' => $token])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('graduated', $student->fresh()->status);
        }
        $this->get($history)->assertOk()->assertViewHas('graduates', fn ($list) => $list->total() === 4);
        foreach ($graduates as $program => $student) {
            $this->get(route('promotions.graduates', compact('program')))->assertOk()
                ->assertSee($student->student_number)->assertViewHas('graduates', fn ($list) => $list->total() === 1);
        }
    }

    public function test_selected_pass_only_advances_checked_eligible_students(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        foreach ([7, 8] as $grade) {
            $data = ['name' => "Grade $grade", 'program' => 'English', 'section' => 'Z'];
            $group = ClassGroup::create($data + ['grade' => $grade, 'status' => 'active']);
            $classes[$grade] = SchoolClass::create($data + ['class_group_id' => $group->id, 'session' => 'Morning', 'teacher_id' => $admin->id]);
        }
        [$one, $two] = Student::factory()->count(2)->create(['school_class_id' => $classes[7]->id]);
        $page = $this->actingAs($admin)->get(route('promotions.index', ['program' => 'English']))
            ->assertOk()->assertSee('Destination Class')->assertSee('Grade 8Z');
        $input = ['scope' => 'selected', 'program' => 'English', 'confirm' => 1, 'snapshot' => $page->viewData('token')];
        $this->post(route('promotions.pass'), $input)->assertSessionHasErrors('selection');
        $this->post(route('promotions.pass'), $input + ['selection' => [$one->id]])->assertSessionHasNoErrors();
        $this->assertEquals($classes[8]->id, $one->fresh()->school_class_id);
        $this->assertEquals($classes[7]->id, $two->fresh()->school_class_id);
    }

    public function test_class_teachers_can_only_hold_students_in_their_assigned_classes(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $other = User::factory()->create(['role' => 'teacher']);
        foreach (['Japan', 'Chinese', 'English', 'Khmer'] as $program) {
            $data = ['name' => 'Grade 7', 'program' => $program, 'section' => 'Z'];
            $group = ClassGroup::create($data + ['grade' => 7, 'status' => 'active']);
            foreach (['Morning' => $teacher, 'Evening' => $other] as $session => $owner) {
                $class = SchoolClass::create($data + [
                    'class_group_id' => $group->id, 'session' => $session, 'teacher_id' => $owner->id,
                ]);
                $students[$session] = Student::factory()->create(['school_class_id' => $class->id]);
            }
            $params = ['program' => $program, 'group' => $group->id];
            $response = $this->actingAs($teacher)->get(route('promotions.index', $params));
            if ($program === 'Khmer') {
                $response->assertForbidden();

                continue;
            }
            $response->assertOk()->assertSee($students['Morning']->student_number)
                ->assertDontSee($students['Evening']->student_number);
            $params['snapshot'] = $response->viewData('token');
            $this->post(route('promotions.holds'), $params + ['hold' => [$students['Evening']->id]])->assertForbidden();
            $this->post(route('promotions.holds'), $params + ['hold' => [$students['Morning']->id]])->assertRedirect();
            $this->assertDatabaseHas('student_promotions', [
                'student_id' => $students['Morning']->id, 'program' => $program, 'decision' => 'hold',
            ]);
        }
    }

    public function test_program_promotion_respects_holds_and_runs_once_per_student(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $admin = User::factory()->create(['role' => 'administrator']);
        foreach ([7, 8, 9, 12] as $grade) {
            $data = ['name' => "Grade $grade", 'program' => 'Khmer', 'section' => 'Z'];
            $group = ClassGroup::create($data + ['grade' => $grade, 'status' => 'active', 'homeroom_teacher_id' => $grade === 7 ? $teacher->id : null]);
            $classes[$grade] = SchoolClass::create($data + ['class_group_id' => $group->id, 'session' => 'Morning']);
        }
        $held = Student::factory()->create(['school_class_id' => $classes[7]->id]);
        $moving = Student::factory()->create(['school_class_id' => $classes[7]->id]);
        $graduate = Student::factory()->create(['school_class_id' => $classes[12]->id]);
        $other = SchoolClass::create(['name' => 'Other', 'section' => 'A', 'program' => 'English', 'session' => 'Evening']);
        $moving->studyClasses()->attach($other);
        $url = route('promotions.index', ['program' => 'Khmer']);
        $scores = '/school/examinations?class='.$classes[7]->id;
        $toggle = route('teacher.scores.hold', $classes[7]->id);
        $payload = ['student' => $held->id, 'year' => AcademicYear::current(), 'hold' => true];
        $this->actingAs($admin)->get($scores)->assertOk()->assertDontSee('data-hold=', false);
        $this->postJson($toggle, $payload)->assertForbidden();
        $subjectTeacher = User::factory()->create(['role' => 'teacher']);
        $classes[7]->subjects()->create(['name' => 'Biology', 'code' => 'BIO7Z', 'teacher_id' => $subjectTeacher->id]);
        $this->actingAs($subjectTeacher)->get($scores)->assertOk()->assertDontSee('data-hold=', false);
        $this->postJson($toggle, $payload)->assertForbidden();
        $this->actingAs($teacher)->get($scores)->assertOk()->assertSee('data-hold="'.$held->id.'"', false);
        $this->postJson($toggle, ['student' => $graduate->id] + $payload)->assertForbidden();
        $this->postJson($toggle, $payload)->assertOk();
        $this->get($url)->assertViewHas('rows', fn ($rows) => $rows[$held->id]['action'] === 'Hold');
        $this->postJson($toggle, ['hold' => false] + $payload)->assertOk();
        $this->assertDatabaseMissing('student_promotions', ['student_id' => $held->id]);
        $stale = $this->actingAs($admin)->get($url)->assertOk()->viewData('token');
        $token = $this->actingAs($teacher)->get($url)->assertOk()->assertSee($held->student_number)->assertDontSee($graduate->student_number)->viewData('token');
        $this->post(route('promotions.pass'))->assertForbidden();
        $form = ['group' => $classes[7]->class_group_id, 'program' => 'Khmer', 'snapshot' => $token];
        $this->post(route('promotions.holds'), $form + ['hold' => [$graduate->id]])->assertForbidden();
        $this->post(route('promotions.holds'), $form + ['hold' => [$held->id]])->assertSessionHasNoErrors();
        $pass = ['program' => 'Khmer', 'confirm' => 1];
        $this->actingAs($admin)->post(route('promotions.pass'), $pass + ['snapshot' => $stale])->assertSessionHasErrors('snapshot');
        for ($i = 0; $i < 2; $i++) {
            $token = $this->get($url)->assertOk()->viewData('token');
            $this->post(route('promotions.pass'), $pass + ['snapshot' => $token])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertEquals($classes[7]->id, $held->fresh()->school_class_id);
        $this->assertEquals($classes[8]->id, $moving->fresh()->school_class_id);
        $this->assertEqualsCanonicalizing([$classes[8]->id, $other->id], $moving->studyClasses()->get()->modelKeys());
        $this->assertSame('graduated', $graduate->fresh()->status);
        $year = now(config('classrooms.timezone'))->year;
        $history = route('promotions.graduates');
        $this->get($history)->assertOk()->assertSee("Class of $year")
            ->assertSee($graduate->student_number)->assertSee('Grade 12Z')
            ->assertDontSee($held->student_number)->assertDontSee($moving->student_number);
        $this->travel(1)->years();
        $this->get($history.'?year='.$year.'&program=Khmer')->assertOk()->assertSee($graduate->student_number);
        $this->get($history.'?year='.($year + 1))->assertOk()->assertDontSee($graduate->student_number);
        $this->travelBack();
        $this->actingAs($teacher)->get($history)->assertForbidden();
        $this->actingAs($admin);
        $step = $this->getJson(route('undo.latest'))->assertOk()->json('step.id');
        $this->actingAs($teacher)->postJson(route('undo.restore'), compact('step'))->assertUnprocessable();
        $this->actingAs($admin)->postJson(route('undo.restore'), compact('step'))->assertOk();
        $this->assertEquals($classes[7]->id, $moving->fresh()->school_class_id);
        $this->assertEqualsCanonicalizing([$classes[7]->id, $other->id], $moving->studyClasses()->get()->modelKeys());
        $this->assertSame('active', $graduate->fresh()->status);
        $this->get($history)->assertOk()->assertDontSee($graduate->student_number);
        $this->assertDatabaseHas('student_promotions', ['student_id' => $held->id, 'decision' => 'hold']);
        $this->getJson(route('undo.latest'))->assertJsonPath('step', null);
        $this->actingAs($teacher);
        foreach ([false, true, false] as $expected) {
            $step = $this->getJson(route('undo.latest'))->json('step.id');
            $this->postJson(route('undo.restore'), compact('step'))->assertOk();
            $this->assertSame($expected, \DB::table('student_promotions')->where('student_id', $held->id)->exists());
        }
    }
}
