<?php

namespace Tests\Feature;

use App\Models\Program;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserAccountProgramFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_totals_match_the_selected_teacher_program_and_session(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Evening']]);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'English',
            'teacher_session_programs' => ['evening_1' => ['program' => 'Japan'], 'evening_2' => ['program' => 'Japan']]]);
        User::factory()->create(['role' => 'teacher', 'program' => 'Japan',
            'teacher_session_programs' => ['evening_1' => ['program' => 'English']]]);
        $url = '/school/users?filter=teacher&program=Japan&session=';
        $this->actingAs($admin)->get($url.'Evening', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('All sessions')
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$teacher->id])
            ->assertViewHas('accountSummary', fn ($summary) => $summary['total'] === 1 && $summary['teacher'] === 1);
        $this->get($url.'Morning')->assertOk()
            ->assertViewHas('accountSummary', fn ($summary) => $summary['total'] === 0);
    }

    public function test_teacher_accounts_can_be_filtered_by_program(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $englishTeacher = User::factory()->create(['role' => 'teacher', 'program' => 'English']);
        $legacyTeacher = User::factory()->create(['role' => 'teacher', 'program' => null]);

        $this->actingAs($admin)->get('/school/users?filter=teacher&program=English')
            ->assertOk()
            ->assertViewHas('accountPrograms', Program::names())
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$englishTeacher->id]);

        $this->get('/school/users?filter=teacher&program=Khmer')
            ->assertOk()
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$legacyTeacher->id]);

    }

    public function test_grade_and_session_must_match_the_same_student_enrollment(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $account = User::factory()->create(['role' => 'student']);
        $a = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon']);
        $b = SchoolClass::create(['name' => 'Grade 8', 'section' => 'B', 'program' => 'English', 'session' => 'Morning']);
        $pupil = Student::factory()->create(['user_id' => $account->id, 'school_class_id' => $a->id]);
        $pupil->studyClasses()->attach($b);
        $url = '/school/users?filter=student&program=Khmer&session=Afternoon&grade=Grade%20';
        $this->actingAs($admin)->get($url.'7', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('All grades')->assertSee('Grade 7A')->assertDontSee('Grade 8B')
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$account->id]);
        $this->get($url.'8')->assertOk()->assertViewHas('records', fn ($records) => $records->isEmpty());
        $this->get('/school/users?filter=student&grade=Grade%208')->assertOk()->assertSee('Grade 8B')->assertDontSee('Grade 7A');
    }

    public function test_student_accounts_are_filtered_by_enrolled_program(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $student = User::factory()->create(['role' => 'student']);
        $unenrolled = User::factory()->create(['role' => 'student']);
        $khmerClass = SchoolClass::create(['name' => 'Grade 6', 'section' => 'A', 'program' => 'Khmer']);
        $englishClass = SchoolClass::create(['name' => 'Grade 6', 'section' => 'B', 'program' => 'English']);
        $record = Student::factory()->create(['user_id' => $student->id, 'school_class_id' => $khmerClass->id]);
        $record->studyClasses()->attach($englishClass);

        $this->actingAs($admin)->get('/school/users?filter=student&program=English', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$student->id]);

        $this->get('/school/users?filter=student&program=Chinese')
            ->assertOk()->assertViewHas('records', fn ($records) => $records->isEmpty());

        $this->get('/school/users?filter=student')
            ->assertOk()->assertViewHas('records', fn ($records) => $records->modelKeys() === [$unenrolled->id, $student->id]);
    }
}
