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
