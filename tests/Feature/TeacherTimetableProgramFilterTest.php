<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherTimetableProgramFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_rows_follow_configured_sessions_for_every_program_and_live_refresh(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        foreach (['Japan' => ['Evening'], 'Custom' => ['Afternoon'], 'Khmer' => ['Morning', 'Afternoon', 'Evening']] as $program => $sessions) {
            \App\Models\Program::updateOrCreate(['name' => $program], ['sessions' => $sessions]);
            $teacher = User::factory()->create(['role' => 'teacher', 'program' => $program]);
            foreach ([['view' => 'teachers', 'program' => $program], ['view' => 'teachers', 'teacher' => $teacher->id], ['view' => 'classrooms', 'program' => $program]] as $filters) {
                $page = $this->get(route('timetables.index', $filters))->assertOk();
                $html = $this->getJson(route('timetables.data', $filters))->assertOk()->json('html');
                foreach (['Morning', 'Afternoon', 'Evening'] as $session) {
                    if (in_array($session, $sessions, true)) {
                        $page->assertSee($session.' schedule');
                        $this->assertStringContainsString($session.' schedule', $html);
                    } else {
                        $page->assertDontSee($session.' schedule');
                        $this->assertStringNotContainsString($session.' schedule', $html);
                    }
                }
            }
        }
    }

    public function test_program_menu_filters_teachers_and_preserves_the_program_and_academic_year(): void
    {
        $admin = User::factory()->create(['role'=>'administrator']);
        $teachers = collect(['Khmer','English','Chinese'])->mapWithKeys(fn ($program) => [$program=>User::factory()->create(['role'=>'teacher','program'=>$program,'name'=>$program.' Filter Teacher'])]);
        foreach ($teachers as $program=>$teacher) {
            $response = $this->actingAs($admin)->get(route('timetables.index',['view'=>'teachers','program'=>$program,'academic_year'=>'2026-2027']))
                ->assertOk()->assertSee('data-teacher-program-menu',false)->assertSee($teacher->name)
                ->assertSee('value="'.$program.'" selected',false)
                ->assertViewHas('teacherProgram', $program)
                ->assertViewHas('selected',$teacher->id)->assertViewHas('academicYear','2026-2027');
            // The separate unassigned teachers dialog intentionally lists all programs.
            $response->assertViewHas('teachers', fn ($choices) => $choices->modelKeys() === [$teacher->id]);
            foreach ($teachers->except($program) as $other) $response->assertDontSee('data-name="'.$other->name.'"', false);
            if ($program === 'Khmer') $response->assertSee('Morning schedule')->assertSee('Afternoon schedule')->assertDontSee('Evening schedule')->assertDontSee('17:30');
            elseif ($program === 'Chinese') $response->assertSee('Evening schedule')->assertDontSee('Morning schedule')->assertDontSee('Afternoon schedule');
            else $response->assertSee('Evening schedule');
            $data = $this->getJson(route('timetables.data',['view'=>'teachers','program'=>$program,'teacher'=>$teacher->id]))->assertOk();
            if ($program === 'Chinese') {
                $this->assertStringContainsString('Evening schedule', $data->json('html'));
                $this->assertStringNotContainsString('Morning schedule', $data->json('html'));
                $this->assertStringNotContainsString('Afternoon schedule', $data->json('html'));
                $this->get(route('timetables.index', ['view'=>'teachers', 'teacher'=>$teacher->id]))
                    ->assertOk()->assertSee('Evening schedule')->assertDontSee('Morning schedule')->assertDontSee('Afternoon schedule');
            }
        }
        $this->get(route('timetables.index',['view'=>'teachers','program'=>'Khmer','teacher'=>$teachers['English']->id]))->assertNotFound();
    }

    public function test_teacher_program_is_fixed_and_student_access_is_restricted(): void
    {
        $teacher=User::factory()->create(['role'=>'teacher','program'=>'Khmer']);
        $this->actingAs($teacher)->get(route('timetables.index',['view'=>'teachers','program'=>'Chinese']))->assertOk()
            ->assertViewHas('timetableProgram', 'Khmer')->assertViewHas('selected', $teacher->id)
            ->assertDontSee('All programs')->assertDontSee('data-teacher-program-menu', false);
        $student=User::factory()->create(['role'=>'student']);
        $this->actingAs($student)->get(route('timetables.index'))->assertOk()->assertDontSee('<div class="dropdown" data-teacher-program-menu>',false);
        $this->get(route('timetables.index',['view'=>'teachers','program'=>'Khmer']))->assertNotFound();
    }

    public function test_session_choices_follow_each_programs_working_sessions(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $this->actingAs($admin);
        foreach (['Khmer' => ['Morning', 'Afternoon'], 'English' => ['Morning', 'Afternoon', 'Evening 1', 'Evening 2'], 'Chinese' => ['Evening 1', 'Evening 2']] as $program => $sessions) {
            User::factory()->create(['role' => 'teacher', 'program' => $program]);
            $this->get(route('timetables.index', ['view' => 'teachers', 'program' => $program]))
                ->assertOk()->assertSee('data-teacher-session-menu', false)
                ->assertViewHas('availableTeacherSessions', $sessions);
            foreach ($sessions as $session) {
                $this->get(route('timetables.index', ['view' => 'teachers', 'program' => $program, 'session' => $session]))
                    ->assertOk()->assertViewHas('teacherSession', $session);
            }
            foreach (array_diff(['Morning', 'Afternoon', 'Evening 1', 'Evening 2'], $sessions) as $invalidSession) {
                $this->getJson(route('timetables.data', ['view' => 'teachers', 'program' => $program, 'session' => $invalidSession]))->assertUnprocessable();
            }
        }
    }
}
