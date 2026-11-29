<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\TeacherAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekend_dashboard_and_bulk_actions_use_the_weekend_rosters(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-29 09:00'));
        $admin = User::factory()->create(['role' => 'administrator']);
        $weekendTeacher = User::factory()->create(['name' => 'Weekend Teacher', 'role' => 'teacher', 'status' => 'active']);
        $weekdayTeacher = User::factory()->create(['name' => 'Weekday Teacher', 'role' => 'teacher', 'status' => 'active']);
        \Illuminate\Support\Facades\DB::table('teacher_working_periods')->insert([
            'teacher_id' => $weekendTeacher->id, 'weekday' => 'Sunday', 'start_time' => '08:00', 'end_time' => '11:00', 'unavailable' => false,
        ]);
        $group = \App\Models\ClassGroup::create(['name' => 'Weekend English', 'program' => 'English', 'grade' => 2, 'status' => 'active', 'class_days' => 'weekend']);
        $weekend = SchoolClass::create(['name' => 'Weekend class', 'section' => 'A', 'session' => 'Morning', 'class_group_id' => $group->id]);
        $weekday = SchoolClass::create(['name' => 'Weekday class', 'section' => 'A', 'session' => 'Morning']);
        $weekendStudent = Student::factory()->create(['name' => 'Weekend Student', 'school_class_id' => $weekend->id]);
        $weekdayStudent = Student::factory()->create(['name' => 'Weekday Student', 'school_class_id' => $weekday->id]);
        \App\Models\ClassAttendance::create([
            'school_class_id' => $weekend->id, 'student_id' => $weekendStudent->id,
            'date' => today(), 'status' => 'late', 'recorded_by' => $weekendTeacher->id,
        ]);
        Attendance::create(['student_id' => $weekdayStudent->id, 'date' => today(), 'status' => 'late']);
        Attendance::create(['student_id' => $weekdayStudent->id, 'date' => '2026-11-27', 'status' => 'present']);
        TeacherAttendance::create(['teacher_id' => $weekdayTeacher->id, 'date' => '2026-11-27', 'status' => 'present', 'recorded_by' => $admin->id]);

        $this->actingAs($admin)->get('/dashboard')->assertOk()
            ->assertSee('aria-label="Attendance days · Teacher attendance"', false)
            ->assertSee('aria-label="Attendance days · Student attendance"', false)
            ->assertSee('date=2026-11-27')
            ->assertViewHas('attendanceStudentCount', 1)
            ->assertViewHas('teacherAttendanceTotal', 1);
        $this->get('/dashboard?date=2026-11-27&attendance_menu=students')->assertOk()
            ->assertSeeInOrder(['<details class="attendance-actions"  open >', 'aria-label="Attendance days · Student attendance"'], false);
        $this->getJson('/dashboard/data')->assertOk()
            ->assertJsonPath('charts.attendance', [0, 0, 1, 0])
            ->assertJsonPath('charts.teacherAttendance', [0, 1, 0, 0]);
        $this->getJson('/dashboard/data?date=2026-11-27')->assertOk()
            ->assertJsonPath('charts.attendance', [1, 0, 0, 0])
            ->assertJsonPath('charts.teacherAttendance', [1, 0, 0, 0]);
        $this->get(route('attendance.people', ['kind' => 'students', 'status' => 'late', 'date' => '2026-11-29']))
            ->assertOk()->assertSee('Weekend Student')->assertDontSee('Weekday Student');
        $this->get(route('employee-salaries.attendance', ['date' => '2026-11-29']))
            ->assertOk()->assertSee('Weekend Teacher')->assertSee('Absent')->assertDontSee('Weekday Teacher');

        $this->post(route('dashboard.attendance.all-present'))->assertRedirect();
        $this->post(route('dashboard.teacher-attendance.bulk', 'all-present'))->assertRedirect();
        $this->assertDatabaseHas('attendances', ['student_id' => $weekdayStudent->id, 'status' => 'late']);
        $this->assertDatabaseMissing('teacher_attendances', ['teacher_id' => $weekdayTeacher->id, 'status' => 'absent']);
        $this->assertSame(1, TeacherAttendance::where('teacher_id', $weekdayTeacher->id)->count());
        $this->getJson('/dashboard/data')->assertOk()
            ->assertJsonPath('charts.attendance', [0, 0, 1, 0])
            ->assertJsonPath('charts.teacherAttendance', [1, 0, 0, 0]);
    }

    public function test_session_filters_students_teachers_live_reports_and_bulk_actions(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-20 10:00'));
        $admin = User::factory()->create(['role' => 'administrator']);
        $teachers = [];
        $students = [];
        foreach (['Morning', 'Afternoon', 'Evening'] as $session) {
            $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
            $class = SchoolClass::create(['name' => $session, 'section' => 'A', 'session' => $session, 'teacher_id' => $teacher->id]);
            $student = Student::factory()->create(['school_class_id' => $class->id]);
            Attendance::create(['student_id' => $student->id, 'date' => today(), 'status' => 'absent']);
            TeacherAttendance::create(['teacher_id' => $teacher->id, 'date' => today(), 'status' => 'absent', 'recorded_by' => $admin->id]);
            $teachers[$session] = $teacher;
            $students[$session] = $student;
        }
        // One person can belong to multiple sessions without inflating the all-session count.
        $students['Morning']->studyClasses()->attach($students['Afternoon']->school_class_id);
        $this->actingAs($admin)->getJson('/dashboard/data')->assertOk()
            ->assertJsonPath('summary.attendanceCount', 3)->assertJsonPath('charts.teacherAttendance', [0, 3, 0, 0]);
        foreach (['Morning' => 1, 'Afternoon' => 2, 'Evening' => 1] as $session => $studentCount) {
            $this->get('/dashboard?session='.$session)->assertOk()->assertSee('All sessions')->assertSee('value="'.$session.'" selected', false);
            $this->getJson('/dashboard/data?session='.$session)->assertOk()
                ->assertJsonPath('summary.attendanceCount', $studentCount)
                ->assertJsonPath('charts.attendance', [0, $studentCount, 0, 0])
                ->assertJsonPath('charts.teacherAttendance', [0, 1, 0, 0]);
            $this->get('/teacher-attendance?session='.$session)->assertOk()->assertViewHas('total', 1);
        }
        $this->post(route('dashboard.attendance.all-present'), ['session' => 'Evening'])->assertRedirect(route('dashboard', ['session' => 'Evening']));
        $this->assertSame(1, Attendance::where('status', 'present')->count());
        $this->post(route('dashboard.teacher-attendance.bulk', 'all-present'), ['session' => 'Morning'])->assertRedirect(route('dashboard', ['session' => 'Morning']));
        $this->assertSame(1, TeacherAttendance::where('status', 'present')->count());
        $this->post(route('dashboard.attendance.random'), ['session' => 'Evening'])->assertRedirect();
        $this->post(route('dashboard.teacher-attendance.bulk', 'random'), ['session' => 'Morning'])->assertRedirect();
        $this->assertSame(2, Attendance::where('status', 'absent')->count());
        $this->assertSame(2, TeacherAttendance::where('status', 'absent')->count());
        $this->getJson('/dashboard/data?session=Invalid')->assertUnprocessable();
        $this->postJson(route('dashboard.teacher-attendance.bulk', 'all-present'), ['session' => 'Invalid'])->assertUnprocessable();
    }
}
