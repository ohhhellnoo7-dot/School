<?php

namespace Tests\Feature;

use App\Models\ClassGroup;
use App\Models\ClassSession;
use App\Models\Classroom;
use App\Models\ClassroomBooking;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\AutomaticClassroomAssignmentService;
use App\Services\ClassroomAvailabilityService;
use App\Services\ClassroomBookingService;
use Database\Seeders\ClassroomManagementSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ClassroomManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_cross_program_teaching_class_appears_in_the_homeroom_chooser(): void
    {
        $evening = \App\Models\EveningStudyPeriod::where('program', 'English')->orderBy('starts_at')->firstOrFail();
        $teacher = User::factory()->create([
            'role' => 'teacher', 'program' => 'Khmer',
            'teacher_session_programs' => ['evening_1' => ['program' => 'English', 'period' => $evening->id]],
        ]);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => '', 'program' => 'English', 'session' => 'Evening']);
        $student = Student::factory()->create(['name' => 'English Evening Student', 'school_class_id' => $class->id]);
        $subject = \App\Models\Subject::create(['name' => 'English Grammar', 'code' => 'EN-TEST', 'school_class_id' => $class->id]);
        $lesson = \App\Models\Schedule::create([
            'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'day' => 'Monday',
            'starts_at' => '17:30', 'ends_at' => '18:30', 'room' => 'E01',
        ]);
        $url = route('classrooms.homeroom', ['teaching_class' => $class->id]);
        $khmer = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $khmerSubject = \App\Models\Subject::create(['name' => 'Mathematics', 'code' => 'KM-TEST', 'school_class_id' => $khmer->id]);
        \App\Models\Schedule::create([
            'subject_id' => $khmerSubject->id, 'teacher_id' => $teacher->id, 'day' => 'Monday',
            'starts_at' => '07:00', 'ends_at' => '09:00', 'room' => '8A',
        ]);
        $khmerUrl = route('classrooms.homeroom', ['teaching_class' => $khmer->id]);
        $homeroom = ClassGroup::create([
            'name' => 'Grade 9', 'grade' => 9, 'section' => 'E', 'program' => 'Khmer',
            'status' => 'active', 'homeroom_teacher_id' => $teacher->id,
        ]);
        $morning = $homeroom->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);

        $this->actingAs($teacher)->get(route('classrooms.index'))->assertOk()
            ->assertSee(['English classes', 'Grade 1 · English · Evening', $url.'#homeroom-roster'])
            ->assertDontSee($khmerUrl.'#homeroom-roster');
        $this->get($khmerUrl)->assertNotFound();
        $this->get(route('classrooms.homeroom', ['session' => $morning->id]))->assertOk()
            ->assertSeeInOrder(['homeroom-sessions', 'Morning', $url.'#homeroom-roster', 'bi-book', 'Grade 1'], false);
        $this->get($url)->assertOk()->assertSee(['Evening student roster', $student->name, $student->student_number, 'Classroom E01'])
            ->assertSeeInOrder(['homeroom-sessions', 'Morning', 'English', 'Evening student roster'], false)
            ->assertDontSee('id="homeroom-class-'.$homeroom->id.'"', false);
        $this->get($url, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee(['data-homeroom-page', 'data-homeroom-switch', 'Evening student roster', $student->student_number], false)
            ->assertDontSee('<!doctype html>', false);

        $otherTeacher = User::factory()->create(['role' => 'teacher']);
        $lesson->update(['teacher_id' => $otherTeacher->id]);
        $class->update(['teacher_id' => $teacher->id]);
        $this->get('/dashboard/teaching-schedule?date=2026-11-02')->assertOk()->assertSeeInOrder(['Class timetable', $otherTeacher->name, 'E01']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-02 18:30'));
        $this->get('/dashboard')->assertOk()->assertSeeInOrder(['Class timetable', '17:30–18:30', 'Finished', 'English Grammar', 'E01']);
        $this->travelBack();
        $this->get(route('classrooms.index'))->assertOk()->assertSee($url.'#homeroom-roster');
        $this->get($url)->assertOk()->assertSee(['Evening student roster', $student->name, 'Classroom E01']);

        $this->actingAs(User::factory()->create(['role' => 'teacher']))->get($url)->assertNotFound();
    }

    public function test_homeroom_button_shows_only_the_signed_in_teachers_active_assignments(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $other = User::factory()->create(['role' => 'teacher']);
        foreach ([
            ['Primary homeroom', 'A', ['homeroom_teacher_id' => $teacher->id]],
            ['Shared homeroom', 'B', ['homeroom_teacher_id' => $other->id, 'second_homeroom_teacher_id' => $teacher->id]],
            ['Unrelated homeroom', 'C', ['homeroom_teacher_id' => $other->id]],
            ['Future homeroom', 'D', ['homeroom_teacher_id' => $teacher->id, 'homeroom_starts_on' => today()->addMonth()]],
        ] as $index => [$name, $section, $assignment]) {
            ClassGroup::create($assignment + [
                'name' => $name, 'section' => $section, 'grade' => 8 + $index, 'program' => 'Khmer',
                'capacity' => 30, 'status' => 'active',
            ]);
        }

        $url = route('classrooms.homeroom');
        $this->actingAs($teacher)->get(route('classrooms.index'))->assertOk()
            ->assertSee('My homeroom')->assertSee('data-bs-toggle="dropdown"', false);
        $this->get($url)->assertOk()->assertSee(['Primary homeroom', 'Shared homeroom'])
            ->assertDontSee(['Unrelated homeroom', 'Future homeroom']);

        $primary = ClassGroup::where('name', 'Primary homeroom')->firstOrFail();
        $unrelated = ClassGroup::where('name', 'Unrelated homeroom')->firstOrFail();
        $morning = $primary->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);
        $afternoon = $primary->sessions()->create(['session' => 'Afternoon', 'starts_at' => '13:00', 'ends_at' => '17:00']);
        $unrelatedSession = $unrelated->sessions()->create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:00']);
        foreach ([[$primary, $morning, 'Morning Student'], [$primary, $afternoon, 'Afternoon Student'], [$unrelated, $unrelatedSession, 'Other Class Student']] as [$group, $session, $name]) {
            $class = $group->schoolClasses()->create([
                'name' => $group->name, 'section' => $group->section, 'program' => $group->program, 'session' => $session->session,
                'teacher_id' => $session->is($morning) ? $teacher->id : null,
            ]);
            $student = Student::factory()->create(['name' => $name, 'gender' => 'female', 'school_class_id' => $class->id]);
            if ($session->is($morning)) {
                $morningStudent = $student;
            }
        }
        $this->get(route('classrooms.index'))->assertOk()
            ->assertSee(route('classrooms.homeroom', ['session' => $morning->id]).'#homeroom-roster')
            ->assertSee(route('classrooms.homeroom', ['session' => $afternoon->id]).'#homeroom-roster')
            ->assertDontSee(route('classrooms.homeroom', ['session' => $unrelatedSession->id]).'#homeroom-roster');
        $this->get($url)->assertOk()->assertSee('Morning')->assertSee('Afternoon')->assertDontSee('Morning Student');
        $this->get(route('classrooms.homeroom', ['session' => $morning->id]))->assertOk()
            ->assertSee(['Morning student roster', 'Morning Student', 'Female', 'Profile ID', $morningStudent->student_number, route('students.show', $morningStudent)])
            ->assertSee('class="student-avatar"', false)
            ->assertDontSee(['Afternoon Student', 'Other Class Student']);
        $this->get(route('classrooms.homeroom', ['session' => $afternoon->id]))->assertOk()
            ->assertSee('Afternoon Student')->assertDontSee('Morning Student');
        $this->get(route('classrooms.homeroom', ['session' => $unrelatedSession->id]))->assertNotFound();

        $this->actingAs(User::factory()->create(['role' => 'teacher']))->get($url)
            ->assertOk()->assertSee('You don’t have an assigned homeroom yet.');
        $this->actingAs(User::factory()->create(['role' => 'parent']))->get($url)->assertForbidden();
    }

    public function test_khmer_holiday_switch_pauses_classes_and_attendance_until_disabled(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-23 09:00'));
        $room = $this->classroom('HOLIDAY');
        $group = $this->classGroup('Khmer', 8, 'A');
        $session = $this->classSession($group, 'Morning', '07:00', '11:00');
        $student = Student::factory()->create(['status' => 'active']);
        $teacher = $this->user('teacher');
        ClassroomBooking::create(collect($this->bookingData($group, $session, $room, $teacher))->except('session')->all());
        $admin = $this->user('administrator');
        $existing = \App\Models\TeacherAttendance::create([
            'teacher_id' => $teacher->id, 'date' => '2026-11-23',
            'program' => 'Khmer', 'status' => 'absent', 'recorded_by' => $admin->id,
        ]);
        $studentMark = \App\Models\Attendance::create(['student_id' => $student->id, 'date' => '2026-11-23', 'status' => 'absent']);
        $switch = route('classrooms.holiday-closure');
        $classrooms = route('classrooms.index', ['date' => '2026-11-23', 'time' => '09:00']);
        $status = fn (string $date) => app(ClassroomAvailabilityService::class)->forDateAndTime($date, '09:00')
            ->first(fn ($entry) => $entry['classroom']->is($room))['status'];

        $this->actingAs($teacher)->put($switch, ['enabled' => 1])->assertForbidden();
        $this->assertSame('busy', $status('2026-11-23'));

        $this->actingAs($admin)->from($classrooms)->put($switch, ['enabled' => 1])->assertRedirect($classrooms);
        $this->get($classrooms)->assertOk()->assertSee('School closed for')->assertSee('aria-pressed="true"', false);
        $this->getJson(route('classrooms.data', ['date' => '2026-11-23', 'time' => '09:00']))->assertOk()
            ->assertJsonPath('html', fn ($html) => str_contains($html, 'School holiday') && ! str_contains($html, '>Absent</span>'));
        $this->assertSame('available', $status('2026-11-23'));
        $this->assertSame('busy', $status('2026-11-30'));

        $monthly = route('teacher-attendance.monthly', ['month' => '2026-11']);
        $this->get($monthly)->assertOk()->assertSee(['Water Festival', '23, 24, 25 Nov 2026', 'No scans'])
            ->assertSee('mark-school-holiday', false)->assertDontSee('attendance-table-headers.js', false);
        $this->get($monthly.'&date=2026-11-09')->assertOk()->assertViewHas('activeHoliday', 'Independence Day');
        $this->get($monthly.'&date=2026-11-26')->assertOk()->assertDontSee('id="teacher-monthly-holidays"', false)
            ->assertSee('mark-school-holiday', false);
        $this->get(route('teacher-attendance.monthly', ['date' => '2026-04-14']))->assertOk()
            ->assertViewHas('activeHoliday', 'Khmer New Year');

        $dashboard = route('dashboard.data', ['date' => '2026-11-23']);
        $this->getJson($dashboard)->assertOk()->assertJsonPath('summary.attendanceCount', 0)
            ->assertJsonPath('charts.teacherAttendance.1', 0)
            ->assertJsonPath('html', fn ($html) => str_contains($html, 'School holiday') && str_contains($html, 'id="teacherAttendanceChart"')
                && str_contains($html, 'View monthly teacher attendance') && str_contains($html, 'No attendance required') && ! str_contains($html, 'Recent attendance'));

        $studentAttendance = route('students.attendance.store', $student);
        $mark = ['date' => '2026-11-23', 'status' => 'present'];
        $this->postJson($studentAttendance, $mark)->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->postJson(route('dashboard.teacher-attendance.bulk', 'all-present'))->assertUnprocessable();
        $this->actingAs($teacher)->postJson(route('school.map.scan'))->assertUnprocessable()->assertJsonPath('reason', 'school_holiday');
        $this->assertSame('absent', $studentMark->refresh()->status);
        $this->assertSame('absent', $existing->refresh()->status);

        $this->actingAs($admin)->put($switch, ['enabled' => 0])->assertRedirect();
        $this->assertSame('busy', $status('2026-11-23'));
        $this->getJson(route('classrooms.data', ['date' => '2026-11-23', 'time' => '09:00']))->assertOk()
            ->assertJsonPath('html', fn ($html) => str_contains($html, '>Absent</span>'));
        $this->getJson($dashboard)->assertOk()->assertJsonPath('summary.absentCount', 1)
            ->assertJsonPath('charts.teacherAttendance.1', 1);
        $this->get($monthly)->assertOk()->assertDontSee('mark-school-holiday', false);
        $this->postJson($studentAttendance, $mark)->assertOk();
    }

    public function test_parent_my_class_shows_only_linked_classrooms_and_enrollment_counts(): void
    {
        $parent = $this->user('parent');
        foreach (['LINKED' => 8, 'UNRELATED' => 9] as $number => $grade) {
            $group = $this->classGroup('Khmer', $grade, 'A');
            $session = $this->classSession($group, 'Morning', '07:00', '11:00');
            $room = $this->classroom($number);
            ClassroomBooking::create(collect($this->bookingData($group, $session, $room))->except('session')->all());
            $class = SchoolClass::create(['name' => 'Grade '.$grade, 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning', 'class_group_id' => $group->id]);
            Student::factory()->create(['school_class_id' => $class->id, 'parent_id' => $grade === 8 ? $parent->id : null]);
            Student::factory()->create(['school_class_id' => $class->id, 'name' => 'Private Classmate']);
        }

        $this->actingAs($parent)->get(route('classrooms.index'))->assertOk()
            ->assertSee(['My Class', 'Room LINKED', 'Total students', 'Morning'])
            ->assertDontSee(['Room UNRELATED', 'Private Classmate'], false)
            ->assertViewHas('cards', fn ($cards) => $cards->count() === 1 && (int) $cards->first()['class']->enrolled_count === 2);
        $this->getJson(route('classrooms.data'))->assertOk()
            ->assertJsonPath('html', fn ($html) => str_contains($html, 'Room LINKED') && ! str_contains($html, 'Room UNRELATED'));

        $teacher = $this->user('teacher');
        $parent->children()->update(['parent_id' => $teacher->id]);
        $this->actingAs($teacher)->get(route('classrooms.index'))->assertOk()
            ->assertSee(['Student classrooms', 'My children’s classrooms']);
        $this->get(route('classrooms.index', ['my_children' => 1]))->assertOk()
            ->assertSee(['My children’s classrooms', 'Room LINKED'])->assertDontSee('Room UNRELATED');
        $this->getJson(route('classrooms.data', ['my_children' => 1]))->assertOk()
            ->assertJsonPath('html', fn ($html) => str_contains($html, 'Room LINKED') && ! str_contains($html, 'Room UNRELATED'));
    }

    public function test_cards_offer_program_sessions_and_restore_time_based_defaults(): void
    {
        $this->actingAs($this->user('administrator'));
        \App\Models\Program::where('name', 'English')->update(['sessions' => ['Morning', 'Afternoon', 'Evening']]);
        $room = $this->classroom('SESSIONS', 40);
        $group = $this->classGroup('English', 1, 'A');
        foreach (['Morning' => ['07:00', '11:00'], 'Afternoon' => ['13:00', '17:00'], 'Evening' => ['17:30', '18:30']] as $name => [$start, $end]) {
            $session = $this->classSession($group, $name, $start, $end);
            ClassroomBooking::create(collect($this->bookingData($group, $session, $room, null, 'Monday', $start, $end))->except('session')->all());
            SchoolClass::create(['name' => $name.' class', 'section' => 'A', 'program' => 'English', 'session' => $name, 'class_group_id' => $group->id]);
        }
        $service = app(ClassroomAvailabilityService::class);
        foreach (['08:00' => 'Morning', '14:00' => 'Afternoon', '18:00' => 'Evening'] as $time => $expected) {
            $entry = $service->forMoment('2026-11-02 '.$time)->first(fn ($e) => $e['classroom']->id === $room->id);
            $this->assertSame(['Morning', 'Afternoon', 'Evening'], $entry['cardProgramDetails']['English']['available_sessions']->all());
            $this->assertSame([$expected], $entry['cardProgramDetails']['English']['sessions']->all());
        }
        $preview = $service->forMoment('2026-11-02 08:00', ['room_sessions' => [$room->id => ['English' => 'Afternoon']]])->first(fn ($e) => $e['classroom']->id === $room->id);
        $this->assertSame(['Afternoon'], $preview['cardProgramDetails']['English']['sessions']->all());
        $html = $this->getJson(route('classrooms.data', ['date' => '2026-11-02', 'time' => '08:00']))->assertOk()->json('html');
        foreach (['Morning', 'Afternoon', 'Evening'] as $name) $this->assertStringContainsString('data-room-session="'.$name.'" data-session-program="English"', $html);
    }

    public function test_english_session_repair_combines_rosters_without_moving_sessions_or_losing_attendance(): void
    {
        $this->actingAs($this->user('administrator'));
        $room = $this->classroom('MERGE', 40);
        $group = $this->classGroup('English', 6, '');
        $students = [];
        $owners = [];
        foreach (['Morning' => ['07:00', '11:00'], 'Afternoon' => ['13:00', '17:00'], 'Evening' => ['17:30', '19:30']] as $name => [$start, $end]) {
            $session = $this->classSession($group, $name, $start, $end);
            ClassroomBooking::create(collect($this->bookingData($group, $session, $room, null, 'Monday', $start, $end))->except('session')->all());
            $owner = SchoolClass::create(['name' => 'Grade 6', 'section' => 'A', 'program' => 'English', 'session' => $name, 'class_group_id' => $group->id]);
            $alias = SchoolClass::create(['name' => 'Grade 6', 'section' => 'B', 'program' => 'English', 'session' => $name, 'class_group_id' => $group->id, 'shared_timetable_class_id' => $owner->id]);
            $a = Student::factory()->create(['school_class_id' => $owner->id, 'status' => 'active']);
            $b = Student::factory()->create(['school_class_id' => $alias->id, 'status' => 'active']);
            \App\Models\ClassAttendance::create(['school_class_id' => $alias->id, 'student_id' => $b->id, 'date' => '2026-11-02', 'status' => 'late', 'recorded_by' => auth()->id()]);
            $students[$name] = [$a->id, $b->id]; $owners[$name] = $owner->id;
        }
        $result = app(\App\Services\EnglishSessionCohortRepair::class)->run();
        $this->assertCount(3, $result);
        $this->assertSame([], app(\App\Services\EnglishSessionCohortRepair::class)->run());
        $this->assertSame(3, SchoolClass::where('program', 'English')->count());
        $this->assertSame(6, SchoolClass::withoutGlobalScope('unmerged')->where('program', 'English')->count());
        foreach ($owners as $session => $ownerId) {
            $this->assertEqualsCanonicalizing($students[$session], SchoolClass::findOrFail($ownerId)->students()->pluck('students.id')->all());
            $this->assertDatabaseHas('students', ['id' => $students[$session][1], 'school_class_id' => $ownerId]);
            $this->assertDatabaseHas('class_attendances', ['school_class_id' => $ownerId, 'student_id' => $students[$session][1], 'status' => 'late']);
            $entry = app(ClassroomAvailabilityService::class)->forMoment('2026-11-02 08:00', ['detail_program' => 'English', 'detail_session' => $session])->first(fn ($e) => $e['classroom']->id === $room->id);
            $this->assertSame([$ownerId], $entry['programDetails']['English']['class_ids']->all());
            $this->assertSame(2, $entry['programDetails']['English']['students']);
        }
    }

    public function test_all_matching_classes_are_listed_and_the_second_option_can_be_selected(): void
    {
        $admin = $this->user('administrator');
        $this->actingAs($admin);
        $rooms = [];
        $lessons = [];
        foreach (['C', 'D', 'E'] as $section) {
            $rooms[$section] = $this->classroom('12'.$section, 40);
            $teacher = $this->user('teacher', ['name' => 'Khmer Teacher '.$section, 'status' => 'active']);
            $group = $this->classGroup('Khmer', 12, $section);
            $class = SchoolClass::create(['name' => 'Grade 12', 'section' => $section, 'program' => 'Khmer', 'session' => 'Afternoon', 'class_group_id' => $group->id]);
            $subject = \App\Models\Subject::create(['name' => 'Khmer', 'code' => 'ALL-MATCH-'.$section, 'school_class_id' => $class->id]);
            $id = DB::table('schedules')->insertGetId(['school_class_id' => $class->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
                'classroom_id' => $rooms[$section]->id, 'room' => '12'.$section, 'day' => 'Monday', 'starts_at' => '15:00', 'ends_at' => '17:00', 'entry_type' => 'academic', 'academic_year' => '2026-2027']);
            $lessons[$section] = $id;
            if ($section === 'C') \App\Models\TeacherAttendance::create(['teacher_id' => $teacher->id, 'date' => '2026-11-09', 'status' => 'excused', 'recorded_by' => $admin->id]);
        }
        $this->get(route('classrooms.matching-class', ['classroom' => $rooms['C'], 'date' => '2026-11-09', 'time' => '15:30']))
            ->assertOk()->assertSee('2 matching classes')->assertSee('Khmer Teacher D')->assertSee('Khmer Teacher E')
            ->assertSee('Study with Class 12 D')->assertSee('Study with Class 12 E')
            ->assertViewHas('matches', fn ($matches) => $matches->pluck('classroom.id')->all() === [$rooms['D']->id, $rooms['E']->id]);
        $this->post(route('classrooms.study-with', $rooms['C']), ['date' => '2026-11-09', 'time' => '15:30',
            'source_schedule_id' => $lessons['C'], 'target_schedule_id' => $lessons['E'], 'target_classroom_id' => $rooms['E']->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('temporary_class_studies', ['source_class' => '12 C', 'target_class' => '12 E', 'teacher_name' => 'Khmer Teacher E']);
    }

    public function test_matching_class_finds_same_grade_subject_and_period_with_another_teacher(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-23 09:00'));
        $admin = $this->user('administrator');
        $this->actingAs($admin);
        $absent = $this->user('teacher', ['name' => 'Absent Biology Teacher', 'status' => 'active']);
        $receiving = $this->user('teacher', ['name' => 'Receiving Biology Teacher', 'status' => 'active']);
        $rooms = [];
        foreach (['E', 'A', 'B', 'C', 'D', 'F'] as $section) {
            $room = $this->classroom('10'.$section, 40);
            $rooms[$section] = $room;
            $group = $this->classGroup('Khmer', $section === 'B' ? 11 : 10, $section);
            $class = SchoolClass::create(['name' => 'Grade '.($section === 'B' ? 11 : 10), 'section' => $section, 'program' => 'Khmer', 'session' => 'Morning', 'class_group_id' => $group->id]);
            $subject = \App\Models\Subject::create(['school_class_id' => $class->id, 'name' => $section === 'C' ? 'History' : 'Biology', 'code' => 'MATCH-'.$section]);
            DB::table('schedules')->insert(['school_class_id' => $class->id, 'subject_id' => $subject->id,
                'teacher_id' => $section === 'E' ? $absent->id : ($section === 'A' ? $receiving->id : $this->user('teacher', ['status' => 'active'])->id),
                'classroom_id' => $room->id, 'room' => $room->room_number, 'day' => 'Monday',
                'starts_at' => '07:00', 'ends_at' => $section === 'F' ? '08:00' : '09:00', 'entry_type' => 'academic', 'academic_year' => '2026-2027']);
        }
        $unavailable = \App\Models\Schedule::where('classroom_id', $rooms['D']->id)->first()->teacher_id;
        foreach ([$absent->id, $unavailable] as $id) {
            \App\Models\TeacherAttendance::create(['teacher_id' => $id, 'date' => '2026-11-02', 'status' => 'absent', 'recorded_by' => $admin->id]);
        }
        $params = ['classroom' => $rooms['E'], 'date' => '2026-11-02', 'time' => '07:30'];
        $response = $this->get(route('classrooms.matching-class', $params))->assertOk()
            ->assertSee('10 E')->assertSee('10 A')->assertSee('Receiving Biology Teacher')->assertSee('Suggested note:');
        $this->assertSame([$rooms['A']->id], $response->viewData('matches')->pluck('classroom.id')->all());
        $html = $this->getJson(route('classrooms.data', ['date' => '2026-11-02', 'time' => '07:30']))->assertOk()->json('html');
        $this->assertStringContainsString('Find matching class', $html);
        $sourceSchedule = \App\Models\Schedule::where('classroom_id', $rooms['E']->id)->first();
        $targetSchedule = \App\Models\Schedule::where('classroom_id', $rooms['A']->id)->first();
        $studyData = ['date' => '2026-11-02', 'time' => '07:30', 'source_schedule_id' => $sourceSchedule->id,
            'target_classroom_id' => $rooms['A']->id, 'target_schedule_id' => $targetSchedule->id];
        $wrongSchedule = \App\Models\Schedule::where('classroom_id', $rooms['B']->id)->first();
        $this->post(route('classrooms.study-with', $rooms['E']), array_replace($studyData, [
            'target_classroom_id' => $rooms['B']->id, 'target_schedule_id' => $wrongSchedule->id,
        ]))->assertSessionHasErrors('match');
        $this->assertDatabaseCount('temporary_class_studies', 0);
        $receivingAbsence = \App\Models\TeacherAttendance::create(['teacher_id' => $receiving->id, 'date' => '2026-11-02', 'status' => 'excused', 'recorded_by' => $admin->id]);
        $this->get(route('classrooms.matching-class', $params))->assertOk()->assertSee('No matching class found');
        $this->post(route('classrooms.study-with', $rooms['E']), $studyData)->assertSessionHasErrors('match');
        $receivingAbsence->delete();
        foreach (range(1, 2) as $attempt) {
            $this->post(route('classrooms.study-with', $rooms['E']), $studyData)->assertSessionHasNoErrors()
                ->assertRedirect(route('classrooms.index', ['date' => '2026-11-02', 'time' => '07:30']));
        }
        $this->assertDatabaseCount('temporary_class_studies', 1);
        $this->assertDatabaseHas('temporary_class_studies', ['source_class' => '10 E', 'target_class' => '10 A',
            'subject' => 'Biology', 'teacher_name' => 'Receiving Biology Teacher', 'starts_at' => '07:30:00', 'ends_at' => $sourceSchedule->ends_at,
            'coverage_cents' => 125]);
        $activeHtml = $this->getJson(route('classrooms.data', ['date' => '2026-11-02', 'time' => '08:15']))->assertOk()->json('html');
        $this->assertStringContainsString('Studying with Class 10 A', $activeHtml);
        $this->assertStringContainsString('Combined class with 10 E', $activeHtml);
        $this->assertStringContainsString('Return to Room 10E at 09:00', $activeHtml);
        $this->get(route('classrooms.show', ['classroom' => $rooms['E'], 'date' => '2026-11-02', 'time' => '08:15']))
            ->assertOk()->assertSee('Studying with Class 10 A');
        foreach (['07:15', '09:00'] as $time) {
            $inactiveHtml = $this->getJson(route('classrooms.data', ['date' => '2026-11-02', 'time' => $time]))->assertOk()->json('html');
            $this->assertStringNotContainsString('Studying with Class 10 A', $inactiveHtml);
            $this->assertStringNotContainsString('Combined class with 10 E', $inactiveHtml);
        }
        \App\Models\TeacherAttendance::create(['teacher_id' => $receiving->id, 'date' => '2026-11-02', 'status' => 'excused', 'recorded_by' => $admin->id]);
        $this->get(route('classrooms.matching-class', $params))->assertOk()->assertSee('Studying with Class 10 A');

        \App\Models\TeacherAttendance::create([
            'teacher_id' => $absent->id, 'date' => '2026-11-09', 'status' => 'excused', 'recorded_by' => $admin->id,
        ]);
        $this->post(route('classrooms.study-with', $rooms['E']), array_replace($studyData, [
            'date' => '2026-11-09', 'time' => '08:50',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('temporary_class_studies', 2);

        \App\Models\EmployeeSalaryProfile::create([
            'teacher_id' => $receiving->id, 'day_sessions' => 1, 'evening_sessions' => 0,
            'service_started_on' => '2026-11-01', 'updated_by' => $admin->id,
        ]);
        $payroll = ['teacher' => $receiving, 'month' => '2026-11'];
        $salary = $this->get(route('employee-salaries.show', $payroll))->assertOk()
            ->assertSee('Combined-class lessons')->assertViewHas('salary')
            ->viewData('salary');
        $this->assertSame(250, $salary['combined_class_cents']);
        $this->get(route('employee-salaries.show', $payroll + ['slip' => 'salary']))
            ->assertOk()->assertSee('Combined-class pay')->assertSee('$2.50 USD');
        $this->post(route('employee-salaries.pay', $receiving), [
            'month' => '2026-11', 'paid_on' => '2026-11-23', 'confirm' => 1,
            'expected_total_cents' => $salary['total_cents'],
        ])->assertSessionHasNoErrors();
        $payment = \App\Models\EmployeeSalaryPayment::where('teacher_id', $receiving->id)->sole();
        $this->assertSame(250, $payment->combined_class_cents);
        $this->assertDatabaseHas('temporary_class_studies', [
            'covering_teacher_id' => $receiving->id, 'salary_payment_id' => $payment->id,
        ]);
        $this->get(route('employee-salaries.show', ['teacher' => $receiving, 'month' => '2026-12']))
            ->assertOk()->assertViewHas('salary', fn ($salary) => $salary['combined_class_cents'] === 0);

        $this->actingAs($this->user('parent'))->get(route('classrooms.matching-class', $params))->assertForbidden();
        $this->post(route('classrooms.study-with', $rooms['E']), $studyData)->assertForbidden();
        $this->assertDatabaseCount('schedules', 6);
    }

    public function test_teacher_absence_is_shown_as_a_free_period_without_releasing_the_room(): void
    {
        $admin = $this->user('administrator');
        $this->actingAs($admin);
        $room = $this->classroom('ATTENDANCE-ROOM', 30);
        $teacher = $this->user('teacher', ['program' => 'Khmer', 'name' => 'Attendance Teacher']);
        $group = $this->classGroup('Khmer', 8, 'A');
        $session = $this->classSession($group, 'Morning', '07:00', '11:00');
        ClassroomBooking::create(collect($this->bookingData($group, $session, $room, $teacher, 'Monday', '07:00', '11:00'))->except('session')->all());
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning', 'class_group_id' => $group->id]);
        $subject = \App\Models\Subject::create(['school_class_id' => $class->id, 'name' => 'History', 'code' => 'ATTENDANCE-HISTORY']);
        foreach (['Monday', 'Tuesday'] as $day) {
            DB::table('schedules')->insert(['school_class_id' => $class->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
                'classroom_id' => $room->id, 'room' => $room->room_number, 'day' => $day, 'starts_at' => '07:00', 'ends_at' => '08:00',
                'entry_type' => 'academic', 'academic_year' => '2026-2027']);
        }
        $service = app(ClassroomAvailabilityService::class);
        $attendance = new \App\Models\TeacherAttendance(['teacher_id' => $teacher->id, 'date' => '2026-11-02', 'program' => 'Khmer', 'recorded_by' => $admin->id]);
        foreach (['absent', 'excused'] as $status) {
            $attendance->fill(['status' => $status])->save();
            $entry = $service->forMoment('2026-11-02 07:30')->firstWhere('classroom.id', $room->id);
            $this->assertSame('Free Period', $entry['activity']);
            $this->assertSame('busy', $entry['status']);
            $this->assertSame('Occupied', $entry['occupancy']);
            $this->assertSame($status, $entry['currentTeacherAttendance']);
            $this->assertSame($status, $entry['cardProgramDetails']['Khmer']['teacher_assignments']->first()['attendance_status']);
            $html = $this->getJson(route('classrooms.data', ['date' => '2026-11-02', 'time' => '07:30']))->assertOk()->json('html');
            $this->assertStringContainsString('data-lesson-state="free"', $html);
            $this->assertStringContainsString('room-teacher-attendance is-'.$status, $html);
            $this->assertStringContainsString($teacher->name, $html);
            $this->get(route('classrooms.show', ['classroom' => $room->id, 'date' => '2026-11-02', 'time' => '07:30']))->assertOk()->assertSee('FREE PERIOD')->assertSee(ucfirst($status));
            $tomorrow = $service->forMoment('2026-11-03 07:30')->firstWhere('classroom.id', $room->id);
            $this->assertNull($tomorrow['currentTeacherAttendance']);
            $this->assertSame('History', $tomorrow['activity']);
        }
        \App\Models\TeacherAttendance::where('teacher_id', $teacher->id)->update(['status' => 'present']);
        $entry = $service->forMoment('2026-11-02 07:30')->firstWhere('classroom.id', $room->id);
        $this->assertSame('History', $entry['activity']);
        $this->assertNull($entry['currentTeacherAttendance']);
        $this->assertDatabaseCount('schedules', 2);
        $this->assertDatabaseCount('classroom_bookings', 1);
    }

    public function test_program_filter_keeps_weekday_rooms_visible_on_saturday(): void
    {
        $bookedRoom = $this->classroom('WEEKLY-BOOKING', 30);
        $lessonRoom = $this->classroom('WEEKLY-LESSON', 30);
        $group = $this->classGroup('Khmer', 8, 'A');
        $session = $this->classSession($group, 'Morning', '07:00', '11:00');
        $teacher = $this->user('teacher');
        ClassroomBooking::create(collect($this->bookingData($group, $session, $bookedRoom, $teacher, 'Monday', '07:00', '11:00'))->except('session')->all());
        $class = SchoolClass::create(['name' => 'Grade 8', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning', 'class_group_id' => $group->id]);
        $subject = \App\Models\Subject::create(['school_class_id' => $class->id, 'name' => 'History', 'code' => 'WEEKLY-HISTORY']);
        \Illuminate\Support\Facades\DB::table('schedules')->insert([
            'school_class_id' => $class->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id,
            'classroom_id' => $lessonRoom->id, 'room' => $lessonRoom->room_number, 'day' => 'Tuesday',
            'starts_at' => '07:00', 'ends_at' => '08:00', 'entry_type' => 'academic', 'academic_year' => '2026-2027',
        ]);
        $service = app(ClassroomAvailabilityService::class);
        $filters = ['program' => 'Khmer', 'grade' => 8, 'session' => 'Morning'];
        $rooms = $service->forMoment('2026-11-07 14:14', $filters);
        $this->assertEqualsCanonicalizing([$bookedRoom->id, $lessonRoom->id], $rooms->pluck('classroom.id')->all());
        foreach ($rooms as $room) {
            $this->assertSame('available', $room['status']);
            $this->assertNull($room['current']);
            $this->assertNull($room['currentLesson']);
        }
        $this->assertCount(0, $service->forMoment('2026-11-07 14:14', ['program' => 'English']));
        $this->assertCount(0, $service->forMoment('2026-11-07 14:14', ['program' => 'Khmer', 'session' => 'Afternoon']));
    }

    public function test_room_cards_match_the_session_teachers_and_enrollment_in_room_details(): void
    {
        $admin = $this->user('administrator');
        $room = $this->classroom('10B', 40);
        $group = ClassGroup::create(['program' => 'Khmer', 'grade' => 10, 'section' => 'B', 'name' => 'Grade 10B', 'status' => 'active']);
        foreach ([['Morning', '07:00', '11:00', 2], ['Afternoon', '13:00', '17:00', 3]] as [$session, $start, $end, $students]) {
            $classSession = $this->classSession($group, $session, $start, $end);
            $teacher = $this->user('teacher', ['name' => $session.' Subject Teacher']);
            ClassroomBooking::create(collect($this->bookingData($group, $classSession, $room, $teacher, 'Monday', $start, $end))->except('session')->all());
            $class = SchoolClass::create(['name' => 'Grade 10', 'section' => 'B', 'program' => 'Khmer', 'session' => $session, 'class_group_id' => $group->id]);
            Student::factory()->count($students)->create(['school_class_id' => $class->id, 'status' => 'active']);
            $subject = \App\Models\Subject::create(['school_class_id' => $class->id, 'name' => $session.' Subject', 'code' => 'CARD-'.$session]);
            \Illuminate\Support\Facades\DB::table('schedules')->insert(['school_class_id' => $class->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'classroom_id' => $room->id, 'room' => $room->room_number, 'day' => 'Monday', 'starts_at' => $start, 'ends_at' => $end, 'entry_type' => 'academic', 'academic_year' => '2026-2027']);
        }
        $this->actingAs($admin);
        foreach ([['18:00', null, 'Afternoon', 3], ['14:00', null, 'Afternoon', 3], ['14:00', 'Morning', 'Morning', 2], ['18:00', 'Afternoon', 'Afternoon', 3]] as [$time, $filter, $expected, $count]) {
            $query = array_filter(['date' => '2026-11-02', 'time' => $time, 'session' => $filter]);
            $html = $this->getJson(route('classrooms.data', $query))->assertOk()->json('html');
            $other = $expected === 'Morning' ? 'Afternoon' : 'Morning';
            $this->assertStringContainsString($expected.' Subject Teacher', $html);
            $this->assertStringNotContainsString($other.' Subject Teacher', $html);
            $this->assertStringContainsString('data-program-session="'.$expected.'" data-enrolled-count="'.$count.'"', $html);
            $this->assertStringContainsString('session='.$expected, $html);
            $this->get(route('classrooms.show', ['classroom' => $room, 'program' => 'Khmer', 'session' => $expected] + $query))
                ->assertOk()->assertViewHas('snapshot', fn ($snapshot) => $snapshot['programDetails']['Khmer']['students'] === $count && $snapshot['programDetails']['Khmer']['teachers']->all() === [$expected.' Subject Teacher']);
        }
    }

    public function test_card_session_buttons_filter_the_room_without_changing_other_rooms(): void
    {
        $admin = $this->user('administrator');
        $rooms = [$this->classroom('S1', 30), $this->classroom('S2', 30)];
        foreach ($rooms as $room) {
            $group = $this->classGroup('Khmer', 8, $room->room_number);
            foreach ([['Morning', '07:00', '11:00'], ['Afternoon', '13:00', '17:00']] as [$session, $start, $end]) {
                $classSession = $this->classSession($group, $session, $start, $end);
                $teacher = $this->user('teacher', ['name' => $room->room_number.' '.$session.' Teacher']);
                ClassroomBooking::create(collect($this->bookingData($group, $classSession, $room, $teacher, 'Monday', $start, $end))->except('session')->all());
            }
        }
        $query = ['date' => '2026-11-02', 'time' => '09:00', 'room_sessions' => [$rooms[0]->id => ['Khmer' => 'Afternoon']]];
        $html = $this->actingAs($admin)->getJson(route('classrooms.data', $query))->assertOk()->json('html');
        $this->assertStringContainsString('data-room-session="Morning"', $html);
        $this->assertStringContainsString('data-room-session="Afternoon"', $html);
        $this->assertStringNotContainsString('data-room-session="Evening"', $html);
        $this->assertStringContainsString('S1 Afternoon Teacher', $html);
        $this->assertStringNotContainsString('S1 Morning Teacher', $html);
        $this->assertStringContainsString('S2 Morning Teacher', $html);
        $this->assertStringNotContainsString('S2 Afternoon Teacher', $html);
        $this->assertStringContainsString('session=Afternoon', $html);
        $query['room_sessions'][$rooms[0]->id]['Khmer'] = 'Invalid';
        $this->getJson(route('classrooms.data', $query))->assertUnprocessable();
    }

    public function test_room_teacher_subjects_use_scoped_lessons_and_identify_booking_supervisors(): void
    {
        $admin = $this->user('administrator');
        $room = $this->classroom('10E', 40);
        $group = ClassGroup::create(['program' => 'Khmer', 'grade' => 10, 'section' => 'E', 'name' => 'Grade 10E', 'status' => 'active']);
        $session = $this->classSession($group, 'Morning', '07:00', '11:00');
        $class = SchoolClass::create(['name' => 'Grade 10', 'section' => 'E', 'program' => 'Khmer', 'session' => 'Morning', 'class_group_id' => $group->id]);
        $afternoon = SchoolClass::create(['name' => 'Grade 10', 'section' => 'E', 'program' => 'Khmer', 'session' => 'Afternoon', 'class_group_id' => $group->id]);
        $teacher = $this->user('teacher', ['name' => 'Lesson Teacher']);
        $supervisor = $this->user('teacher', ['name' => 'Room Supervisor']);
        ClassroomBooking::create(collect($this->bookingData($group, $session, $room, $supervisor, 'Monday', '07:00', '11:00'))->except('session')->all());
        foreach ([[$class, 'Mathematics', 'Monday', '2026-2027'], [$class, 'Mathematics', 'Tuesday', '2026-2027'], [$class, 'Physics', 'Wednesday', '2026-2027'], [$afternoon, 'Chemistry', 'Thursday', '2026-2027'], [$class, 'History', 'Friday', '2025-2026']] as $index => [$cohort, $name, $day, $year]) {
            $subject = \App\Models\Subject::create(['school_class_id' => $cohort->id, 'name' => $name, 'code' => 'TEST-'.$index]);
            \Illuminate\Support\Facades\DB::table('schedules')->insert(['school_class_id' => $cohort->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'classroom_id' => $room->id, 'room' => $room->room_number, 'day' => $day, 'starts_at' => '07:00', 'ends_at' => '08:00', 'entry_type' => 'academic', 'academic_year' => $year]);
        }

        $this->actingAs($admin)->get(route('classrooms.show', ['classroom' => $room, 'program' => 'Khmer', 'session' => 'Morning', 'date' => '2026-11-02', 'time' => '09:00']))
            ->assertOk()
            ->assertSeeInOrder(['Teachers and Subjects', 'Lesson Teacher', 'Mathematics, Physics', 'Room Supervisor', 'No subject assigned', 'Booking supervisor'])
            ->assertViewHas('snapshot', function ($snapshot) {
                $assignments = $snapshot['programDetails']['Khmer']['teacher_assignments'];
                $this->assertCount(2, $assignments);
                $this->assertSame(['Mathematics', 'Physics'], $assignments[0]['subjects']->all());
                $this->assertFalse($assignments[0]['supervisor']);
                $this->assertSame([], $assignments[1]['subjects']->all());
                $this->assertTrue($assignments[1]['supervisor']);

                return true;
            });

        // Preview rotation includes the whole weekly roster for this session.
        $html = $this->getJson(route('classrooms.data', [
            'date' => '2026-11-02', 'time' => '12:00',
            'room_sessions' => [$room->id => ['Khmer' => 'Morning']],
        ]))->assertOk()->json('html');
        $this->assertStringContainsString('data-teacher-rotation', $html);
        $this->assertStringContainsString('Mathematics, Physics', $html);
        $this->assertStringContainsString('Room Supervisor', $html);
        $this->assertStringNotContainsString('Chemistry', $html);
        $this->assertStringNotContainsString('History', $html);
    }

    public function test_program_preview_subject_follows_the_selected_weekday_and_lesson_time(): void
    {
        $room = $this->classroom('C02', 30);
        $class = SchoolClass::create(['name'=>'C02','section'=>'A','program'=>'Japan','session'=>'Evening']);
        $teacher = $this->user('teacher', ['program'=>'Japan']);
        $writingTeacher = $this->user('teacher', ['program'=>'Japan']);
        foreach ([['Monday','Japanese Vocabulary','17:30','18:30'],['Monday','Japanese Grammar','18:30','19:30'],['Tuesday','Japanese Writing','17:30','18:30']] as [$day,$name,$start,$end]) {
            $subject = \App\Models\Subject::create(['school_class_id'=>$class->id,'name'=>$name,'code'=>'JP-'.str_replace(' ','-',$name)]);
            \Illuminate\Support\Facades\DB::table('schedules')->insert(['school_class_id'=>$class->id,'subject_id'=>$subject->id,'teacher_id'=>($day === 'Tuesday' ? $writingTeacher : $teacher)->id,'classroom_id'=>$room->id,'room'=>$room->room_number,'day'=>$day,'starts_at'=>$start,'ends_at'=>$end,'entry_type'=>'academic','academic_year'=>'2026-2027']);
        }
        $service = app(ClassroomAvailabilityService::class);
        foreach ([['2026-11-02','10:00','Japanese Vocabulary'],['2026-11-02','17:45','Japanese Vocabulary'],['2026-11-02','18:30','Japanese Grammar'],['2026-11-03','10:00','Japanese Writing'],['2026-11-02','19:30',null]] as [$date,$time,$expected]) {
            $entry = $service->forDateAndTime($date,$time)->first();
            $this->assertSame($expected,$entry['programDetails']['Japan']['display_lesson']?->subject?->name);
            $this->assertSame(
                ['Japanese Vocabulary', 'Japanese Grammar'],
                $entry['cardProgramDetails']['Japan']['teacher_assignments']->first()['subjects']->all()
            );
            $this->assertSame([$teacher->id, $writingTeacher->id], $entry['cardProgramDetails']['Japan']['teacher_assignments']->pluck('id')->all());
        }
        $entry = $service->forDateAndTime('2026-11-04', '10:00')->first();
        $this->assertCount(2, $entry['cardProgramDetails']['Japan']['teacher_assignments']);
        $this->assertNull($entry['cardProgramDetails']['Japan']['display_lesson']);
    }

    public function test_room_program_selection_follows_the_active_session_in_live_results(): void
    {
        $admin = $this->user('administrator');
        $room = $this->classroom('7D', 40);
        foreach ([['Chinese','Evening','17:30','18:30'],['Khmer','Morning','07:00','11:00'],['Khmer','Afternoon','13:00','17:00']] as [$program,$session,$start,$end]) {
            $group = ClassGroup::firstOrCreate(['program'=>$program,'grade'=>7,'section'=>'D'], ['name'=>$program.' Grade 7D','status'=>'active']);
            $classSession = $this->classSession($group,$session,$start,$end);
            $teacher = $this->user('teacher');
            ClassroomBooking::create(collect($this->bookingData($group,$classSession,$room,$teacher,'Monday',$start,$end))->except('session')->all());
        }
        $this->actingAs($admin);
        foreach ([['10:00','Khmer','Morning'],['14:00','Khmer','Afternoon'],['18:00','Chinese','Evening']] as [$time,$program,$session]) {
            $query = ['date'=>'2026-11-02','time'=>$time];
            $page = $this->get(route('classrooms.index',$query))->assertOk()->getContent();
            $live = $this->getJson(route('classrooms.data',$query))->assertOk()->json('html');
            foreach ([$page,$live] as $html) {
                $this->assertMatchesRegularExpression('/data-room-program="'.$program.'"[^>]*aria-pressed="true"/', $html);
                $this->assertStringContainsString('data-room-context="'.$program.'|'.$session.'"',$html);
                $this->assertStringContainsString('session='.$session,$html);
            }
        }
    }

    public function test_chinese_evening_periods_filter_lessons_and_their_rosters(): void
    {
        $admin = $this->user('administrator');
        $teacher = $this->user('teacher');
        $room = $this->classroom('EV1', 40);
        $classes = [];
        foreach ([1 => ['17:30', '18:30'], 2 => ['18:30', '19:30']] as $period => [$start, $end]) {
            $group = $this->classGroup('Chinese', 1, (string) $period);
            $class = SchoolClass::create(['name' => 'Chinese period '.$period, 'section' => (string) $period, 'program' => 'Chinese', 'session' => 'Evening', 'class_group_id' => $group->id]);
            $subject = \App\Models\Subject::create(['name' => 'Chinese '.$period, 'code' => 'EV-'.$period, 'school_class_id' => $class->id]);
            DB::table('schedules')->insert(['school_class_id' => $class->id, 'subject_id' => $subject->id, 'teacher_id' => $teacher->id, 'classroom_id' => $room->id, 'room' => 'EV1', 'day' => 'Monday', 'starts_at' => $start, 'ends_at' => $end, 'entry_type' => 'academic', 'academic_year' => '2026-2027']);
            Student::factory()->create(['school_class_id' => $class->id, 'status' => 'active']);
            $classes[$period] = $class->id;
        }
        foreach ($classes as $period => $classId) {
            $this->actingAs($admin)->get(route('classrooms.show', ['classroom' => $room, 'program' => 'Chinese', 'session' => 'Evening', 'evening_period' => $period, 'date' => '2026-11-02']))
                ->assertOk()->assertSee('Evening 1')->assertSee('Evening 2')
                ->assertViewHas('lessons', fn ($lessons) => $lessons->pluck('school_class_id')->all() === [$classId])
                ->assertViewHas('attendanceClasses', fn ($classes) => $classes->modelKeys() === [$classId])
                ->assertViewHas('roomStudents', fn ($students) => $students->count() === 1);
        }
        $this->get(route('classrooms.show', ['classroom' => $room, 'evening_period' => 3]))->assertSessionHasErrors('evening_period');
    }

    public function test_room_details_scope_program_session_roster_and_bookings(): void
    {
        $admin = $this->user('administrator');
        $room = $this->classroom('8B', 40);
        $expected = [];
        foreach ([['Khmer', 'Morning', '07:00', '11:00'], ['Khmer', 'Afternoon', '13:00', '17:00'], ['Chinese', 'Evening', '17:30', '18:30']] as [$program, $session, $start, $end]) {
            $group = ClassGroup::firstOrCreate(['program' => $program, 'grade' => 8, 'section' => 'B'], ['name' => $program.' Grade 8B', 'status' => 'active']);
            $classSession = $this->classSession($group, $session, $start, $end);
            $teacher = $this->user('teacher', ['name' => $session.' Teacher']);
            ClassroomBooking::create(collect($this->bookingData($group, $classSession, $room, $teacher, 'Monday', $start, $end))->except('session')->all());
            $cohort = SchoolClass::create(['name' => $session.' Class', 'section' => 'B', 'program' => $program, 'session' => $session, 'class_group_id' => $group->id]);
            $student = Student::factory()->create(['school_class_id' => $cohort->id, 'status' => 'active']);
            $expected[$session] = $student->id;
        }
        foreach (['Morning', 'Afternoon', 'Evening'] as $session) {
            $program = $session === 'Evening' ? 'Chinese' : 'Khmer';
            $this->actingAs($admin)->get(route('classrooms.show', ['classroom' => $room, 'program' => $program, 'session' => $session === 'Evening' ? 'Morning' : $session]))
                ->assertOk()->assertViewHas('selectedSession', $session)
                ->assertViewHas('roomStudents', fn ($students) => $students->pluck('id')->all() === [$expected[$session]])
                ->assertViewHas('classroom', fn ($value) => $value->bookings->count() === 1 && $value->bookings->first()->classSession->session === $session)
                ->assertViewHas('snapshot', fn ($value) => $value['programDetails']->keys()->all() === [$program] && $value['programDetails'][$program]['teachers']->all() === [$session.' Teacher']);
        }
    }

    public function test_building_filter_includes_shared_rooms_without_bookings(): void
    {
        Classroom::create(['room_number' => '7A', 'name' => 'Room 7A', 'building' => 'A', 'capacity' => 40, 'status' => 'active']);
        Classroom::create(['room_number' => 'E01', 'name' => 'English Room E01', 'building' => 'B', 'capacity' => 40, 'status' => 'active']);
        $service = app(ClassroomAvailabilityService::class);
        $rooms = $service->forMoment('2026-11-02 09:00', ['building' => 'A']);
        $this->assertSame(['7A'], $rooms->pluck('classroom.room_number')->all());
        $this->assertSame(1, $service->summary($rooms)['total']);
        $this->assertSame(['E01'], $service->forMoment('2026-11-02 09:00', ['building' => 'B'])->pluck('classroom.room_number')->all());
    }

    public function test_seeder_is_idempotent_builds_the_exact_school_structure_and_preserves_students(): void
    {
        $morning = SchoolClass::create([
            'name' => 'Grade 4',
            'section' => 'A',
            'program' => 'English',
            'session' => 'Morning',
        ]);
        $afternoon = SchoolClass::create([
            'name' => 'Grade 4',
            'section' => 'A',
            'program' => 'English',
            'session' => 'Afternoon',
        ]);
        $student = Student::factory()->create(['school_class_id' => $morning->id]);
        $studentCount = Student::count();

        $this->seed(ClassroomManagementSeeder::class);

        $this->assertSame(54, ClassGroup::count());
        $this->assertSame(108, ClassSession::count());
        $this->assertSame(42, Classroom::count());
        $this->assertSame(30, Classroom::where('building', 'A')->count());
        $this->assertSame(12, Classroom::where('building', 'B')->count());
        $this->assertSame(540, ClassroomBooking::count());
        $this->assertSame($studentCount, Student::count());
        $this->assertSame($morning->id, $student->fresh()->school_class_id);
        $this->assertNotNull($morning->fresh()->class_group_id);
        $this->assertSame($morning->fresh()->class_group_id, $afternoon->fresh()->class_group_id);

        $khmer = ClassGroup::where('program', 'Khmer')->with('sessions')->get();
        $english = ClassGroup::where('program', 'English')->with('sessions')->get();
        $chinese = ClassGroup::where('program', 'Chinese')->with('sessions')->get();

        $this->assertCount(30, $khmer);
        $this->assertCount(12, $english);
        $this->assertCount(12, $chinese);
        $this->assertEqualsCanonicalizing(range(7, 12), $khmer->pluck('grade')->unique()->all());
        foreach (range(7, 12) as $grade) {
            $this->assertEqualsCanonicalizing(
                ['A', 'B', 'C', 'D', 'E'],
                $khmer->where('grade', $grade)->pluck('section')->all(),
            );
        }
        $this->assertEqualsCanonicalizing(range(1, 12), $english->pluck('grade')->all());
        $this->assertEqualsCanonicalizing(range(1, 12), $chinese->pluck('grade')->all());
        $this->assertTrue($english->every(fn (ClassGroup $group) => $group->section === null));
        $this->assertTrue($chinese->every(fn (ClassGroup $group) => $group->section === null));

        foreach ($khmer as $group) {
            $this->assertSessionDefinitions($group, [
                'Morning' => ['07:00', '11:00'],
                'Afternoon' => ['13:00', '17:00'],
            ]);
        }
        foreach ($english as $group) {
            $this->assertSessionDefinitions($group, [
                'Morning' => ['07:00', '11:00'],
                'Afternoon' => ['13:00', '17:00'],
                'Evening' => ['17:30', '18:30'],
            ]);
        }
        foreach ($chinese as $group) {
            $this->assertSessionDefinitions($group, [
                'Evening' => ['17:30', '18:30'],
            ]);
        }

        $expectedRoomNumbers = collect(range(7, 12))
            ->flatMap(fn (int $grade) => collect(['A', 'B', 'C', 'D', 'E'])->map(fn (string $section) => $grade.$section))
            ->merge(collect(range(1, 12))->map(fn (int $room) => sprintf('E%02d', $room)))
            ->all();
        $this->assertEqualsCanonicalizing($expectedRoomNumbers, Classroom::pluck('room_number')->all());

        $identitySnapshot = [
            'groups' => ClassGroup::orderBy('id')->pluck('id')->all(),
            'sessions' => ClassSession::orderBy('id')->pluck('id')->all(),
            'rooms' => Classroom::orderBy('id')->pluck('id')->all(),
            'bookings' => ClassroomBooking::orderBy('id')->pluck('id')->all(),
        ];

        $this->seed(ClassroomManagementSeeder::class);

        $this->assertSame($identitySnapshot['groups'], ClassGroup::orderBy('id')->pluck('id')->all());
        $this->assertSame($identitySnapshot['sessions'], ClassSession::orderBy('id')->pluck('id')->all());
        $this->assertSame($identitySnapshot['rooms'], Classroom::orderBy('id')->pluck('id')->all());
        $this->assertSame($identitySnapshot['bookings'], ClassroomBooking::orderBy('id')->pluck('id')->all());
        $this->assertSame($studentCount, Student::count());
        $this->assertSame($morning->id, $student->fresh()->school_class_id);
    }

    public function test_one_class_identity_owns_multiple_sessions_instead_of_becoming_duplicate_classes(): void
    {
        $group = $this->classGroup('English', 6, null);
        $morning = $this->classSession($group, 'Morning', '07:00', '11:00');
        $afternoon = $this->classSession($group, 'Afternoon', '13:00', '17:00');
        $evening = $this->classSession($group, 'Evening', '17:30', '18:30');

        $this->assertSame(1, ClassGroup::where('program', 'English')->where('grade', 6)->count());
        $this->assertSame($group->id, $morning->class_group_id);
        $this->assertSame($group->id, $afternoon->class_group_id);
        $this->assertSame($group->id, $evening->class_group_id);
        $this->assertEqualsCanonicalizing(
            ['Morning', 'Afternoon', 'Evening'],
            $group->sessions()->pluck('session')->all(),
        );
    }

    public function test_booking_service_rejects_room_teacher_and_class_overlaps_but_reuses_resources_later(): void
    {
        $teacherA = $this->user('teacher', ['program' => 'Khmer']);
        $teacherB = $this->user('teacher', ['program' => 'Khmer']);
        $firstGroup = $this->classGroup('Khmer', 7, 'A', $teacherA);
        $secondGroup = $this->classGroup('Khmer', 7, 'B', $teacherB);
        $firstMorning = $this->classSession($firstGroup, 'Morning', '07:00', '11:00');
        $secondMorning = $this->classSession($secondGroup, 'Morning', '07:00', '11:00');
        $secondAfternoon = $this->classSession($secondGroup, 'Afternoon', '13:00', '17:00');
        $roomA = $this->classroom('T01');
        $roomB = $this->classroom('T02');
        $service = app(ClassroomBookingService::class);

        $first = $service->create($this->bookingData($firstGroup, $firstMorning, $roomA, $teacherA));

        $this->assertValidationError('classroom_id', fn () => $service->create(
            $this->bookingData($secondGroup, $secondMorning, $roomA, $teacherB),
        ));
        $this->assertValidationError('teacher_id', fn () => $service->create(
            $this->bookingData($secondGroup, $secondMorning, $roomB, $teacherA),
        ));
        $this->assertValidationError('class_group_id', fn () => $service->create(
            $this->bookingData($firstGroup, $firstMorning, $roomB, $teacherB),
        ));

        $later = $service->create($this->bookingData(
            $secondGroup,
            $secondAfternoon,
            $roomA,
            $teacherA,
            startsAt: '13:00',
            endsAt: '17:00',
        ));

        $this->assertSame($roomA->id, $first->classroom_id);
        $this->assertSame($roomA->id, $later->classroom_id);
        $this->assertSame($teacherA->id, $first->teacher_id);
        $this->assertSame($teacherA->id, $later->teacher_id);
        $this->assertSame(2, ClassroomBooking::count());
    }

    public function test_availability_is_calculated_from_bookings_and_supports_operational_filters(): void
    {
        $busyGroup = $this->classGroup('Khmer', 7, 'A');
        $upcomingGroup = $this->classGroup('English', 7, null);
        $busySession = $this->classSession($busyGroup, 'Morning', '07:00', '11:00');
        $upcomingSession = $this->classSession($upcomingGroup, 'Morning', '07:30', '11:00');
        $busyRoom = $this->classroom('BUSY');
        $upcomingRoom = $this->classroom('NEXT');
        $availableRoom = $this->classroom('OPEN');
        $outOfServiceRoom = $this->classroom('CLOSED', status: 'out_of_service');
        $bookingService = app(ClassroomBookingService::class);
        $bookingService->create($this->bookingData($busyGroup, $busySession, $busyRoom));
        $bookingService->create($this->bookingData(
            $upcomingGroup,
            $upcomingSession,
            $upcomingRoom,
            startsAt: '07:30',
            endsAt: '11:00',
        ));

        $availability = app(ClassroomAvailabilityService::class);
        $rooms = $availability->forMoment('2026-11-02 07:00');

        $this->assertSame('busy', $this->availabilityStatus($rooms, $busyRoom));
        $this->assertSame('upcoming', $this->availabilityStatus($rooms, $upcomingRoom));
        $this->assertSame('available', $this->availabilityStatus($rooms, $availableRoom));
        $this->assertSame('out_of_service', $this->availabilityStatus($rooms, $outOfServiceRoom));

        $busyOnly = $availability->forMoment('2026-11-02 07:00', ['status' => 'busy']);
        $this->assertSame([$busyRoom->id], $this->availabilityRoomIds($busyOnly));

        $khmerOnly = $availability->forMoment('2026-11-02 07:00', ['program' => 'Khmer']);
        $this->assertSame([$busyRoom->id], $this->availabilityRoomIds($khmerOnly));

        $morningOnly = $availability->forMoment('2026-11-02 07:00', ['session' => 'Morning']);
        $this->assertEqualsCanonicalizing([$busyRoom->id, $upcomingRoom->id], $this->availabilityRoomIds($morningOnly));

        $openSearch = $availability->forMoment('2026-11-02 07:00', ['search' => 'OPEN']);
        $this->assertSame([$availableRoom->id], $this->availabilityRoomIds($openSearch));
    }

    public function test_class_and_classroom_pages_are_viewable_but_management_is_admin_only(): void
    {
        $teacher = $this->user('teacher');
        $group = $this->classGroup('Khmer', 8, 'A', $teacher);
        $session = $this->classSession($group, 'Morning', '07:00', '11:00');
        $room = $this->classroom('VIEW');
        app(ClassroomBookingService::class)->create($this->bookingData($group, $session, $room, $teacher));
        $administrator = $this->user('administrator');
        $parent = $this->user('parent');

        $this->get(route('class-groups.index'))->assertRedirect(route('login'));
        $this->get(route('classrooms.index'))->assertRedirect(route('login'));

        $this->actingAs($parent)->get(route('class-groups.index'))->assertForbidden();
        $this->actingAs($teacher)->get(route('class-groups.index'))->assertOk();
        $this->get(route('class-groups.show', $group))->assertOk();
        $this->get(route('classrooms.index'))->assertOk();
        $this->get(route('classrooms.show', $room))->assertOk();
        $this->get(route('class-groups.create'))->assertForbidden();
        $this->get(route('classrooms.create'))->assertForbidden();
        $this->post(route('classrooms.store'), [
            'name' => 'Forbidden room',
            'room_number' => 'NOPE',
            'capacity' => 40,
            'status' => 'active',
        ])->assertForbidden();
        $this->assertDatabaseMissing('classrooms', ['room_number' => 'NOPE']);

        $this->actingAs($administrator)->get(route('class-groups.create'))->assertOk();
        $this->get(route('classrooms.create'))->assertOk();
        $this->post(route('class-groups.store'), [
            'name' => 'Chinese Grade 2',
            'grade' => 2,
            'section' => null,
            'program' => 'Chinese',
            'capacity' => 30,
            'status' => 'active',
        ])->assertRedirect();
        $this->assertDatabaseHas('class_groups', ['program' => 'Chinese', 'grade' => 2, 'section' => null]);
        $created = ClassGroup::where('program', 'Chinese')->where('grade', 2)->firstOrFail();
        $this->assertSame(['Evening'], $created->sessions()->pluck('session')->all());

        $this->post(route('classrooms.store'), [
            'name' => 'Admin room',
            'room_number' => 'YES',
            'building' => 'A',
            'capacity' => 40,
            'status' => 'active',
        ])->assertRedirect();
        $this->assertDatabaseHas('classrooms', ['room_number' => 'YES']);
    }

    public function test_dashboard_counts_normalized_class_groups_once_regardless_of_sessions_or_legacy_rows(): void
    {
        $first = $this->classGroup('English', 5, null);
        $second = $this->classGroup('Chinese', 5, null);
        foreach ([['Morning', '07:00', '11:00'], ['Afternoon', '13:00', '17:00'], ['Evening', '17:30', '18:30']] as [$name, $start, $end]) {
            $this->classSession($first, $name, $start, $end);
        }
        $this->classSession($second, 'Evening', '17:30', '18:30');
        foreach (['Morning', 'Afternoon', 'Evening'] as $session) {
            SchoolClass::create([
                'name' => 'Grade 5',
                'section' => 'A',
                'program' => 'English',
                'session' => $session,
                'class_group_id' => $first->id,
            ]);
        }

        $administrator = $this->user('administrator');
        $this->actingAs($administrator)->getJson(route('dashboard.data'))
            ->assertOk()
            ->assertJsonPath('summary.classCount', 2);
    }

    public function test_automatic_assignment_creates_weekday_bookings_without_any_conflicts(): void
    {
        $firstTeacher = $this->user('teacher');
        $secondTeacher = $this->user('teacher');
        $first = $this->classGroup('Khmer', 9, 'A', $firstTeacher);
        $second = $this->classGroup('Khmer', 9, 'B', $secondTeacher);
        $this->classSession($first, 'Morning', '07:00', '11:00');
        $this->classSession($second, 'Morning', '07:00', '11:00');
        $this->classroom('AUTO-1');
        $this->classroom('AUTO-2');

        $created = app(AutomaticClassroomAssignmentService::class)->assignAll([$first->id, $second->id]);

        $this->assertCount(10, $created);
        $this->assertSame(10, ClassroomBooking::count());
        $this->assertEqualsCanonicalizing(
            ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
            $created->pluck('day_of_week')->unique()->all(),
        );
        $this->assertNoBookingConflicts($created);
    }

    public function test_automatic_assignment_rolls_everything_back_when_not_all_groups_can_fit(): void
    {
        $first = $this->classGroup('Khmer', 10, 'A', $this->user('teacher'));
        $second = $this->classGroup('Khmer', 10, 'B', $this->user('teacher'));
        $this->classSession($first, 'Morning', '07:00', '11:00');
        $this->classSession($second, 'Morning', '07:00', '11:00');
        $this->classroom('ONLY-ONE');

        $this->assertValidationError('assignment', fn () => app(AutomaticClassroomAssignmentService::class)
            ->assignAll([$first->id, $second->id]));

        $this->assertSame(0, ClassroomBooking::count());
        $this->assertSame(1, Classroom::count());
    }

    private function classGroup(
        string $program,
        int $grade,
        ?string $section,
        ?User $teacher = null,
        int $capacity = 30,
    ): ClassGroup {
        return ClassGroup::create([
            'name' => $program === 'Khmer' ? "Khmer Grade {$grade}{$section}" : "{$program} Grade {$grade}",
            'grade' => $grade,
            'section' => $section,
            'program' => $program,
            'teacher_id' => $teacher?->id,
            'capacity' => $capacity,
            'status' => 'active',
        ]);
    }

    private function classSession(
        ClassGroup $group,
        string $session,
        string $startsAt,
        string $endsAt,
    ): ClassSession {
        return ClassSession::create([
            'class_group_id' => $group->id,
            'session' => $session,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
    }

    private function classroom(string $number, int $capacity = 40, string $status = 'active'): Classroom
    {
        return Classroom::create([
            'name' => 'Room '.$number,
            'room_number' => $number,
            'capacity' => $capacity,
            'status' => $status,
        ]);
    }

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    /** @return array<string, mixed> */
    private function bookingData(
        ClassGroup $group,
        ClassSession $session,
        Classroom $classroom,
        ?User $teacher = null,
        string $day = 'Monday',
        string $startsAt = '07:00',
        string $endsAt = '11:00',
    ): array {
        return [
            'class_group_id' => $group->id,
            'class_session_id' => $session->id,
            'classroom_id' => $classroom->id,
            'teacher_id' => $teacher?->id,
            'day_of_week' => $day,
            'session' => $session->session,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];
    }

    /** @param array<string, array{0: string, 1: string}> $expected */
    private function assertSessionDefinitions(ClassGroup $group, array $expected): void
    {
        $actual = $group->sessions->mapWithKeys(fn (ClassSession $session) => [
            $session->session => [$this->time($session->starts_at), $this->time($session->ends_at)],
        ])->all();

        $this->assertSame($expected, $actual, "Unexpected session rules for {$group->name}.");
    }

    private function assertValidationError(string $key, callable $callback): void
    {
        try {
            $callback();
            $this->fail("Expected a validation error for {$key}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());
        }
    }

    private function availabilityStatus(Collection $rooms, Classroom $classroom): string
    {
        $item = $rooms->first(fn ($item) => $this->availabilityRoomId($item) === $classroom->id);
        $this->assertNotNull($item, "Classroom {$classroom->room_number} is absent from availability.");

        return (string) data_get($item, 'status');
    }

    /** @return list<int> */
    private function availabilityRoomIds(Collection $rooms): array
    {
        return $rooms->map(fn ($item) => $this->availabilityRoomId($item))->sort()->values()->all();
    }

    private function availabilityRoomId(mixed $item): int
    {
        return (int) (data_get($item, 'classroom.id')
            ?? data_get($item, 'classroom_id')
            ?? data_get($item, 'id'));
    }

    private function assertNoBookingConflicts(Collection $bookings): void
    {
        foreach ($bookings as $booking) {
            $overlaps = $bookings->filter(fn (ClassroomBooking $candidate) => $candidate->id !== $booking->id
                && $candidate->day_of_week === $booking->day_of_week
                && $this->time($candidate->starts_at) < $this->time($booking->ends_at)
                && $this->time($candidate->ends_at) > $this->time($booking->starts_at));

            $this->assertFalse($overlaps->contains('classroom_id', $booking->classroom_id));
            $this->assertFalse($overlaps->contains('class_group_id', $booking->class_group_id));
            if ($booking->teacher_id !== null) {
                $this->assertFalse($overlaps->contains('teacher_id', $booking->teacher_id));
            }
        }
    }

    private function time(mixed $value): string
    {
        return substr((string) $value, 0, 5);
    }
}
