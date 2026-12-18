<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Attendance;
use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\Fee;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\TeacherScanAttendance;
use App\Support\SchoolModules;
use Database\Seeders\SchoolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OverviewVisualTest extends TestCase
{
    use RefreshDatabase;

    public function test_teacher_dashboard_focuses_on_teaching_and_attendance_on_initial_load_and_refresh(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-16 09:00'));
        $this->seed(SchoolSeeder::class);
        $teacher = User::where('email', 'teacher@school.test')->firstOrFail();
        $classroom = Classroom::create(['room_number' => 'A-TEST', 'name' => 'Test classroom', 'building' => 'A']);
        Schedule::where('teacher_id', $teacher->id)->where('starts_at', 'like', '08:00%')->update(['classroom_id' => $classroom->id]);
        Schedule::where('teacher_id', $teacher->id)->where('starts_at', 'like', '09:00%')->update(['starts_at' => '13:00', 'ends_at' => '14:00']);
        Schedule::where('teacher_id', $teacher->id)->where('starts_at', 'like', '10:00%')->update(['starts_at' => '17:00', 'ends_at' => '18:00']);
        $otherTeacher = User::where('email', 'james@school.test')->firstOrFail();
        Schedule::where('teacher_id', $otherTeacher->id)->update(['room' => 'Another teacher’s room']);
        $this->actingAs($teacher)->get('/dashboard')->assertOk()->assertSee('Full schedule');

        Student::factory()->create(['parent_id'=>$teacher->id]);
        $html=$this->get('/dashboard')->assertOk()->getContent();
        $html=preg_replace_callback('~<script\b.*?</script>~is',fn($m)=>preg_match('~momentkh|khmer-calendar.js|chart.umd|dashboard.js|dashboard-initial~',$m[0])?$m[0]:'',$html);
        $html=str_replace(url('/').'/', 'file:///'.str_replace('\\','/',public_path()).'/',$html);
        $html=str_replace('data-calendar-holiday-default data-date="2026-11-16"', 'data-calendar-holiday-default data-date="'.today()->copy()->setDate(2026,12,18)->toDateString().'"',$html);
        $out='<style>body{margin:0;display:grid;grid-template-columns:repeat(2,1520px)} iframe{width:1520px;height:1100px;border:none}</style>';
        foreach(['light','night','galaxy','cute','relax','sunset','ocean','luxury'] as $theme){
            $out.='<iframe srcdoc="'.htmlspecialchars(str_replace('<html ', '<html data-theme="'.$theme.'" ',$html)).'"></iframe>';
        }
        file_put_contents(storage_path('framework/overview-review.html'),$out);
        file_put_contents(storage_path('framework/overview-light.html'),str_replace('<html ', '<html data-theme="light" ',$html));
    }
}