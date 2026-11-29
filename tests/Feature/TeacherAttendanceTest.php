<?php
namespace Tests\Feature;
use App\Models\Attendance;
use App\Models\TeacherAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class TeacherAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_monthly_attendance_search_matches_teacher_name_prefixes(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        foreach (['Alice Search', 'Joan Alice', 'A_percent'] as $name) {
            User::factory()->create(['name' => $name, 'role' => 'teacher', 'program' => 'English', 'status' => 'active']);
        }

        $route = fn ($search) => route('teacher-attendance.monthly', ['search' => $search, 'program' => 'English']);
        $this->actingAs($admin)->get($route('a'))->assertOk()
            ->assertSee('Alice Search')->assertSee('A_percent')->assertDontSee('Joan Alice');
        $this->get($route('A_'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSee('id="teacher-attendance-results"', false)->assertSee('A_percent')->assertDontSee('Alice Search');
    }

    public function test_attendance_workspace_uses_real_filtered_history_and_marks_empty_days(): void {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer', 'status' => 'active']);
        $other = User::factory()->create(['role' => 'teacher', 'program' => 'English', 'status' => 'active']);
        $date = today()->toDateString();
        foreach ([[$teacher, 'Khmer', 'present'], [$other, 'English', 'absent']] as [$person, $program, $status]) {
            TeacherAttendance::create(['teacher_id' => $person->id, 'date' => $date, 'program' => $program, 'status' => $status, 'recorded_by' => $admin->id]);
        }
        $this->actingAs($admin)->get(route('modules.index', ['module' => 'teachers', 'attendance_program' => 'Khmer']))
            ->assertOk()->assertSee('Attendance trend')->assertSee('Attendance by program')->assertSee('Recent attendance')
            ->assertViewHas('attendance', function ($data) use ($teacher) {
                $insights = $data['insights'];
                return $insights['trend']->count() === 7 && $insights['trend']->last()['rate'] === 100
                    && $insights['trend']->first()['rate'] === null
                    && $insights['programs']->count() === 1 && $insights['programs']->first()['recorded'] === 1
                    && $insights['recent']->first()->teacher_id === $teacher->id;
            });
    }

    public function test_teacher_directory_includes_attendance_with_independent_filters_and_save_return(): void {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer', 'status' => 'active']);
        $this->actingAs($admin)->get(route('modules.index', ['module' => 'teachers', 'search' => $teacher->name, 'attendance_program' => 'Khmer']))
            ->assertOk()->assertSee($teacher->name)->assertSee('Attendance &amp; notes', false)
            ->assertSee('Save teacher attendance')->assertSee('attendance_date')->assertDontSee('Teacher sections');
        $this->post(route('teacher-attendance.store'), [
            'date' => today()->toDateString(), 'program' => 'Khmer', 'return_to' => 'teachers', 'attendance_page' => 1,
            'records' => [['teacher_id' => $teacher->id, 'status' => 'present']],
        ])->assertSessionHasNoErrors()->assertRedirect(route('modules.index', ['module' => 'teachers', 'attendance_date' => today()->toDateString(), 'attendance_program' => 'Khmer', 'attendance_page' => 1]).'#teacher-attendance');
        $this->assertDatabaseHas('teacher_attendances', ['teacher_id' => $teacher->id, 'status' => 'present']);
    }

    public function test_admin_marks_all_programs_and_updates_without_duplicates_or_student_changes(): void {
        $admin = User::factory()->create(['role'=>'administrator']);
        $teachers = collect(['Khmer','English','Chinese','Japan'])->map(fn ($program) => User::factory()->create(['role'=>'teacher','program'=>$program,'status'=>'active']));
        $this->actingAs($admin)->get(route('teacher-attendance.index'))->assertOk()->assertSee('Unmarked');
        $rows = $teachers->values()->map(fn ($t,$i) => ['teacher_id'=>$t->id,'status'=>['present','absent','late','excused'][$i],'notes'=>'Test'])->all();
        $this->post(route('teacher-attendance.store'), ['date'=>today()->toDateString(),'records'=>$rows])->assertSessionHasNoErrors();
        $this->assertSame(4, TeacherAttendance::count());
        $this->assertSame(0, Attendance::count());
        $rows[0]['status']='late';
        $this->post(route('teacher-attendance.store'), ['date'=>today()->toDateString(),'records'=>$rows])->assertSessionHasNoErrors();
        $this->assertSame(4, TeacherAttendance::count());
        $this->get(route('teacher-attendance.index',['program'=>'Chinese']))->assertOk()->assertSee($teachers[2]->name)->assertDontSee($teachers[0]->email);
        $this->get('/dashboard')->assertOk()->assertSee('Teacher attendance report');
        $this->getJson('/dashboard/data')->assertOk();
    }
    public function test_access_and_invalid_inputs_do_not_create_records(): void {
        $admin = User::factory()->create(['role'=>'administrator']);
        $teacher = User::factory()->create(['role'=>'teacher','program'=>'Khmer','status'=>'active']);
        $data=['date'=>today()->toDateString(),'records'=>[['teacher_id'=>$teacher->id,'status'=>'present']]];
        $reportFilters = ['date' => $data['date'], 'session' => 'Morning'];
        $scheduleUrl = route('timetables.index', ['view' => 'teachers']);
        $this->actingAs($teacher)->get(route('teacher-attendance.index', $reportFilters))->assertRedirect($scheduleUrl);
        $this->get($scheduleUrl)->assertOk()->assertViewHas('selected', $teacher->id)
            ->assertDontSee('Overall teacher attendance');
        $this->get(route('reports', $reportFilters))
            ->assertRedirect(route('teacher-attendance.monthly', $reportFilters));
        $this->post(route('teacher-attendance.store'),$data)->assertForbidden();
        foreach (['parent','student'] as $role) {
            $user=User::factory()->create(['role'=>$role]);
            $this->actingAs($user)->get(route('teacher-attendance.index'))->assertForbidden();
            $this->post(route('teacher-attendance.store'),$data)->assertForbidden();
        }
        $this->actingAs($admin)->post(route('teacher-attendance.store'),array_replace($data,['date'=>today()->addDay()->toDateString()]))->assertSessionHasErrors('date');
        $this->post(route('teacher-attendance.store'),$data+['program'=>'Chinese'])->assertSessionHasErrors('records');
        $this->post(route('teacher-attendance.store'),['date'=>today()->toDateString(),'records'=>[['teacher_id'=>$admin->id,'status'=>'present']]])->assertSessionHasErrors('records');
        $this->post(route('teacher-attendance.store'),['date'=>today()->toDateString(),'records'=>[['teacher_id'=>$teacher->id,'status'=>'invalid']]])->assertSessionHasErrors();
        $this->assertSame(0,TeacherAttendance::count());
    }
    public function test_date_history_keeps_program_snapshot_and_unmarked_is_not_absent(): void {
        $admin=User::factory()->create(['role'=>'administrator']);
        $teacher=User::factory()->create(['role'=>'teacher','program'=>'Khmer','status'=>'active']);
        $date=today()->subDay()->toDateString();
        $this->actingAs($admin)->post(route('teacher-attendance.store'),['date'=>$date,'records'=>[['teacher_id'=>$teacher->id,'status'=>'present']]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('teacher_attendances', ['teacher_id'=>$teacher->id, 'program'=>'Khmer', 'status'=>'present']);
        $teacher->update(['program'=>'English']);
        $this->get(route('teacher-attendance.index',['date'=>$date,'program'=>'Khmer']))->assertOk()->assertSee($teacher->email)->assertViewHas('counts',fn ($counts)=>$counts['present']===1);
        $this->get(route('teacher-attendance.index'))->assertOk()->assertViewHas('records',fn ($records)=>$records->isEmpty());
        $this->post(route('teacher-attendance.store'),['date'=>today()->toDateString(),'records'=>[['teacher_id'=>$teacher->id,'status'=>null]]])->assertSessionHasNoErrors();
        $this->assertSame(1,TeacherAttendance::count());
    }
}
