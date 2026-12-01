<?php

namespace Tests\Feature;

use App\Models\ClassAttendance;
use App\Models\Classroom;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClassAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $room = Classroom::create(['room_number' => '10B', 'name' => 'Room 10B', 'capacity' => 40, 'status' => 'active']);
        $classes = [];
        foreach (['Morning', 'Afternoon'] as $session) {
            $class = SchoolClass::create(['name' => 'Grade 10', 'section' => $session, 'program' => 'Khmer', 'session' => $session, 'teacher_id' => $teacher->id]);
            $subject = Subject::create(['name' => 'Mathematics '.$session, 'code' => 'MATH-'.$session, 'school_class_id' => $class->id, 'teacher_id' => $teacher->id]);
            DB::table('schedules')->insert(['school_class_id' => $class->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
                'classroom_id' => $room->id, 'room' => $room->room_number, 'day' => 'Monday', 'starts_at' => $session === 'Morning' ? '07:00' : '13:00',
                'ends_at' => $session === 'Morning' ? '08:00' : '14:00', 'entry_type' => 'academic', 'academic_year' => '2026-2027']);
            $classes[$session] = $class;
        }
        $student = Student::factory()->create(['school_class_id' => $classes['Morning']->id]);
        $student->studyClasses()->attach($classes['Afternoon']->id);

        return [$admin, $teacher, $room, $classes, $student];
    }

    public function test_class_records_are_separate_and_monthly_sheet_follows_program_and_session(): void
    {
        [$admin, $teacher, $room, $classes, $student] = $this->fixture();
        $this->actingAs($admin);
        foreach (['Morning' => 'present', 'Afternoon' => 'absent'] as $session => $status) {
            $this->post(route('classrooms.attendance.store', $room), [
                'school_class_id' => $classes[$session]->id, 'attendance_date' => '2026-11-09',
                'statuses' => [$student->id => $status],
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertDatabaseCount('class_attendances', 2);
        $this->assertDatabaseCount('attendances', 0);
        $response = $this->get(route('classrooms.show', ['classroom' => $room, 'date' => '2026-11-09', 'program' => 'Khmer', 'session' => 'Morning', 'attendance_month' => '2026-11']));
        $response->assertOk()->assertSee('Student attendance')->assertSee('Mathematics Morning')->assertDontSee('Mathematics Afternoon')
            ->assertSee('Yes — enrolled')->assertViewHas('classAttendance', fn ($rows) => $rows->count() === 1 && $rows->first()->status === 'present');
        $this->get(route('classrooms.show', ['classroom' => $room, 'date' => '2026-11-09', 'program' => 'Khmer', 'session' => 'Afternoon']))
            ->assertOk()->assertViewHas('classAttendance', fn ($rows) => $rows->first()->status === 'absent');
        $this->get(route('classrooms.show', ['classroom' => $room, 'attendance_month' => '2028-02']))
            ->assertOk()->assertViewHas('attendanceMonth', fn ($month) => $month->daysInMonth === 29);
        $this->post(route('classrooms.attendance.store', $room), ['school_class_id' => $classes['Morning']->id,
            'attendance_date' => '2026-11-09', 'statuses' => [$student->id => 'late']])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('class_attendances', 2);
        $this->post(route('classrooms.attendance.store', $room), ['school_class_id' => $classes['Morning']->id,
            'attendance_date' => '2026-11-09', 'statuses' => [$student->id => '']])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('class_attendances', 1);
    }

    public function test_writes_reject_unenrolled_students_other_rooms_and_unauthorized_users(): void
    {
        [$admin, $teacher, $room, $classes, $student] = $this->fixture();
        $other = SchoolClass::create(['name' => 'Grade 11', 'section' => 'C', 'program' => 'Khmer', 'session' => 'Morning']);
        $outsider = Student::factory()->create(['school_class_id' => $other->id]);
        $payload = ['school_class_id' => $classes['Morning']->id, 'attendance_date' => '2026-11-09', 'statuses' => [$student->id => 'present']];
        $this->actingAs($admin)->post(route('classrooms.attendance.store', $room), array_replace($payload, ['statuses' => [$student->id => 'present', $outsider->id => 'absent']]))
            ->assertSessionHasErrors('statuses');
        $this->assertDatabaseCount('class_attendances', 0);
        $this->post(route('classrooms.attendance.store', $room), array_replace($payload, ['school_class_id' => $other->id]))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'parent']))->post(route('classrooms.attendance.store', $room), $payload)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'teacher']))->post(route('classrooms.attendance.store', $room), $payload)->assertForbidden();
        $this->actingAs($teacher)->post(route('classrooms.attendance.store', $room), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('class_attendances', 1);
    }

    public function test_dashboard_follows_current_class_and_allows_a_teacher_to_correct_its_marks(): void
    {
        [, $teacher, , $classes, $student] = $this->fixture();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-16 07:30'));
        $morning = DB::table('schedules')->where('school_class_id', $classes['Morning']->id)->value('id');
        $url = route('dashboard.class-attendance.update', [$morning, $student]);
        $payload = ['attendance_date' => '2026-11-16', 'status' => 'present'];
        \App\Models\Attendance::create(['student_id' => $student->id, 'date' => '2026-11-16', 'status' => 'absent']);

        $this->actingAs($teacher)->get('/dashboard')->assertOk()
            ->assertSee('value="absent" selected>Absent', false)
            ->assertDontSee('Daily attendance · Absent')
            ->assertSee(route('students.show', $student))
            ->assertSee($student->student_number)
            ->assertViewHas('classAttendancePeriod', fn ($period) => $period->id === $morning)
            ->assertViewHas('classAttendanceStudents', fn ($students) => $students->modelKeys() === [$student->id]);
        $this->putJson($url, $payload)->assertNoContent();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-16 13:30'));
        $this->getJson('/dashboard/data')->assertOk()
            ->assertJsonPath('html', fn ($html) => str_contains($html, 'Mathematics Afternoon · 13:00–14:00'));
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-17 13:30'));
        $this->getJson(route('dashboard.data', [
            'class_attendance_date' => '2026-11-16',
            'class_attendance_period' => $morning,
        ]))->assertOk()->assertJsonPath('html', fn ($html) => str_contains($html, $url)
            && str_contains($html, $student->student_number));
        $this->putJson($url, [...$payload, 'status' => 'late'])->assertNoContent();
        $this->assertDatabaseCount('class_attendances', 1);
        $this->assertSame('late', ClassAttendance::firstOrFail()->status);

        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->putJson($url, $payload)->assertNotFound();
    }

    public function test_teacher_can_filter_the_daily_report_and_its_details_by_class(): void
    {
        [, $teacher, , $classes, $student] = $this->fixture();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-16 13:30'));
        $otherStudent = Student::factory()->create(['school_class_id' => $classes['Afternoon']->id]);
        \App\Models\Attendance::create(['student_id' => $otherStudent->id, 'date' => '2026-11-16', 'status' => 'present']);
        $this->actingAs($teacher);

        foreach (['Morning' => 'present', 'Afternoon' => 'absent'] as $session => $status) {
            $period = DB::table('schedules')->where('school_class_id', $classes[$session]->id)->value('id');
            $this->putJson(route('dashboard.class-attendance.update', [$period, $student]), [
                'attendance_date' => '2026-11-16', 'status' => $status,
            ])->assertNoContent();
        }

        $filter = ['date' => '2026-11-16', 'attendance_class' => $classes['Morning']->id];
        $this->getJson(route('dashboard.data', $filter))->assertOk()
            ->assertJsonPath('charts.attendance', [1, 0, 0, 0])
            ->assertJsonPath('summary.attendanceCount', 1);
        $this->get(route('attendance.people', ['kind' => 'students', 'status' => 'present'] + $filter))
            ->assertOk()->assertSee($student->name)->assertDontSee($otherStudent->name);
        $this->getJson(route('dashboard.data', ['attendance_class' => max($classes['Morning']->id, $classes['Afternoon']->id) + 1]))
            ->assertNotFound();
    }

    public function test_dashboard_attendance_automatically_populates_sheets_and_class_marks_take_priority(): void
    {
        [$admin, $teacher, $room, $classes, $student] = $this->fixture();
        $daily = \App\Models\Attendance::create(['student_id' => $student->id, 'date' => '2026-11-30', 'status' => 'present']);
        \App\Models\Attendance::create(['student_id' => $student->id, 'date' => '2026-10-31', 'status' => 'excused']);
        $url = route('classrooms.show', ['classroom' => $room, 'date' => '2026-11-30', 'program' => 'Khmer', 'session' => 'Morning']);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('attendance-cell-present')
            ->assertViewHas('classAttendance', fn ($rows) => $rows->count() === 1 && $rows->first()->status === 'present' && $rows->first()->source === 'daily');
        // Bulk dashboard writes bypass model events; the sheet must still reflect them.
        DB::table('attendances')->where('id', $daily->id)->update(['status' => 'late']);
        $this->get($url)->assertOk()->assertSee('attendance-cell-late')
            ->assertViewHas('classAttendance', fn ($rows) => $rows->first()->status === 'late');
        $payload = ['school_class_id' => $classes['Morning']->id, 'attendance_date' => '2026-11-30', 'statuses' => [$student->id => 'absent']];
        $this->post(route('classrooms.attendance.store', $room), $payload)->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('attendance-cell-absent')
            ->assertViewHas('classAttendance', fn ($rows) => $rows->count() === 1 && $rows->first()->status === 'absent');
        $this->get(route('classrooms.show', ['classroom' => $room, 'date' => '2026-11-30', 'program' => 'Khmer', 'session' => 'Afternoon']))
            ->assertOk()->assertViewHas('classAttendance', fn ($rows) => $rows->first()->status === 'late');
        $this->post(route('classrooms.attendance.store', $room), array_replace($payload, ['statuses' => [$student->id => '']]))->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertViewHas('classAttendance', fn ($rows) => $rows->first()->status === 'late' && $rows->first()->source === 'daily');
        $this->assertDatabaseCount('class_attendances', 0);
    }
}
