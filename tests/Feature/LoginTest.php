<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_can_open_the_linked_account_and_reset_its_password(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $user = User::factory()->create(['role' => 'student']);
        $student = Student::factory()->create(['user_id' => $user->id]);
        $account = ['module' => 'users', 'id' => $user->id];

        $this->actingAs($admin)->get(route('students.show', $student))
            ->assertOk()->assertSee(route('modules.edit', $account).'#password');
        $this->get(route('modules.edit', $account))->assertOk();
        $this->put(route('modules.update', $account), [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'password' => 'NewStudentPass2026!',
        ])->assertSessionHasNoErrors();

        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'NewStudentPass2026!'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_users_in_all_roles_can_sign_in_from_the_same_ip(): void
    {
        foreach (['administrator', 'teacher', 'student', 'parent'] as $role) {
            foreach (range(1, 2) as $number) {
                $user = User::factory()->create([
                    'role' => $role,
                    'email' => "{$role}{$number}@Example.com",
                ]);

                $this->post('/login', ['email' => strtoupper($user->email), 'password' => 'password'])
                    ->assertRedirect(route('dashboard'));
                $this->assertAuthenticatedAs($user);
                $this->get(route('dashboard'))->assertOk();
                $this->post('/logout')->assertRedirect(route('login'));
            }
        }
    }

    public function test_failed_attempts_are_limited_without_blocking_another_account(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        foreach (range(1, 6) as $attempt) {
            $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'wrong'])
                ->assertSessionHasErrors('email');
            $this->assertGuest();
        }

        $this->post('/login', ['email' => strtoupper($user->email), 'password' => 'password'])->assertStatus(429);
        $this->post('/login', ['email' => $other->email, 'password' => 'password'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($other);
    }

    public function test_successful_logins_do_not_use_the_failed_attempt_limit(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 7) as $attempt) {
            $this->post('/login', ['email' => $user->email, 'password' => 'password'])
                ->assertRedirect(route('dashboard'));
            $this->assertAuthenticatedAs($user);
            $this->post('/logout')->assertRedirect(route('login'));
        }
    }
}
