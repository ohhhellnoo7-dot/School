<?php

namespace Tests\Feature;

use App\Models\Program;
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
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($admin)->get('/school/users?filter=teacher&program=English')
            ->assertOk()
            ->assertViewHas('accountPrograms', Program::names())
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$englishTeacher->id]);

        $this->get('/school/users?filter=teacher&program=Khmer')
            ->assertOk()
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$legacyTeacher->id]);

        $this->get('/school/users?filter=student&program=English')
            ->assertOk()
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$student->id]);
    }
}
