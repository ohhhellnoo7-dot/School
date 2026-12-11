<?php

namespace Tests\Feature;

use App\Models\{Classroom, SchoolClass, Subject, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableTeacherSessionsTest extends TestCase
{
    use RefreshDatabase;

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

        $assignments = $teacher->fresh()->teacher_session_programs;
        $this->assertSame($existing, $assignments['Morning']);
        $this->assertSame('Khmer', $assignments['Afternoon']['program']);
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
}
