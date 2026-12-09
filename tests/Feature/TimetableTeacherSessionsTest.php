<?php

namespace Tests\Feature;

use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableTeacherSessionsTest extends TestCase
{
    use RefreshDatabase;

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
            ->assertSee($teacher->name)->assertSee('Morning · English')->assertSee('Afternoon · Khmer');
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Chinese'])
            ->assertUnprocessable()->assertJsonValidationErrors('teacher_session_programs');
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Khmer'])->assertNoContent();
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'English'])
            ->assertUnprocessable()->assertJsonValidationErrors('slot');

        $assignments = $teacher->fresh()->teacher_session_programs;
        $this->assertSame($existing, $assignments['Morning']);
        $this->assertSame('Khmer', $assignments['Afternoon']['program']);
    }
}
