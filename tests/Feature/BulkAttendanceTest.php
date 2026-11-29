<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Student;
use App\Models\StudentExcuse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkAttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-20 10:00'));
    }

    public function test_selected_session_marks_only_enrolled_students_and_preserves_late_records(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $morning = \App\Models\SchoolClass::create(['name' => 'Morning class', 'section' => 'A', 'session' => 'Morning']);
        $afternoon = \App\Models\SchoolClass::create(['name' => 'Afternoon class', 'section' => 'A', 'session' => 'Afternoon']);
        $unmarked = Student::factory()->create(['school_class_id' => $morning->id]);
        $late = Student::factory()->create(['school_class_id' => $morning->id]);
        $other = Student::factory()->create(['school_class_id' => $afternoon->id]);
        Attendance::create(['student_id' => $late->id, 'date' => today(), 'status' => 'late', 'notes' => 'Arrived late']);
        Attendance::create(['student_id' => $other->id, 'date' => today(), 'status' => 'absent']);

        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('id="student-bulk-session"', false);
        foreach (range(1, 2) as $attempt) {
            $this->post(route('dashboard.attendance.all-present'), ['session' => 'Morning'])
                ->assertRedirect(route('dashboard', ['session' => 'Morning']));
            $this->assertDatabaseHas('attendances', ['student_id' => $unmarked->id, 'status' => 'present']);
            $this->assertDatabaseHas('attendances', ['student_id' => $late->id, 'status' => 'late', 'notes' => 'Arrived late']);
            $this->assertDatabaseHas('attendances', ['student_id' => $other->id, 'status' => 'absent']);
        }
        $this->assertDatabaseCount('attendances', 3);
        $this->postJson(route('dashboard.attendance.all-present'), ['session' => 'Invalid'])->assertUnprocessable();
    }

    public function test_random_attendance_saves_balanced_totals_without_duplicates_or_changing_history(): void
    {
        $admin = User::factory()->create();
        $admin->role = 'administrator';
        $admin->save();
        $students = Student::factory()->count(20)->create();
        Attendance::create(['student_id' => $students[0]->id, 'date' => today()->subDay(), 'status' => 'excused']);
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('5% excused')->assertDontSee('attendance-status-item');
        foreach (range(1, 2) as $attempt) {
            $this->post(route('dashboard.attendance.random'))->assertRedirect(route('dashboard'))->assertSessionHas('success');
            $this->assertSame(20, Attendance::whereDate('date', today())->count());
            $excused = Attendance::whereDate('date', today())->where('status', 'excused')->firstOrFail();
            $this->assertDatabaseCount('student_excuses', 1);
            $reason = StudentExcuse::where('student_id', $excused->student_id)->sole()->reason;
            $this->assertContains($reason, StudentExcuse::RANDOM_REASONS);
            $this->getJson(route('students.excuses.count'))->assertExactJson(['count' => 1]);
            $report = $this->get(route('students.excuses.index', ['date' => today()->toDateString()]))
                ->assertOk()->assertSee($excused->student->name)
                ->assertSee($reason)->assertDontSee('Generated reason');
            $this->postJson(route('students.excuses.seen'), [
                'through' => $report->headers->get('X-Excuse-Notifications-Through'),
            ])->assertNoContent();
            $admin->refresh();
            $this->getJson(route('students.excuses.count'))->assertExactJson(['count' => 0]);
            $this->getJson('/dashboard/data')->assertOk()
                ->assertJsonPath('summary.presentCount', 14)
                ->assertJsonPath('summary.lateCount', 3)
                ->assertJsonPath('summary.absentCount', 2)
                ->assertJsonPath('charts.attendance', [14, 2, 3, 1]);
        }
        $this->assertSame(1, Attendance::whereDate('date', today()->subDay())->where('status', 'excused')->count());
        $this->post(route('dashboard.attendance.all-present'))->assertRedirect();
        $this->get(route('students.excuses.index', ['date' => today()->toDateString()]))
            ->assertOk()->assertSee('No excuse requests for this date.');
        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->post(route('dashboard.attendance.random'))->assertForbidden();
    }

    public function test_admin_can_mark_every_student_present_today_without_duplicates_or_changing_history(): void
    {
        $admin = User::factory()->create();
        $admin->role = 'administrator';
        $admin->save();
        $students = Student::factory()->count(4)->create();
        foreach (['absent', 'late', 'excused'] as $index => $status) {
            Attendance::create(['student_id' => $students[$index]->id, 'date' => today(), 'status' => $status, 'notes' => 'Original note']);
        }
        Attendance::create(['student_id' => $students[0]->id, 'date' => today()->subDay(), 'status' => 'absent']);
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('Mark all present today');
        foreach (range(1, 2) as $attempt) {
            $this->post(route('dashboard.attendance.all-present'))->assertRedirect(route('dashboard'))->assertSessionHas('success');
            $this->assertSame(4, Attendance::whereDate('date', today())->count());
            $this->assertSame(3, Attendance::whereDate('date', today())->where('status', 'present')->count());
            $this->assertDatabaseHas('attendances', ['student_id' => $students[1]->id, 'status' => 'late', 'notes' => 'Original note']);
        }
        $this->assertDatabaseHas('attendances', ['student_id' => $students[0]->id, 'status' => 'present', 'notes' => 'Original note']);
        $this->assertSame(1, Attendance::whereDate('date', today()->subDay())->where('status', 'absent')->count());
        $this->getJson('/dashboard/data')->assertOk()->assertJsonPath('summary.presentCount', 3)->assertJsonPath('summary.absentCount', 0);
    }

    public function test_guests_and_non_admin_roles_cannot_mark_all_present(): void
    {
        $student = Student::factory()->create();
        $this->post(route('dashboard.attendance.all-present'))->assertRedirect('/login');
        foreach (['teacher', 'parent', 'student'] as $role) {
            $user = User::factory()->create();
            $user->role = $role;
            $user->save();
            $this->actingAs($user)->post(route('dashboard.attendance.all-present'))->assertForbidden();
            $this->get('/dashboard')->assertOk()->assertDontSee('Mark all present today');
        }
        $this->assertDatabaseCount('attendances', 0);
    }
}
