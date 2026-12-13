<?php

namespace Tests\Feature;

use App\Models\{ClassGroup, Classroom, ClassroomBooking, SchoolClass, Subject, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TimetableTeacherSessionsTest extends TestCase
{
    use RefreshDatabase;

    public static function stopChoices(): array
    {
        return [['Morning'], ['Afternoon'], ['Both']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stopChoices')]
    public function test_weekly_teacher_can_stop_either_or_both_sessions_only_in_the_same_cohort(string $choice): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $group = ClassGroup::create(['name' => 'Grade 8', 'grade' => 8, 'program' => 'Khmer', 'status' => 'active']);
        $year = '2026-2027';
        foreach (['Morning', 'Afternoon', 'Other'] as $key) {
            $morning = $key === 'Morning';
            $class = SchoolClass::create(['name' => 'Grade 8', 'section' => $key === 'Other' ? 'B' : 'A',
                'class_group_id' => $key === 'Other' ? null : $group->id, 'program' => 'Khmer', 'session' => $morning ? 'Morning' : 'Afternoon']);
            $subject = Subject::create(['name' => 'Physics', 'code' => 'PHY-'.$key, 'school_class_id' => $class->id]);
            $subjects[$key] = $subject;
            DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $class->id, 'subject_id' => $subject->id,
                'teacher_id' => $teacher->id, 'day' => $key === 'Other' ? 'Monday' : 'Tuesday', 'entry_type' => 'academic',
                'starts_at' => $morning ? '07:00' : '13:00', 'ends_at' => $morning ? '08:00' : '14:00', 'room' => '8A']);
        }
        $records = route('timetables.class-records', ['academic_year' => $year, 'class' => $subjects['Morning']->school_class_id]);
        $groups = $this->get($records)->assertOk()->assertSee('class="weekly-teacher"', false)
            ->viewData('teacherSessions')->get($teacher->id)->get('Physics');
        $this->assertCount(2, $groups);
        $url = route('timetables.teacher-sessions.change-class', $subjects['Morning']);
        $payload = ['academic_year' => $year, 'current_teacher' => $teacher->id, 'operation' => 'stop_sessions'];
        $versions = $groups->map(fn ($entry) => $entry['version'])->all();
        $invalid = $versions;
        $invalid[$subjects['Afternoon']->id] = str_repeat('x', 64);
        $this->postJson($url, $payload + ['versions' => $invalid])->assertUnprocessable();
        $this->assertSame($teacher->id, $subjects['Morning']->schedules()->sole()->teacher_id);
        $this->postJson($url, $payload + ['versions' => [$subjects['Other']->id => reset($versions)]])->assertUnprocessable();
        $selected = $choice === 'Both' ? $versions : [$subjects[$choice]->id => $versions[$subjects[$choice]->id]];
        $this->postJson($url, $payload + ['versions' => $selected])->assertNoContent();
        $this->assertSame($choice === 'Afternoon' ? $teacher->id : null, $subjects['Morning']->schedules()->sole()->teacher_id);
        $this->assertSame($choice === 'Morning' ? $teacher->id : null, $subjects['Afternoon']->schedules()->sole()->teacher_id);
        $this->assertSame($teacher->id, $subjects['Other']->schedules()->sole()->teacher_id);
    }

    public function test_class_teacher_changes_cover_both_periods_and_preserve_other_classes(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        [$old, $new] = User::factory()->count(2)->create([
            'role' => 'teacher', 'status' => 'active', 'program' => 'Khmer',
            'teacher_session_programs' => ['Morning' => ['program' => 'Khmer', 'period' => null]],
        ])->all();
        foreach ([$old, $new] as $teacher) {
            DB::table('teacher_qualifications')->insert(['teacher_id' => $teacher->id, 'subject_name' => 'Physics', 'slot' => 1]);
        }
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $other = SchoolClass::create(['name' => 'Grade 8', 'section' => 'B', 'program' => 'Khmer', 'session' => 'Morning']);
        $subject = Subject::create(['name' => 'Physics', 'code' => 'PHY', 'school_class_id' => $class->id]);
        DB::table('subjects')->where('id', $subject->id)->update(['teacher_id' => $old->id]);
        $year = '2026-2027';
        $base = ['academic_year' => $year, 'starts_at' => '07:00', 'ends_at' => '08:00', 'entry_type' => 'academic'];
        foreach (['Tuesday', 'Wednesday'] as $day) {
            DB::table('schedules')->insert($base + ['school_class_id' => $class->id, 'subject_id' => $subject->id,
                'day' => $day, 'teacher_id' => $old->id, 'room' => '8A']);
        }
        $busy = DB::table('schedules')->insertGetId($base + ['school_class_id' => $other->id, 'day' => 'Wednesday', 'teacher_id' => $new->id, 'room' => '8B']);
        $url = route('timetables.teacher-sessions.change-class', $subject);
        $list = route('timetables.teacher-sessions', ['academic_year' => $year, 'subject' => 'Physics', 'class_id' => $class->id]);
        $this->actingAs($old)->postJson($url)->assertForbidden();
        $response = $this->actingAs($admin)->get($list)->assertOk()->assertSee(['Unassign', 'Swap teacher', 'Tuesday', 'Wednesday']);
        $swapList = $list.'&swap_teacher='.$old->id.'&swap_subject='.$subject->id;
        $preview = $this->get($swapList)->assertOk()->assertSee('Teacher is busy during this lesson.')->assertDontSee('Swap teacher');
        $this->assertSame(1, substr_count($preview->getContent(), 'timetable-slot-pending'));
        $swap = ['academic_year' => $year, 'version' => $response->viewData('classAssignments')->sole()['version'],
            'current_teacher' => $old->id, 'teacher_id' => $new->id, 'operation' => 'replace'];
        $this->postJson($url, $swap)->assertUnprocessable();
        $this->assertSame(2, $subject->schedules()->where('teacher_id', $old->id)->count());
        DB::table('schedules')->where('id', $busy)->update(['day' => 'Monday']);
        $preview = $this->get($swapList)->assertOk()->assertSee('Swap teacher');
        $this->assertSame(2, substr_count($preview->getContent(), 'timetable-slot-pending'));
        $this->postJson($url, $swap)->assertNoContent();
        $this->assertSame(2, $subject->schedules()->where('teacher_id', $new->id)->count());
        $this->postJson($url, $swap)->assertUnprocessable();
        $this->postJson($url, [
            'academic_year' => $year, 'current_teacher' => $new->id, 'operation' => 'unassign',
            'version' => $this->get($list)->viewData('classAssignments')->sole()['version'],
        ])->assertNoContent();
        $this->assertSame(2, $subject->schedules()->whereNull('teacher_id')->count());
        $this->assertNull($subject->refresh()->teacher_id);
        $this->assertDatabaseHas('schedules', ['id' => $busy, 'teacher_id' => $new->id]);
        $this->get($list)->assertOk()->assertSee('Assign all open lessons');
        $this->postJson(route('timetables.schedule-settings.restore-follow'), ['academic_year' => $year, 'class' => $class->id])->assertNoContent();
        $this->assertSame(2, $subject->schedules()->where('teacher_id', $new->id)->count());
        $this->assertSame($new->id, $subject->refresh()->teacher_id);
    }

    public function test_subject_filter_lists_only_active_teachers_qualified_for_that_subject(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $qualified = User::factory()->create(['name' => 'Chemistry Teacher', 'role' => 'teacher', 'status' => 'active']);
        $other = User::factory()->create(['name' => 'Physics Teacher', 'role' => 'teacher', 'status' => 'active']);
        $inactive = User::factory()->create(['name' => 'Inactive Teacher', 'role' => 'teacher', 'status' => 'inactive']);

        DB::table('teacher_qualifications')->insert([
            ['teacher_id' => $qualified->id, 'subject_name' => 'Chemistry', 'slot' => 1],
            ['teacher_id' => $other->id, 'subject_name' => 'Physics', 'slot' => 1],
            ['teacher_id' => $inactive->id, 'subject_name' => 'Chemistry', 'slot' => 1],
        ]);

        $this->actingAs($admin)->get(route('timetables.teacher-sessions', [
            'academic_year' => '2026-2027', 'subject' => 'Chemistry',
        ]))->assertOk()->assertSee($qualified->name)->assertDontSee($other->name)->assertDontSee($inactive->name);
    }

    public function test_editor_lists_scheduled_sessions_and_adds_a_valid_assignment(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $existing = ['program' => 'English', 'period' => null, 'attendance_starts_on' => '2026-09-01'];
        $teacher = User::factory()->create([
            'name' => 'Session Test Teacher',
            'role' => 'teacher', 'status' => 'active', 'program' => 'English',
            'teacher_session_programs' => ['Morning' => $existing],
        ]);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon']);
        DB::table('schedules')->insert([
            'school_class_id' => $class->id, 'teacher_id' => $teacher->id,
            'academic_year' => '2026-2027', 'day' => 'Monday', 'starts_at' => '13:00', 'ends_at' => '14:00', 'room' => '8A',
        ]);

        $list = route('timetables.teacher-sessions', ['academic_year' => '2026-2027']);
        $save = route('timetables.teacher-sessions.store', $teacher);
        $this->actingAs($teacher)->get($list)->assertForbidden();
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Khmer'])->assertForbidden();
        $this->actingAs($admin)->get($list)->assertOk()
            ->assertSee($teacher->name)->assertSee('Morning · English')->assertSee('Afternoon · Khmer')
            ->assertSee('10:00–11:00')->assertSee('teacher-session-slot-open')
            ->assertSee('13:00–14:00')->assertSee('teacher-session-slot-busy')
            ->assertDontSee('Evening schedule for '.$teacher->name);
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Chinese'])
            ->assertUnprocessable()->assertJsonValidationErrors('teacher_session_programs');
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'Khmer'])->assertNoContent();
        $this->postJson($save, ['slot' => 'Afternoon', 'program' => 'English'])
            ->assertUnprocessable()->assertJsonValidationErrors('slot');

        $afternoon = $this->get(route('timetables.teacher-sessions', [
            'academic_year' => '2026-2027', 'class_session' => 'Afternoon',
        ]))->assertOk()->getContent();
        $openSession = '/<details class="teacher-session-hours"[^>]*\bopen\b[^>]*>\s*<summary[^>]*>';
        $this->assertMatchesRegularExpression($openSession.'Afternoon/', $afternoon);
        $this->assertDoesNotMatchRegularExpression($openSession.'Morning/', $afternoon);

        $assignments = $teacher->fresh()->teacher_session_programs;
        $this->assertSame($existing, $assignments['Morning']);
        $this->assertSame('Khmer', $assignments['Afternoon']['program']);
    }

    public function test_assigning_an_unassigned_lesson_rechecks_conflicts_and_marks_the_time_scheduled(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teachers = User::factory()->count(2)->create([
            'role' => 'teacher', 'status' => 'active', 'program' => 'Khmer',
            'teacher_session_programs' => ['Morning' => ['program' => 'Khmer', 'period' => null]],
        ]);
        [$free, $busy] = $teachers->all();
        foreach ($teachers as $teacher) {
            DB::table('teacher_qualifications')->insert([
                'teacher_id' => $teacher->id, 'subject_name' => 'Chemistry', 'slot' => 1,
            ]);
        }
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $otherClass = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $subject = Subject::create(['name' => 'Chemistry', 'code' => 'CHEM', 'school_class_id' => $class->id]);
        $year = '2026-2027';
        $slot = ['academic_year' => $year, 'day' => 'Thursday', 'starts_at' => '07:00', 'ends_at' => '08:00'];
        $lessonId = DB::table('schedules')->insertGetId($slot + [
            'school_class_id' => $class->id, 'subject_id' => $subject->id, 'room' => '7A',
        ]);
        $list = route('timetables.teacher-sessions', ['academic_year' => $year, 'subject' => 'Chemistry', 'lesson' => $lessonId]);
        $assign = route('timetables.teacher-sessions.assign-lesson', $lessonId);
        $response = $this->actingAs($admin)->get($list)->assertOk()->assertSee('Assign to this lesson')
            ->assertSee('timetable-slot-pending');
        $payload = ['academic_year' => $year, 'version' => $response->viewData('assignmentVersion')];

        DB::table('schedules')->insert($slot + ['school_class_id' => $otherClass->id, 'teacher_id' => $busy->id, 'room' => '8A']);
        $this->postJson($assign, $payload + ['teacher_id' => $busy->id])
            ->assertUnprocessable()->assertJsonValidationErrors('teacher');
        $this->get($list)->assertSee('Teacher is busy during this lesson.');
        $this->postJson($assign, $payload + ['teacher_id' => $free->id])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => $free->id]);
        $this->postJson($assign, $payload + ['teacher_id' => $busy->id])->assertUnprocessable();
        $assigned = $this->get($list)->assertSee('Assigned to this lesson')->assertDontSee('Assign to this lesson');
        $document = new \DOMDocument;
        @$document->loadHTML($assigned->getContent());
        $xpath = new \DOMXPath($document);
        $thursdaySlot = $xpath->query("//li[@data-edit-teacher='{$free->id}']//details[@open]//tbody/tr[1]/td[4]/span")->item(0);
        $this->assertStringContainsString('teacher-session-slot-busy', $thursdaySlot?->getAttribute('class') ?? '');
        $this->assertStringContainsString('timetable-slot-match', $thursdaySlot?->getAttribute('class') ?? '');
        $this->assertStringNotContainsString('timetable-slot-pending', $thursdaySlot->getAttribute('class'));
        $wednesdaySlot = $xpath->query("//li[@data-edit-teacher='{$free->id}']//details[@open]//tbody/tr[1]/td[3]/span")->item(0);
        $this->assertStringNotContainsString('timetable-slot-match', $wednesdaySlot->getAttribute('class'));

        $records = route('timetables.class-records', ['academic_year' => $year, 'class' => $class->id]);
        $firstStep = $this->get($records)->assertOk()->viewData('undoStep');
        $secondId = DB::table('schedules')->insertGetId(array_replace($slot, ['day' => 'Friday']) + [
            'school_class_id' => $class->id, 'subject_id' => $subject->id, 'room' => '7A',
        ]);
        $secondList = route('timetables.teacher-sessions', ['academic_year' => $year, 'subject' => 'Chemistry', 'lesson' => $secondId]);
        $secondVersion = $this->get($secondList)->assertOk()->viewData('assignmentVersion');
        $this->postJson(route('timetables.teacher-sessions.assign-lesson', $secondId), [
            'academic_year' => $year, 'version' => $secondVersion, 'teacher_id' => $free->id,
        ])->assertNoContent();
        $secondStep = $this->get($records)->assertOk()->viewData('undoStep');
        $undo = route('timetables.schedule-settings.restore-follow');
        $scope = ['academic_year' => $year, 'class' => $class->id];
        $this->postJson($undo, $scope + ['step' => $firstStep])->assertUnprocessable();
        $this->postJson($undo, $scope + ['step' => $secondStep])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $secondId, 'teacher_id' => null, 'teacher_attendance_starts_on' => null]);
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => $free->id]);
        $this->postJson($undo, $scope + ['step' => $firstStep])->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => null]);
        $this->get($records)->assertOk()->assertViewHas('undoStep', null);

        DB::table('teacher_profiles')->updateOrInsert(['teacher_id' => $free->id], ['weekly_minutes' => 60]);
        $currentVersion = $this->get($list)->assertOk()->viewData('assignmentVersion');
        $this->postJson($assign, ['academic_year' => $year, 'version' => $currentVersion, 'teacher_id' => $busy->id])
            ->assertUnprocessable()->assertJsonPath('errors.teacher.0', 'Teacher is busy during this lesson.');
        $this->postJson($assign, ['academic_year' => $year, 'version' => $currentVersion, 'teacher_id' => $free->id])
            ->assertNoContent();
        $atLimitVersion = $this->get($secondList)->assertOk()->assertSee('Assign to this lesson')
            ->viewData('assignmentVersion');
        $assignSecond = route('timetables.teacher-sessions.assign-lesson', $secondId);
        $this->postJson($assignSecond, ['academic_year' => $year, 'version' => $atLimitVersion, 'teacher_id' => $free->id])
            ->assertNoContent();
        $this->assertDatabaseHas('schedules', ['id' => $secondId, 'teacher_id' => $free->id]);
    }

    public function test_new_session_stays_empty_until_a_lesson_is_assigned_to_the_teacher(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $other = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'Khmer']);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon', 'teacher_id' => $teacher->id]);
        $subject = Subject::create(['name' => 'Khmer Literature', 'code' => 'KHM-L', 'school_class_id' => $class->id]);
        $room = Classroom::create(['name' => 'Room 8A', 'room_number' => '8A', 'capacity' => 30]);
        $lessonId = DB::table('schedules')->insertGetId([
            'school_class_id' => $class->id, 'teacher_id' => $other->id, 'subject_id' => $subject->id,
            'academic_year' => '2026-2027', 'day' => 'Monday', 'starts_at' => '13:00', 'ends_at' => '14:00',
            'room' => $room->room_number, 'classroom_id' => $room->id,
        ]);

        $this->actingAs($admin)->postJson(route('timetables.teacher-sessions.store', $teacher), [
            'slot' => 'Afternoon', 'program' => 'Khmer',
        ])->assertNoContent();
        $url = route('timetables.index', [
            'view' => 'teachers', 'program' => 'Khmer', 'session' => 'Afternoon',
            'teacher' => $teacher->id, 'academic_year' => '2026-2027',
        ]);
        $lessonMarker = 'data-lesson-id="'.$lessonId.'"';
        $this->get($url)->assertOk()->assertViewHas('selected', $teacher->id)
            ->assertSee('No schedule yet')->assertDontSee($lessonMarker, false);

        DB::table('schedules')->where('id', $lessonId)->update(['teacher_id' => $teacher->id]);

        $this->get($url)->assertOk()->assertDontSee('No schedule yet')
            ->assertSee($lessonMarker, false)->assertSee('8A');
    }

    public function test_editor_can_change_and_stop_primary_and_session_programs(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $this->actingAs($admin);
        $save = route('timetables.teacher-sessions.store', $teacher);

        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        foreach (['Mathematics', 'Chemistry'] as $subject) {
            Subject::create(['name' => $subject, 'code' => $subject, 'school_class_id' => $class->id]);
        }
        $changePrimary = ['operation' => 'change-primary', 'program' => 'Khmer', 'previous_program' => 'English'];
        $this->postJson($save, $changePrimary)->assertUnprocessable()->assertJsonValidationErrors('subjects');
        $this->postJson($save, $changePrimary + ['subjects' => ['Mathematics', 'Mathematics']])
            ->assertUnprocessable()->assertJsonValidationErrors('subjects.1');
        $this->postJson($save, $changePrimary + ['subjects' => ['Mathematics', 'Outside the catalog']])
            ->assertUnprocessable()->assertJsonValidationErrors('subjects.1');
        $this->assertSame('English', $teacher->fresh()->program);
        $this->postJson($save, $changePrimary + ['subjects' => ['Mathematics', 'Chemistry']])->assertNoContent();
        $this->assertSame(['Mathematics', 'Chemistry'], app(\App\Services\TeacherManagementService::class)->primaryQualifications($teacher)->all());
        $this->postJson($save, ['slot' => 'Morning', 'program' => 'English'])->assertNoContent();
        $this->get(route('timetables.teacher-sessions', ['academic_year' => '2026-2027']))->assertOk()
            ->assertSee('Change primary program')->assertSee('Add program to a session')
            ->assertSee('data-khmer-program-subjects', false)->assertSee('value="Chemistry" selected', false)
            ->assertSee('data-teacher-qualifications>Mathematics · Chemistry', false)
            ->assertSee('value="stop-session"', false)->assertSee('value="stop-primary"', false);

        $this->postJson($save, ['operation' => 'change-session', 'slot' => 'Morning', 'program' => 'Khmer', 'previous_program' => 'English'])
            ->assertNoContent();
        $this->postJson($save, ['operation' => 'stop-session', 'slot' => 'Morning', 'previous_program' => 'English'])
            ->assertUnprocessable()->assertJsonValidationErrors('program');
        $this->assertSame('Khmer', $teacher->fresh()->teacher_session_programs['Morning']['program']);
        $this->postJson($save, ['operation' => 'stop-session', 'slot' => 'Morning', 'previous_program' => 'Khmer'])->assertNoContent();
        $this->postJson($save, ['operation' => 'stop-primary', 'previous_program' => 'Khmer'])->assertNoContent();
        $this->assertNull($teacher->fresh()->program);
        $this->assertNull($teacher->fresh()->teacher_session_programs);
    }

    public function test_editor_preserves_lessons_when_removing_their_program_would_leave_them_unassigned(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'English', 'session' => 'Afternoon']);
        $lessonId = DB::table('schedules')->insertGetId([
            'school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'day' => 'Monday', 'room' => '8A',
            'academic_year' => '2026-2027', 'starts_at' => '13:00', 'ends_at' => '14:00',
        ]);

        $this->actingAs($admin)->postJson(route('timetables.teacher-sessions.store', $teacher), [
            'operation' => 'stop-primary', 'previous_program' => 'English',
        ])->assertUnprocessable()->assertJsonValidationErrors('program');
        $this->assertSame('English', $teacher->fresh()->program);
        $this->assertDatabaseHas('schedules', ['id' => $lessonId, 'teacher_id' => $teacher->id, 'cancelled_at' => null]);
    }

    public function test_editor_checks_the_class_groups_program_for_existing_room_bookings(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'English']);
        $group = ClassGroup::create(['name' => 'Grade 8', 'grade' => '8', 'program' => 'English']);
        $session = $group->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '08:00']);
        $room = Classroom::create(['name' => 'Room 8A', 'room_number' => '8A']);
        ClassroomBooking::create([
            'teacher_id' => $teacher->id, 'class_group_id' => $group->id, 'class_session_id' => $session->id,
            'classroom_id' => $room->id, 'day_of_week' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '08:00',
        ]);

        $this->actingAs($admin)->postJson(route('timetables.teacher-sessions.store', $teacher), [
            'operation' => 'stop-primary', 'previous_program' => 'English',
        ])->assertUnprocessable()->assertJsonValidationErrors('program');
        $this->assertSame('English', $teacher->fresh()->program);
    }
}
