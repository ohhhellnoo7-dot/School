<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\ClassroomBooking;
use App\Models\ClassSession;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_selected_class_reset_removes_only_its_lessons_and_assignments_and_can_be_restored(): void
    {
        [$subject, $lesson, $cancelled] = $this->lessons();
        $teacher = $subject->teacher_id;
        $group = ClassGroup::create(['name' => 'Grade 7', 'grade' => 7, 'program' => 'Khmer', 'status' => 'active', 'teacher_id' => $teacher]);
        $class = SchoolClass::findOrFail($subject->school_class_id);
        $class->update(['class_group_id' => $group->id, 'session' => 'Morning', 'teacher_id' => $teacher]);
        $session = ClassSession::create(['class_group_id' => $group->id, 'session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);
        $room = Classroom::create(['name' => 'Room A', 'room_number' => 'A', 'capacity' => 30]);
        $booking = ClassroomBooking::create([
            'class_group_id' => $group->id, 'class_session_id' => $session->id, 'classroom_id' => $room->id,
            'teacher_id' => $teacher, 'day_of_week' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '11:00',
        ]);
        $other = SchoolClass::create(['name' => 'Grade 8', 'section' => 'B', 'program' => 'Khmer', 'teacher_id' => $teacher]);
        $otherLesson = DB::table('schedules')->insertGetId([
            'school_class_id' => $other->id, 'teacher_id' => $teacher, 'day' => 'Tuesday',
            'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => 'B',
        ]);
        $calculator = app(\App\Services\EmployeeSalaryCalculator::class);
        $this->assertSame(120, $calculator->assignedMinutes([$teacher])->get($teacher));

        $data = ['class' => $class->id, 'academic_year' => '2026-2027', 'password' => '2829'];
        $url = route('timetables.reset-class');
        $this->actingAs(User::findOrFail($teacher))->post($url, $data)->assertForbidden();
        $response = $this->actingAs(User::factory()->create(['role' => 'administrator']))->post($url, $data)
            ->assertSessionHasNoErrors()->assertSessionHas('timetable_reset_completed.class', $class->id);
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertSee('data-reset-completed', false)->assertSee('Schedule reset complete');
        $this->assertSame($otherLesson, Schedule::sole()->id);
        $this->assertNull($subject->fresh()->teacher_id);
        $this->assertNull($class->fresh()->teacher_id);
        $this->assertNull($group->fresh()->teacher_id);
        $this->assertNull($booking->fresh());
        $this->assertSame($teacher, $other->fresh()->teacher_id);
        $this->assertSame(60, $calculator->assignedMinutes([$teacher])->get($teacher));

        $batch = DB::table('timetable_class_resets')->where('timetable_owner_id', $class->id)->value('batch');
        $this->assertNotNull($batch);
        $this->assertNull(DB::table('timetable_reset_settings')->value('batch'));
        $this->post($url, array_replace($data, ['class' => $other->id]))->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('timetable_class_resets')->count());
        $page = $response->headers->get('Location');
        $this->from($page)->post(route('timetables.restore'), compact('batch'))
            ->assertRedirect($page)->assertSessionHasNoErrors()
            ->assertSessionHas('timetable_reset_completed.operation', 'restore')
            ->assertSessionHas('timetable_reset_completed.class', $class->id);
        $this->get($page)->assertOk()->assertSee('data-reset-completed', false)
            ->assertSee('The selected class schedule was restored.');
        $this->assertTrue(Schedule::whereKey($lesson)->exists());
        $this->assertFalse(Schedule::whereKey($cancelled)->exists());
        $this->assertSame($teacher, $subject->fresh()->teacher_id);
        $this->assertSame($teacher, $booking->fresh()->teacher_id);
        $otherBatch = DB::table('timetable_class_resets')->where('timetable_owner_id', $other->id)->value('batch');
        $this->postJson(route('timetables.restore'), ['batch' => $otherBatch])->assertOk()
            ->assertJsonPath('operation', 'restore')->assertJsonPath('scope', 'class')
            ->assertJsonPath('class', $other->id)->assertJsonStructure(['actions']);
        $this->assertTrue(Schedule::whereKey($otherLesson)->exists());
    }

    public function test_reset_clears_and_restore_recovers_assignments_and_previous_cancellations(): void
    {
        [$subject, $active, $cancelled] = $this->lessons();
        $admin = User::factory()->create(['role' => 'administrator']);
        $page = route('timetables.index');

        $this->actingAs($admin)->from($page)->post(route('timetables.reset'), ['password' => 'wrong'])
            ->assertRedirect($page)->assertSessionHasErrors('password');
        $this->assertTrue(Schedule::whereKey($active)->exists());
        $this->post(route('timetables.reset'), ['password' => '2829'])->assertSessionHasNoErrors();
        $this->assertSame(0, Schedule::count());
        $this->assertNull($subject->fresh()->teacher_id);
        $this->assertSame(0, app(\App\Services\EmployeeSalaryCalculator::class)
            ->assignedMinutes([$subject->teacher_id])->get($subject->teacher_id, 0));

        $batch = DB::table('timetable_reset_settings')->value('batch');
        $this->get($page)->assertOk()->assertSee('Restore schedules')->assertSee($batch);
        $this->travel(29)->minutes();
        $this->post(route('timetables.restore'), compact('batch'))->assertSessionHasNoErrors();
        $this->assertTrue(Schedule::whereKey($active)->exists());
        $this->assertSame($subject->teacher_id, $subject->fresh()->teacher_id);
        $this->assertFalse(Schedule::whereKey($cancelled)->exists());
    }

    public function test_password_can_be_changed_and_latest_reset_can_be_restored_after_30_minutes(): void
    {
        $this->lessons();
        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->post(route('timetables.reset'), ['password' => '2829'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->put(route('timetables.reset-password'), [
                'current_password' => '2829',
                'password' => 'replacement',
                'password_confirmation' => 'replacement',
            ])->assertSessionHasNoErrors();
        $this->post(route('timetables.reset'), ['password' => '2829'])->assertSessionHasErrors('password');
        $this->post(route('timetables.reset'), ['password' => 'replacement'])->assertSessionHasNoErrors();
        $batch = DB::table('timetable_reset_settings')->value('batch');

        $this->travel(30)->minutes();
        $this->post(route('timetables.restore'), compact('batch'))->assertSessionHasNoErrors();
        $this->assertSame(1, Schedule::count());
    }

    public function test_renewal_rearranges_shared_lessons_and_restore_recovers_original_rows(): void
    {
        [$subject, $active, $cancelled] = $this->lessons();
        $page = route('timetables.index');
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->from($page);
        $this->get($page)->assertOk()->assertDontSee('Renew schedules');
        $this->post(route('timetables.reset'), ['password' => '2829'])->assertSessionHasNoErrors();
        $batch = DB::table('timetable_reset_settings')->value('batch');
        $this->get($page)->assertOk()->assertSee('Renew schedules');

        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->post(route('timetables.renew'), compact('batch'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->from($page)
            ->post(route('timetables.renew'), compact('batch'))->assertSessionHasNoErrors();
        $renewed = Schedule::sole();
        $this->assertNotSame('Monday', $renewed->day);
        $this->assertSame($subject->id, $renewed->subject_id);
        $this->assertSame($subject->teacher_id, $renewed->teacher_id);
        $this->assertSame($subject->school_class_id, $renewed->school_class_id);
        $this->assertSame('A', $renewed->room);
        $this->get($page)->assertOk()->assertDontSee('Renew schedules');
        $this->post(route('timetables.renew'), compact('batch'))->assertSessionHasErrors('renew');

        $this->post(route('timetables.restore'), compact('batch'))->assertSessionHasNoErrors();
        $this->assertSame($active, Schedule::sole()->id);
        $this->assertSame('Monday', Schedule::sole()->day);
        $this->assertFalse(Schedule::whereKey([$cancelled, $renewed->id])->exists());
    }

    public function test_renewal_swaps_compatible_class_timetables_and_homerooms(): void
    {
        $classes = [];
        $groups = [];
        $teachers = [];
        $subjects = [];
        foreach (['A', 'D', 'B'] as $index => $section) {
            $teachers[$section] = User::factory()->create(['role' => 'teacher'])->id;
            $groups[$section] = ClassGroup::create([
                'name' => 'Grade 11', 'grade' => 11, 'section' => $section, 'program' => 'Khmer',
                'status' => 'active', 'homeroom_teacher_id' => $teachers[$section],
            ]);
            $classes[$section] = SchoolClass::create([
                'name' => 'Grade 11', 'section' => $section, 'program' => 'Khmer', 'session' => 'Morning',
                'class_group_id' => $groups[$section]->id,
            ]);
            $subjects[$section] = Subject::create([
                'name' => 'History', 'code' => 'SWAP-'.$section, 'school_class_id' => $classes[$section]->id,
                'teacher_id' => $teachers[$section],
            ]);
            DB::table('schedules')->insert([
                'school_class_id' => $classes[$section]->id, 'subject_id' => $subjects[$section]->id,
                'teacher_id' => $teachers[$section], 'day' => ['Monday', 'Tuesday', 'Wednesday'][$index],
                'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => $section,
            ]);
        }

        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->post(route('timetables.reset'), ['password' => '2829'])->assertSessionHasNoErrors();
        $this->assertNull($groups['A']->fresh()->homeroom_teacher_id);
        $batch = DB::table('timetable_reset_settings')->value('batch');
        $this->post(route('timetables.renew'), ['batch' => $batch, 'focus_class' => $classes['D']->id, 'swap_classes' => 1])
            ->assertSessionHasErrors('renew');
        $this->assertSame(0, Schedule::count());

        $this->post(route('timetables.renew'), ['batch' => $batch, 'focus_class' => $classes['A']->id, 'swap_classes' => 1])
            ->assertSessionHasNoErrors();
        $lesson = Schedule::where('school_class_id', $classes['A']->id)->sole();
        $this->assertSame('Wednesday', $lesson->day);
        $this->assertSame($subjects['A']->id, $lesson->subject_id);
        $this->assertSame($teachers['B'], $lesson->teacher_id);
        $this->assertSame('A', $lesson->room);
        $this->assertSame($teachers['B'], $groups['A']->fresh()->homeroom_teacher_id);
        $this->assertSame($teachers['A'], $groups['B']->fresh()->homeroom_teacher_id);
        $this->assertSame($teachers['D'], $groups['D']->fresh()->homeroom_teacher_id);

        $this->post(route('timetables.restore'), compact('batch'))->assertSessionHasNoErrors();
        $this->assertSame('Monday', Schedule::where('school_class_id', $classes['A']->id)->sole()->day);
        $this->assertSame($teachers['A'], $groups['A']->fresh()->homeroom_teacher_id);
    }

    public function test_khmer_reset_keeps_english_teaching_hours_for_a_shared_teacher(): void
    {
        [$subject, $khmerLesson] = $this->lessons();
        $teacher = $subject->teacher_id;
        $unscheduledClass = SchoolClass::create([
            'name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'teacher_id' => $teacher,
        ]);
        $unscheduledSubject = Subject::create([
            'name' => 'History', 'code' => 'RESET-UNSCHEDULED',
            'school_class_id' => $unscheduledClass->id, 'teacher_id' => $teacher,
        ]);
        $class = SchoolClass::create(['name' => 'Grade 7 English', 'section' => 'A', 'program' => 'English', 'teacher_id' => $teacher]);
        $english = Subject::create([
            'name' => 'English', 'code' => 'RESET-ENGLISH', 'school_class_id' => $class->id, 'teacher_id' => $teacher,
        ]);
        $englishLesson = DB::table('schedules')->insertGetId([
            'school_class_id' => $class->id, 'subject_id' => $english->id, 'teacher_id' => $teacher,
            'day' => 'Wednesday', 'starts_at' => '09:00', 'ends_at' => '10:00', 'room' => 'English',
        ]);

        $calculator = app(\App\Services\EmployeeSalaryCalculator::class);
        $this->assertSame(120, $calculator->assignedMinutes([$teacher])->get($teacher));
        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->from(route('timetables.index'))
            ->post(route('timetables.reset'), ['password' => '2829'])->assertSessionHasNoErrors();
        $this->assertFalse(Schedule::whereKey($khmerLesson)->exists());
        $this->assertSame($englishLesson, Schedule::sole()->id);
        $this->assertNull($unscheduledClass->fresh()->teacher_id);
        $this->assertNull($unscheduledSubject->fresh()->teacher_id);
        $this->assertSame($teacher, $english->fresh()->teacher_id);
        $this->assertSame($teacher, $class->fresh()->teacher_id);
        $this->assertSame(60, $calculator->assignedMinutes([$teacher])->get($teacher));
        $this->get(route('timetables.index'))->assertOk()->assertSee('Renew schedules');

        $batch = DB::table('timetable_reset_settings')->value('batch');
        $this->post(route('timetables.renew'), compact('batch'))->assertSessionHasNoErrors();
        $this->assertSame(120, $calculator->assignedMinutes([$teacher])->get($teacher));
        $this->post(route('timetables.restore'), compact('batch'))->assertSessionHasNoErrors();
        $this->assertTrue(Schedule::whereKey($khmerLesson)->exists());
        $this->assertTrue(Schedule::whereKey($englishLesson)->exists());
        $this->assertSame($teacher, $unscheduledClass->fresh()->teacher_id);
        $this->assertSame($teacher, $unscheduledSubject->fresh()->teacher_id);
        $this->assertSame($teacher, $english->fresh()->teacher_id);
    }

    public function test_teacher_timetable_lists_unassigned_teacher_profiles_across_programs(): void
    {
        [$subject] = $this->lessons();
        User::findOrFail($subject->teacher_id)->update(['program' => 'Khmer']);
        $unassigned = User::factory()->create([
            'role' => 'teacher', 'status' => 'active', 'program' => 'Japan',
            'teacher_session_programs' => ['Evening' => ['program' => 'Japan']],
        ]);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->get(route('timetables.index', ['view' => 'teachers', 'program' => 'Khmer']))
            ->assertOk()->assertSee('Unassigned teachers')
            ->assertSee(route('teacher-management.show', $unassigned), false)
            ->assertDontSee(route('teacher-management.show', $subject->teacher_id).'"', false);
    }

    private function lessons(): array
    {
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer']);
        $teacher = User::factory()->create(['role' => 'teacher']);
        $subject = Subject::create(['name' => 'History', 'code' => 'RESET-HISTORY', 'school_class_id' => $class->id, 'teacher_id' => $teacher->id]);
        $lesson = [
            'school_class_id' => $class->id,
            'subject_id' => $subject->id,
            'teacher_id' => $teacher->id,
            'day' => 'Monday',
            'starts_at' => '07:00',
            'ends_at' => '08:00',
            'room' => 'A',
        ];

        return [
            $subject,
            DB::table('schedules')->insertGetId($lesson),
            DB::table('schedules')->insertGetId($lesson + ['cancelled_at' => now()]),
        ];
    }
}
