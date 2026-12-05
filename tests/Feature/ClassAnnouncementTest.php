<?php

namespace Tests\Feature;

use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    public function test_teachers_can_post_announcements_only_to_their_classes(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(17, 42));
        $teacher = User::factory()->create(['role' => 'teacher', 'profile_photo_path' => 'profiles/teacher.png']);
        $class = SchoolClass::create(['name' => 'Assigned class', 'section' => 'A', 'teacher_id' => $teacher->id]);
        $otherClass = SchoolClass::create(['name' => 'Unassigned class', 'section' => 'B']);
        $subject = $class->subjects()->create(['name' => 'Scheduled subject', 'code' => 'SCHED']);
        Schedule::create(['subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'day' => 'Monday', 'starts_at' => '17:30', 'ends_at' => '18:30', 'room' => '8A']);
        $otherClass->subjects()->create(['name' => 'Unscheduled subject', 'code' => 'UNSCHED', 'teacher_id' => $teacher->id]);
        $unscheduledClass = SchoolClass::create(['name' => 'Unscheduled homeroom', 'section' => 'C', 'teacher_id' => $teacher->id]);
        $student = User::factory()->create(['role' => 'student']);
        $otherStudent = User::factory()->create(['role' => 'student']);
        Student::factory()->create(['user_id' => $student->id, 'school_class_id' => $class->id]);
        Student::factory()->create(['user_id' => $otherStudent->id, 'school_class_id' => $otherClass->id]);
        $message = 'Bring your workbook tomorrow.';

        $this->actingAs($teacher)->get(route('dashboard'))->assertOk()
            ->assertSee(route('class-announcements.create'))->assertSee('id="dashboard-announcement-dialog"', false);
        $this->getJson(route('dashboard.data'))->assertOk()
            ->assertJsonPath('summary.classCount', 1)->assertJsonPath('summary.subjectCount', 1);
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->get(route('class-announcements.create'), $ajax)->assertOk()
            ->assertSee('Assigned class')->assertDontSee(['Unassigned class', 'Unscheduled homeroom', 'Back to dashboard']);
        $this->get(route('class-announcements.create', $class), $ajax)->assertOk()
            ->assertSee('Message for students in this class')->assertDontSee('Back to dashboard');
        $this->get(route('class-announcements.create', $otherClass), $ajax)->assertNotFound();
        $this->get(route('class-announcements.create'))->assertOk()
            ->assertSee('Assigned class')->assertDontSee('Unassigned class');
        $this->get(route('class-announcements.create', $class))->assertOk()
            ->assertSee('Message for students in this class');
        $this->post(route('class-announcements.store', $otherClass), ['body' => $message])->assertNotFound();
        $this->post(route('class-announcements.store', $unscheduledClass), ['body' => $message])->assertNotFound();
        $this->post(route('class-announcements.store', $class), ['body' => ''])->assertSessionHasErrors('body');
        $this->post(route('class-announcements.store', $class), ['body' => $message])
            ->assertRedirect(route('dashboard'))->assertSessionHas('success');

        $announcements = route('dashboard', ['section' => 'announcements']);
        $this->actingAs($student)->get($announcements)->assertOk()
            ->assertSee([$message, 'Assigned class', $teacher->name, 'Dec 2, 2026 · 17:42']);
        $this->get(route('dashboard'))->assertOk()
            ->assertSee([$message, $teacher->name, route('users.photo', $teacher)]);
        $this->actingAs($otherStudent)->get($announcements)->assertOk()->assertDontSee($message);
        $this->post(route('class-announcements.store', $class), ['body' => $message])->assertForbidden();
    }
}
