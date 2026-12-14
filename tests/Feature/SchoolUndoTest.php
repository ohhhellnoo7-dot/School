<?php

namespace Tests\Feature;

use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SchoolUndoTest extends TestCase
{
    use RefreshDatabase;

    public function test_score_saves_restore_one_batch_at_a_time_and_reject_later_edits(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'Z', 'program' => 'Khmer']);
        $students = Student::factory()->count(2)->create(['school_class_id' => $class->id]);
        $subject = $class->subjects()->create(['name' => 'Math', 'code' => 'M7Z', 'teacher_id' => $teacher->id]);
        $this->actingAs($teacher)->get('/school/examinations?class='.$class->id)->assertOk()->assertSee('id="school-undo"', false);
        $steps = [];
        foreach ([30, 35, 40] as $mark) {
            $this->post(route('teacher.scores.store', $class->id), [
                'month' => '2026-12', 'scores' => ['subject'.$subject->id => array_fill_keys($students->modelKeys(), $mark)],
            ])->assertSessionHasNoErrors()->assertRedirect();
            $steps[] = $this->getJson(route('undo.latest'))->json('step.id');
        }
        $this->postJson(route('undo.restore'), ['step' => $steps[0]])->assertUnprocessable();
        $this->postJson(route('undo.restore'), ['step' => $steps[2]])->assertOk();
        $this->assertSame(2, DB::table('grades')->where('marks', 35)->count());
        DB::table('grades')->where('student_id', $students[0]->id)->update(['marks' => 41]);
        $this->postJson(route('undo.restore'), ['step' => $steps[1]])->assertUnprocessable();
        $this->assertDatabaseHas('grades', ['student_id' => $students[0]->id, 'marks' => 41]);
        $this->assertDatabaseHas('grades', ['student_id' => $students[1]->id, 'marks' => 35]);
        $this->assertDatabaseCount('school_undo_buffer', 0);
    }
}
