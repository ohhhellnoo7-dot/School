<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\KhmerHomerooms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeroomTeacherTest extends TestCase
{
    use RefreshDatabase;

    public function test_class_records_list_free_and_busy_teachers_and_enforce_swap_session_eligibility(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        [$current, $busy, $free] = User::factory()->count(3)->create([
            'role' => 'teacher', 'program' => 'Khmer', 'status' => 'active',
        ])->all();
        $class = fn ($grade, $teacher) => ClassGroup::create([
            'name' => 'Grade '.$grade, 'grade' => $grade, 'section' => 'A', 'program' => 'Khmer',
            'status' => 'active', 'homeroom_teacher_id' => $teacher->id, 'homeroom_sessions' => 2,
        ]);
        $source = $class(7, $current);
        $target = $class(8, $busy);
        $cohort = fn ($group, $session) => SchoolClass::create([
            'name' => $group->name, 'section' => $group->section, 'program' => 'Khmer',
            'session' => $session, 'class_group_id' => $group->id, 'capacity' => 30,
        ]);
        $morning = $cohort($source, 'Morning');
        $afternoon = $cohort($source, 'Afternoon');
        $targetMorning = $cohort($target, 'Morning');
        $teach = fn ($teacher, $cohort) => Subject::create([
            'name' => 'Subject '.$teacher->id, 'code' => 'SUB-'.$teacher->id.'-'.$cohort->id,
            'teacher_id' => $teacher->id, 'school_class_id' => $cohort->id,
        ]);
        $teach($busy, $morning);
        $teach($free, $morning);
        $teach($current, $targetMorning);

        $options = route('homeroom-teachers.class-swap-options', [$source, $current]);
        $swap = route('homeroom-teachers.class-swap', [$source, $current]);
        $this->actingAs($free)->get($options)->assertForbidden();
        $this->actingAs($admin)->get(route('timetables.class-records', [
            'class' => $morning->id, 'academic_year' => \App\Support\AcademicYear::current(),
        ]))->assertOk()->assertSee($current->name)->assertSee('data-homeroom-swap-options', false);
        $this->get($options)->assertOk()
            ->assertSee([$busy->name, $free->name, 'Busy', 'Free'])->assertDontSee('2 sessions');
        $payload = ['candidate' => $busy->id, 'expected_sessions' => 2, 'target' => $target->id, 'target_sessions' => 2, 'sessions' => 2];
        $this->postJson($swap, $payload)->assertUnprocessable();
        $teach($busy, $afternoon);
        $this->postJson($swap, $payload)->assertUnprocessable();
        $teach($current, $cohort($target, 'Afternoon'));
        $this->get($options)->assertOk()->assertSee('2 sessions');
        $this->postJson($swap, $payload)->assertOk();
        $this->assertSame([$busy->id => 2], $source->refresh()->homeroomAssignments());
        $this->assertSame([$current->id => 2], $target->refresh()->homeroomAssignments());
        $this->postJson(route('homeroom-teachers.class-swap', [$source, $busy]), [
            'candidate' => $free->id, 'expected_sessions' => 2, 'target_sessions' => 0, 'sessions' => 1,
        ])->assertOk();
        $this->assertSame([$busy->id => 1, $free->id => 1], $source->refresh()->homeroomAssignments());
    }

    public function test_admin_can_swap_reduce_end_and_fill_khmer_homerooms_without_changing_prior_months(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        [$first, $second, $replacement] = User::factory()->count(3)->create([
            'role' => 'teacher', 'program' => 'Khmer', 'status' => 'active',
        ])->all();
        $english = User::factory()->create(['role' => 'teacher', 'program' => 'English', 'status' => 'active']);
        $month = today(config('classrooms.timezone'))->startOfMonth();
        $previous = $month->copy()->subMonth();
        $classes = collect(['A' => $first, 'B' => $second])->map(fn (User $teacher, string $section) => ClassGroup::create([
            'name' => $section === 'A' ? 'Grade 7' : 'Grade 8',
            'grade' => $section === 'A' ? 7 : 8,
            'section' => $section, 'program' => 'Khmer', 'status' => 'active',
            'homeroom_teacher_id' => $teacher->id, 'homeroom_starts_on' => $previous->toDateString(),
        ]));
        [$a, $b] = $classes->values()->all();
        $morningB = SchoolClass::create([
            'name' => 'Grade 8', 'section' => 'B', 'program' => 'Khmer', 'session' => 'Morning',
            'class_group_id' => $b->id, 'teacher_id' => $first->id, 'capacity' => 30,
        ]);
        $morningA = SchoolClass::create([
            'name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning',
            'class_group_id' => $a->id, 'teacher_id' => $first->id, 'capacity' => 30,
        ]);
        $afternoonA = $morningA->replicate()->fill(['session' => 'Afternoon']);
        $afternoonA->save();

        $index = route('homeroom-teachers.index');
        $this->actingAs($first)->get($index)->assertForbidden();
        $aUrl = route('homeroom-teachers.update', $a);
        $swap = [
            'action' => 'swap', 'expected_teacher' => $first->id, 'expected_sessions' => 2,
            'target' => $b->id.':'.$second->id.':2',
        ];
        $this->actingAs($admin)->postJson($aUrl, $swap + ['sessions_to_swap' => 1])->assertUnprocessable();
        foreach ([$morningA, $afternoonA, $morningB] as $class) {
            Subject::create(['name' => 'English', 'code' => 'ENG-'.$class->id, 'teacher_id' => $first->id, 'school_class_id' => $class->id]);
        }
        $this->postJson($aUrl, $swap + ['sessions_to_swap' => 1])->assertUnprocessable();
        foreach ([$morningA, $morningB] as $class) {
            Subject::create(['name' => 'Biology', 'code' => 'BIO-'.$class->id, 'teacher_id' => $second->id, 'school_class_id' => $class->id]);
        }
        Subject::create(['name' => 'History', 'code' => 'HIS-'.$morningA->id, 'teacher_id' => $replacement->id, 'school_class_id' => $morningA->id]);
        $this->actingAs($admin)->get(route('homeroom-teachers.index', ['teacher' => $first->id]))->assertOk()
            ->assertSee(['Classes taught', 'Swap teachers', 'Swap 1 session', 'Swap 2 sessions', $first->name, $b->display_name, 'All Khmer classes', 'Free', 'Busy'])
            ->assertSee('data-teaching-sessions="2"  hidden', false)
            ->assertSee('data-swap-sessions="1"', false)
            ->assertDontSee($english->name);
        $this->get(route('homeroom-teachers.index', ['search' => $replacement->name]))
            ->assertOk()->assertSee($replacement->name)->assertDontSee($first->name);

        $this->postJson($aUrl, $swap + ['sessions_to_swap' => 1])->assertOk();
        $this->assertSame([$first->id => 1, $second->id => 1], $a->refresh()->homeroomAssignments());
        $this->assertSame([$second->id => 1, $first->id => 1], $b->refresh()->homeroomAssignments());
        $homerooms = app(KhmerHomerooms::class);
        $this->assertSame(2000, $homerooms->allowance($first->id, $month));
        $this->assertSame(2000, $homerooms->allowance($second->id, $month));
        $remaining = array_replace($swap, ['expected_sessions' => 1, 'target' => $b->id.':'.$second->id.':1']);
        $this->postJson($aUrl, $remaining + ['sessions_to_swap' => 2])->assertUnprocessable();
        $this->postJson($aUrl, $remaining + ['sessions_to_swap' => 1])->assertOk();
        $afternoonB = $morningB->replicate()->fill(['session' => 'Afternoon']);
        $afternoonB->save();
        Subject::create(['name' => 'English', 'code' => 'ENG-'.$afternoonB->id, 'teacher_id' => $first->id, 'school_class_id' => $afternoonB->id]);
        $this->postJson(route('homeroom-teachers.update', $b), array_replace($swap, [
            'target' => $a->id.':'.$second->id.':2',
        ]) + ['sessions_to_swap' => 2])->assertOk();
        $this->get(route('homeroom-teachers.index', ['teacher' => $first->id]))->assertOk()
            ->assertSee('data-swap-sessions="2"  hidden disabled', false);
        $this->postJson($aUrl, $swap + ['sessions_to_swap' => 1])->assertUnprocessable();
        $this->postJson($aUrl, $swap + ['sessions_to_swap' => 2])->assertOk()
            ->assertJsonPath('message', 'Swapped 2 homeroom sessions. '.$first->name.' moved to '.$b->display_name
                .' and '.$second->name.' moved to '.$a->display_name.'.');
        $this->assertEquals($second->id, $a->refresh()->homeroom_teacher_id);
        $this->assertEquals($first->id, $b->refresh()->homeroom_teacher_id);
        $this->get(route('homeroom-teachers.index', ['teacher' => $first->id]))->assertOk()
            ->assertSee('Swap from '.$b->display_name.' to another class.')
            ->assertDontSee('Swap from '.$a->display_name.' to another class.');

        $stop = ['action' => 'stop', 'expected_teacher' => $second->id, 'expected_sessions' => 2, 'sessions_to_stop' => 1];
        $this->postJson($aUrl, $stop)->assertOk();
        $this->postJson($aUrl, $stop)->assertUnprocessable();
        $this->get(route('homeroom-teachers.index', ['teacher' => $second->id]))
            ->assertOk()->assertSee(['1 paid session', '$10.00 this month', 'Stop 1 session (end assignment)'])
            ->assertDontSee('Stop 2 sessions');
        $this->assertSame(1000, $homerooms->allowance($second->id, $month));
        $this->assertSame(2000, $homerooms->allowance($second->id, $previous));
        $this->postJson($aUrl, array_replace($stop, ['expected_sessions' => 1]))->assertOk();
        $this->assertNull($a->refresh()->homeroom_teacher_id);
        $this->assertSame(0, $homerooms->allowance($second->id, $month));
        $this->get(route('class-groups.show', $a))->assertOk()->assertSee('Find homeroom teacher');
        $classList = route('homeroom-teachers.index', ['view' => 'classes']);
        $this->get($classList)->assertOk()
            ->assertSee([$a->display_name, $b->display_name, 'Find teacher'])
            ->assertSee('text-bg-danger">Unassigned', false)
            ->assertSee('text-bg-success">Assigned', false);

        $this->get(route('homeroom-teachers.index', ['view' => 'classes', 'vacancy' => $a->id]))
            ->assertOk()->assertSee('Assign homeroom to '.$replacement->name)
            ->assertDontSee(['Assign homeroom to '.$first->name, 'Assign homeroom to '.$english->name]);
        $assign = ['action' => 'assign', 'expected_teacher' => 0, 'expected_sessions' => 0];
        $this->postJson($aUrl, $assign + ['teacher_id' => $first->id])->assertUnprocessable();
        $this->postJson($aUrl, $assign + ['teacher_id' => $english->id])->assertNotFound();
        $this->postJson($aUrl, $assign + ['teacher_id' => $replacement->id])->assertOk();
        $this->get($classList)->assertOk()->assertSee($replacement->name)->assertDontSee('Find teacher');
        $this->assertSame(2000, $homerooms->allowance($replacement->id, $month));
        $this->assertSame(0, $homerooms->allowance($replacement->id, $previous));
    }
}
