<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Examination;
use App\Models\Fee;
use App\Models\Grade;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Support\SchoolModules;
use Database\Seeders\SchoolSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SchoolTest extends TestCase
{
    use RefreshDatabase;

    private function homework(Subject $subject, array $marks, string $date = '2026-12-10', string $state = 'published')
    {
        $work = \App\Models\Assignment::create(['subject_id'=>$subject->id, 'title'=>'Practice',
            'description'=>'Practice', 'due_date'=>$date, 'publication_state'=>$state]);
        foreach ($marks as $id => $score) {
            $file = $work->submissions()->make(['student_id'=>$id, 'pdf'=>'test']);
            $file->score = $score;
            $file->save();
        }
        return $work;
    }

    public function test_only_current_homeroom_teachers_can_enter_monthly_homework(): void
    {
        $teacher = $this->account('teacher');
        $group = \App\Models\ClassGroup::create([
            'name'=>'Grade 1', 'grade'=>1, 'program'=>'English', 'section'=>'A',
            'status'=>'active', 'homeroom_teacher_id'=>$teacher->id,
        ]);
        $room = SchoolClass::create(['name'=>'Grade 1', 'program'=>'English', 'section'=>'A',
            'capacity'=>30, 'teacher_id'=>$teacher->id, 'class_group_id'=>$group->id]);
        $id = $this->student(['school_class_id'=>$room->id])->id;
        $url = "/school/examinations?class=$room->id&month=2026-12";
        $save = route('teacher.scores.store', $room->id);
        $payload = fn ($score) => ['month'=>'2026-12', 'scores'=>['homework'=>[$id=>$score]]];
        $physics = Subject::create(['name'=>'Physics', 'code'=>'PHYS', 'school_class_id'=>$room->id]);
        $this->actingAs($teacher)->get($url)->assertOk()->assertSee("scores[homework][$id]", false)
            ->assertSee('max="10" step=".01" placeholder=""', false)
            ->assertSeeInOrder([
                'scope="col" data-col="subject'.$physics->id.'"',
                'scope="col" data-col="homework"',
                'scope="col" data-col="attendance"',
                '<th>Total',
            ], false);
        $this->postJson($save, $payload(11))->assertUnprocessable();
        $this->post($save, $payload(8.5))->assertSessionHasNoErrors()->assertRedirect();
        $this->getJson($url)->assertJsonPath("rows.$id.homework", 8.5);
        $this->actingAs($this->account('administrator'))->postJson($save, $payload(9))->assertForbidden();
    }

    public function test_homework_is_automatic_and_equally_weighted_by_subject(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $teacher = $this->account('teacher');
        $room = SchoolClass::create(['name'=>'Grade 1', 'program'=>'English', 'section'=>'A',
            'capacity'=>30, 'teacher_id'=>$teacher->id]);
        $id = $this->student(['school_class_id'=>$room->id])->id;
        $a = Subject::create(['name'=>'Reading', 'code'=>'READ', 'school_class_id'=>$room->id]);
        $b = Subject::create(['name'=>'Writing', 'code'=>'WRITE', 'school_class_id'=>$room->id]);
        $work = $this->homework($a, [$id=>10]);
        $this->homework($a, [$id=>8]);
        $this->homework($b, [$id=>6]);
        $this->homework($a, [$id=>null]);
        $this->homework($a, [], '2026-12-30');
        $this->homework($a, [], '2026-12-01', 'draft');
        $this->homework($a, [], '2026-11-01');
        $url = "/school/examinations?class=$room->id&month=2026-12";
        $this->actingAs($teacher)->get($url)->assertOk()->assertDontSee('name="scores[homework]', false)
            ->assertSee('Marks<br>10 · 8 · 6', false)->assertSee('1 pending')
            ->assertViewHas('marks', fn ($marks) => $marks[$id]['homework'] == 7.5);
        $this->postJson(route('teacher.scores.store', $room->id), [
            'month'=>'2026-12', 'scores'=>['homework'=>[$id=>10]],
        ])->assertForbidden();
        $work->submissions()->update(['score'=>8]);
        $this->homework($b, []);
        $this->getJson($url)->assertJsonPath("rows.$id.homework", 5.5);
    }

    public function test_homework_is_separate_by_enrollment_and_deadline_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $scores = app(\App\Services\MonthlyHomeworkScores::class);
        $room = SchoolClass::create(['name'=>'Grade 7', 'section'=>'B', 'program'=>'English']);
        $other = SchoolClass::create(['name'=>'Grade 7', 'section'=>'B', 'program'=>'Chinese']);
        $student = $this->student(['school_class_id'=>$room->id]);
        $student->studyClasses()->attach($other);
        $id = $student->id;
        $a = Subject::create(['name'=>'Reading', 'code'=>'ENG1', 'school_class_id'=>$room->id]);
        $b = Subject::create(['name'=>'Reading', 'code'=>'CH1', 'school_class_id'=>$other->id]);
        $this->homework($a, [$id=>8.75]);
        $this->homework($a, [$id=>2], '2025-12-10');
        $this->homework($b, [$id=>6.5]);
        $this->assertEquals(8.75, $scores->calculate($room, [$id], '2026-12')[$id]);
        $this->assertEquals(2, $scores->calculate($room, [$id], '2025-12')[$id]);
        $this->assertEquals(6.5, $scores->calculate($other, [$id], '2026-12')[$id]);
        $this->assertSame([], $scores->calculate($other, [$id], '2026-11'));
    }

    public function test_homework_scheduler_pending_grades_late_scores_and_cancellation(): void
    {
        $this->travelTo(now('Asia/Phnom_Penh')->setDate(2026, 12, 17)->setTime(11, 59));
        $room = SchoolClass::create(['name'=>'Grade 7', 'section'=>'B', 'program'=>'English']);
        $id = $this->student(['school_class_id'=>$room->id])->id;
        $subject = Subject::create(['name'=>'Writing', 'code'=>'WR', 'school_class_id'=>$room->id]);
        $work = $this->homework($subject, [], '2026-12-17', 'archived');
        $work->update(['due_time'=>'12:00:00']);
        $report = fn () => app(\App\Services\MonthlyHomeworkScores::class)->report($room, [$id], '2026-12');
        $this->assertSame([], $report()['marks']);
        $this->travel(2)->minutes();
        $this->artisan('school:homework-overdue')->expectsOutput("Class {$room->id} / 2026-12 / 1 missing")->assertSuccessful();
        $this->assertEquals(0, $report()['marks'][$id]);
        $file = $work->submissions()->create(['student_id'=>$id, 'pdf'=>'test']);
        $this->assertSame(1, $report()['students'][$id]['pending']);
        $this->assertSame([], $report()['marks']);
        $file->forceFill(['score'=>7.5])->save();
        $this->assertEquals(7.5, $report()['marks'][$id]);
        $work->update(['publication_state'=>'draft']);
        $this->assertSame([], $report()['marks']);
    }

    public function test_homework_finalization_policy_and_audited_correction_are_admin_only(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 17));
        $admin = $this->account('administrator');
        $room = SchoolClass::create(['name'=>'Grade 7', 'section'=>'B', 'program'=>'English']);
        $id = $this->student(['school_class_id'=>$room->id])->id;
        $subject = Subject::create(['name'=>'Writing', 'code'=>'WR', 'school_class_id'=>$room->id]);
        $work = $this->homework($subject, [$id=>9], '2027-01-01');
        $url = route('scores.homework', $room);
        $sheet = "/school/examinations?class=$room->id&month=2026-12";
        $policy = ['action'=>'policy', 'month'=>'2026-12', 'policy'=>'created'];
        $this->actingAs($this->account('teacher'))->postJson($url, $policy)->assertForbidden();
        $this->actingAs($admin)->get($sheet)->assertOk()->assertSee('<strong></strong>', false);
        $this->post($url, $policy)->assertSessionHasNoErrors();
        $this->post($url, ['month'=>'2026-12', 'action'=>'finalize', 'revision'=>0])->assertSessionHasNoErrors();
        $file = $work->submissions()->sole();
        $this->patchJson(route('assignments.score', [$work, $file]), ['revision'=>'legacy','score'=>8.75])->assertOk();
        $revision = $this->getJson($sheet)->assertJsonPath("rows.$id.homework", 9)->json('homeworkReport.revision');
        $correction = ['action'=>'correct', 'revision'=>$revision, 'month'=>'2026-12'];
        $this->postJson($url, $correction)->assertJsonValidationErrors('reason');
        $this->post($url, $correction + ['reason'=>'Reviewed corrected score'])->assertSessionHasNoErrors();
        $this->postJson($url, $correction + ['reason'=>'Stale request'])->assertStatus(409);
        $this->getJson($sheet)->assertJsonPath("rows.$id.homework", 8.75);
        $this->assertDatabaseCount('homework_finalizations', 2);
        $this->post($url, ['policy'=>'deadline'] + $policy)->assertSessionHasNoErrors();
        $this->assertSame([], app(\App\Services\MonthlyHomeworkScores::class)->calculate($room->fresh(), [$id], '2027-01'));
        $this->getJson($sheet)->assertJsonPath("rows.$id.homework", 8.75);
    }

    public function test_khmer_sheets_exclude_homework_even_with_graded_assignments(): void
    {
        $teacher = $this->account('teacher');
        $room = SchoolClass::create(['name'=>'Grade 8', 'program'=>'Khmer', 'section'=>'A',
            'capacity'=>30, 'teacher_id'=>$teacher->id]);
        $id = $this->student(['school_class_id'=>$room->id])->id;
        foreach (range(1, 12) as $n) {
            $subject = Subject::create(['name'=>"Course $n", 'code'=>"C$n", 'school_class_id'=>$room->id,
                'teacher_id'=>$teacher->id]);
            $this->homework($subject, [$id=>10]);
            if ($n === 10 || $n === 11) {
                $report = app(\App\Services\MonthlyHomeworkScores::class)->report($room, [$id], '2026-12');
                $this->assertEquals(10, $report['marks'][$id]);
                $this->assertSame($n, $report['students'][$id]['eligible']);
            }
        }
        $this->actingAs($teacher)->get("/school/examinations?class=$room->id&month=2026-12")
            ->assertOk()->assertDontSee('data-col="homework"', false)
            ->assertViewHas('marks', fn ($marks) => !isset($marks[$id]['homework']))
            ->assertViewHas('limits', fn ($limits) => !isset($limits['homework']) && $limits['attendance'] === 10);
        $this->actingAs($this->account('administrator'))->postJson(route('scores.samples', $room), [
            'sample'=>1, 'month'=>'2026-12', 'program'=>'Khmer',
        ])->assertOk();
        $this->get("/school/examinations?class=$room->id&month=2026-12")->assertOk()
            ->assertDontSee('Homework settings')
            ->assertViewHas('results', fn ($results) => !$results[$id]['provisional'] && $results[$id]['rank'] === 1);
    }

    private function account(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }

    private function student(array $attributes = []): Student
    {
        return Student::create(array_merge([
            'student_number' => 'ST-'.fake()->unique()->numerify('#####'), 'name' => 'Test Student',
            'email' => fake()->unique()->safeEmail(), 'gender' => 'female', 'date_of_birth' => '2013-04-12',
            'school_class_id' => SchoolClass::create(['name' => fake()->unique()->word(), 'section' => 'A', 'capacity' => 30])->id,
            'guardian_name' => 'Test Guardian', 'guardian_phone' => '555-0100', 'enrollment_date' => today()->toDateString(), 'status' => 'active',
        ], $attributes));
    }

    public function test_class_program_session_and_weekly_schedule_are_scoped(): void
    {
        $admin = $this->account('administrator');
        $this->actingAs($admin)->post('/school/classes', ['name' => 'English 1', 'section' => 'A', 'program' => 'English', 'session' => 'Evening', 'room' => 'E1', 'capacity' => 30])->assertSessionHasNoErrors();
        $class = SchoolClass::where('name', 'English 1')->firstOrFail();
        $subject = Subject::create(['name' => 'History', 'code' => 'HIS-E1', 'school_class_id' => $class->id]);
        $qualified = $this->account('teacher'); $qualified->program = 'English'; $qualified->save();
        app(\App\Services\TeacherManagementService::class)->saveProfile($qualified, ['History'], null, [['weekday' => 'Monday', 'start_time' => '16:30', 'end_time' => '18:30', 'unavailable' => false]]);
        $subject->update(['teacher_id' => $qualified->id]);
        $lesson = ['subject_id' => $subject->id, 'day' => 'Monday', 'starts_at' => '16:30', 'ends_at' => '17:30', 'room' => 'E1'];
        $this->post('/school/schedules', $lesson)->assertSessionHasNoErrors();
        $this->post('/school/schedules', array_merge($lesson, ['day' => 'Tuesday', 'starts_at' => '08:00', 'ends_at' => '09:00']))->assertSessionHasErrors('starts_at');
        $this->get(route('classes.timetable', $class))->assertOk()->assertSee('History')->assertSee('16:30')->assertSee('Monday')->assertSee('English');
        $this->get('/school/classes/'.$class->id)->assertOk()->assertSee('History');

        $studentAccount = $this->account('student');
        $parent = $this->account('parent');
        $this->student(['school_class_id' => $class->id, 'user_id' => $studentAccount->id, 'parent_id' => $parent->id]);
        $this->get('/students?program=English&session=Evening')->assertOk()->assertViewHas('students', fn ($students) => $students->total() === 1)->assertSee(route('classes.timetable', $class));
        $this->actingAs($studentAccount)->get(route('classes.timetable', $class))->assertOk()->assertSee('History');
        $this->actingAs($parent)->get(route('classes.timetable', $class))->assertOk();
        $other = SchoolClass::create(['name' => 'Private', 'section' => 'B']);
        $this->get(route('classes.timetable', $other))->assertNotFound();
        $this->actingAs($studentAccount)->get(route('classes.timetable', $other))->assertNotFound();
    }

    public function test_guests_are_redirected_and_auth_pages_render(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('A good day to learn.');
        $this->get('/register')->assertNotFound();
    }

    public function test_public_registration_is_disabled_and_provisioned_accounts_can_sign_in(): void
    {
        $this->post('/register', ['name' => 'New Student', 'email' => 'new@example.com', 'password' => 'SecurePass123', 'password_confirmation' => 'SecurePass123', 'role' => 'administrator'])->assertNotFound();
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
        $this->actingAs($this->account('administrator'))->post('/school/users', ['name' => 'New Student', 'email' => 'new@example.com', 'password' => 'SecurePass123', 'role' => 'student'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('student', User::where('email', 'new@example.com')->firstOrFail()->role);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->post('/login', ['email' => 'new@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'new@example.com', 'password' => 'SecurePass123'])->assertRedirect('/dashboard');
        $this->assertAuthenticated();
    }

    public function test_demo_dashboards_and_every_authorized_module_render_for_all_roles(): void
    {
        $this->seed(SchoolSeeder::class);
        foreach (['admin', 'teacher', 'student', 'parent'] as $name) {
            $user = User::where('email', $name.'@school.test')->firstOrFail();
            $this->actingAs($user);
            $this->get('/dashboard')->assertOk()->assertSee($name === 'student' ? 'Today’s lessons' : 'Welcome back');
            $this->get('/students')->assertStatus($name === 'student' ? 302 : 200);
            foreach (SchoolModules::all() as $module => $meta) {
                $this->get('/school/'.$module)->assertStatus(SchoolModules::canView($user, $module) ? ($name === 'student' ? 302 : 200) : 403);
                $this->get('/school/'.$module.'/create')->assertStatus(SchoolModules::canWrite($user, $module) ? 200 : 403);
                if (SchoolModules::canWrite($user, $module)) {
                    $record = SchoolModules::query($module, $user)->first();
                    if ($record) {
                        $this->get('/school/'.$module.'/'.$record->id.'/edit')->assertOk();
                    }
                }
            }
        }
        $this->actingAs(User::where('role', 'administrator')->first())->get('/reports')->assertOk();
        $this->get('/students/create')->assertOk();
        $this->get('/students/'.Student::first()->id.'/edit')->assertOk();
        $this->get('/students/'.Student::first()->id)->assertOk()->assertSee('Examination results');
    }

    public function test_administrator_can_enroll_update_search_and_delete_student_with_photo(): void
    {
        Storage::fake('public');
        $this->actingAs($this->account('administrator'));
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'B']);
        $data = ['student_number' => 'ST-100', 'name' => 'New Student', 'gender' => 'male', 'date_of_birth' => '2012-01-01', 'email' => 'enrolled@example.com', 'school_class_id' => $class->id, 'guardian_name' => 'Guardian', 'guardian_phone' => '12345', 'enrollment_date' => today()->toDateString(), 'status' => 'active'];
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $this->post('/students', $data + ['photo' => UploadedFile::fake()->createWithContent('photo.png', $png)])->assertSessionHasNoErrors()->assertRedirect();
        $student = Student::firstOrFail();
        $path = $student->photo;
        Storage::disk('public')->assertExists($path);
        $this->put('/students/'.$student->id, array_merge($data, ['name' => 'Updated Student', 'photo' => null]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($path, $student->fresh()->photo);
        $this->get('/students?search=Updated')->assertSee('Updated Student');
        $this->post('/students', $data)->assertSessionHasErrors(['email']);
        $this->delete('/students/'.$student->id)->assertRedirect('/students');
        $this->assertDatabaseMissing('students', ['id' => $student->id]);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_student_ids_are_automatic_unique_and_preserved_on_update(): void
    {
        $this->actingAs($this->account('administrator'));
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'B']);
        $data = ['name' => 'Auto Student', 'gender' => 'male', 'date_of_birth' => '2012-01-01', 'email' => 'auto@example.com', 'school_class_id' => $class->id, 'guardian_name' => 'Guardian', 'guardian_phone' => '12345', 'enrollment_date' => today()->toDateString(), 'status' => 'active'];

        $this->get('/students/create')->assertOk()->assertSee('Assigned automatically when enrolled');
        $this->post('/students', $data)->assertSessionHasNoErrors()->assertRedirect();
        $first = Student::where('email', $data['email'])->firstOrFail();
        $this->assertSame('STU001', $first->student_number);

        $this->post('/students', array_merge($data, ['email' => 'second@example.com', 'student_number' => 'CUSTOM-ID']))->assertSessionHasNoErrors();
        $second = Student::where('email', 'second@example.com')->firstOrFail();
        $this->assertSame('STU002', $second->student_number);
        $this->put('/students/'.$second->id, array_merge($data, ['email' => $second->email, 'student_number' => 'CHANGED']))->assertSessionHasNoErrors();
        $this->assertSame('STU002', $second->fresh()->student_number);

        $this->delete('/students/'.$second->id)->assertRedirect();
        $this->post('/students', array_merge($data, ['email' => 'third@example.com']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('students', ['email' => 'third@example.com', 'student_number' => 'STU003']);
    }

    public function test_parent_and_student_cannot_access_unrelated_records_or_modify_students(): void
    {
        $parent = $this->account('parent');
        $studentUser = $this->account('student');
        $own = $this->student(['parent_id' => $parent->id, 'user_id' => $studentUser->id, 'name' => 'Linked Child']);
        $other = $this->student(['name' => 'Private Child']);
        foreach ([$parent, $studentUser] as $user) {
            $this->actingAs($user)->followingRedirects()->get('/students')->assertOk()->assertSee('Linked Child')->assertDontSee('Private Child');
            $this->followingRedirects()->get('/students/'.$own->id)->assertOk();
            $this->get('/students/'.$other->id)->assertForbidden();
            $this->get('/students/create')->assertForbidden();
            $this->post('/students', [])->assertForbidden();
            $this->put('/students/'.$own->id, [])->assertForbidden();
            $this->delete('/students/'.$own->id)->assertForbidden();
            $this->get('/reports')->assertForbidden();
        }
        $this->actingAs($parent);
        $fee = Fee::create(['student_id' => $other->id, 'description' => 'Private tuition', 'amount' => 100, 'paid' => 0, 'due_date' => today()]);
        $this->get('/school/fees')->assertDontSee('Private tuition');
        $this->put('/school/fees/'.$fee->id, [])->assertNotFound();
    }

    public function test_teacher_examinations_sort_teaching_and_homeroom_classes_by_grade(): void
    {
        $teacher = $this->account('teacher');
        $home = \App\Models\ClassGroup::create([
            'name' => 'Grade 10', 'grade' => 10, 'program' => 'Khmer', 'section' => 'A',
            'status' => 'active', 'homeroom_teacher_id' => $teacher->id,
        ]);
        SchoolClass::create(['name' => 'Grade 10', 'section' => 'A', 'capacity' => 30, 'class_group_id' => $home->id]);
        foreach ([12, 2, 8] as $grade) {
            $room = SchoolClass::create(['name' => "Grade $grade", 'section' => 'A', 'capacity' => 30]);
            Subject::create(['name' => 'Math', 'code' => "M$grade", 'school_class_id' => $room->id, 'teacher_id' => $teacher->id]);
        }

        $this->actingAs($teacher)->get('/school/examinations')->assertOk()
            ->assertSeeInOrder(['Grade 2', 'Grade 8', 'Grade 10', 'Grade 12']);
    }

    public function test_grade_form_enforces_subject_access_and_cannot_bypass_monthly_scoring(): void
    {
        $teacher = $this->account('teacher');
        $student = $this->student();
        $subject = Subject::create(['name'=>'Math', 'code'=>'G1', 'teacher_id'=>$teacher->id, 'school_class_id'=>$student->school_class_id]);
        $exam = Examination::create(['name'=>'Quiz', 'subject_id'=>$subject->id, 'date'=>today(), 'total_marks'=>20]);
        $data = ['student_id'=>$student->id, 'examination_id'=>$exam->id, 'marks'=>'19.25'];
        $this->actingAs($this->account('teacher'))->post('/school/grades', $data)->assertSessionHasErrors('examination_id');
        $this->actingAs($teacher)->post('/school/grades', ['marks'=>21]+$data)->assertSessionHasErrors('marks');
        $this->post('/school/grades', $data)->assertSessionHasNoErrors();
        $grade = Grade::firstOrFail();
        $this->assertSame('Quiz', $grade->academic_context['examination_type']);
        $this->assertEquals(19.25, $grade->marks);
        $this->post('/school/examinations/classes/'.$student->school_class_id.'/scores', [
            'month'=>'2026-12', 'scores'=>['subject'.$subject->id=>[$student->id=>0]],
        ])->assertSessionHasNoErrors();
        $monthly = Grade::where('id', '!=', $grade->id)->firstOrFail();
        $this->put('/school/grades/'.$monthly->id, ['marks'=>10]+$data)->assertSessionHasErrors('score');
        $this->assertEquals(0, $monthly->fresh()->marks);
    }

    public function test_senior_score_limits_are_specific_to_grade_track_and_month(): void
    {
        $admin = $this->account('administrator');
        $teacher = $this->account('teacher');
        $this->actingAs($admin)->get('/school/examinations')->assertOk()->assertSee('Class Scores');
        $this->put('/school/examinations/maximums', ['profile'=>'11-science', 'maximums'=>['Mathematics'=>0]])
            ->assertSessionHasErrors('maximums');
        foreach ([[11,'science','D',125,75], [12,'social_science','A',75,125]] as [$level,$stream,$section,$math,$khmer]) {
            $group = \App\Models\ClassGroup::create([
                'name'=>"Grade $level", 'program'=>'Khmer', 'grade'=>$level, 'section'=>$section,
                'status'=>'active', 'stream'=>$stream,
            ]);
            $student = $this->student();
            $room = SchoolClass::findOrFail($student->school_class_id);
            $room->update(['program'=>'Khmer', 'name'=>"Grade $level", 'class_group_id'=>$group->id, 'section'=>$section]);
            $profile = \App\Services\KhmerScoreScale::forRoom($room->fresh());
            $this->assertSame($khmer, $profile['Khmer Literature']);
            foreach (array_keys($profile) as $i=>$name) {
                $subject = Subject::create(['name'=>$name, 'code'=>"S$level-$i", 'teacher_id'=>$teacher->id, 'school_class_id'=>$room->id]);
                if ($name === 'Mathematics') $key = 'subject'.$subject->id;
            }
            Subject::create(['name'=>'Earth Science','code'=>"ES$level", 'school_class_id'=>$room->id]);
            $this->actingAs($teacher)->get("/school/examinations?class=$room->id&month=2026-11")
                ->assertOk()->assertSee('/ 735')->assertSee('data-col="'.$key.'" data-max="'.$math.'"', false);
            $url = "/school/examinations/classes/$room->id/scores";
            $this->post($url, ['month'=>'2026-11','scores'=>[$key=>[$student->id=>$math+1]]])->assertSessionHasErrors('score');
            $this->post($url, ['month'=>'2026-11','scores'=>[$key=>[$student->id=>$math]]])->assertSessionHasNoErrors();
            $grade = Grade::where('student_id',$student->id)->firstOrFail();
            $this->assertSame($stream, $grade->academic_context['track']);
            $this->assertEquals($math, $grade->examination->total_marks);
            $this->actingAs($admin)->put('/school/examinations/'.$grade->examination_id, ['total_marks'=>1000])
                ->assertSessionHasErrors('score');
        }
    }

    public function test_khmer_score_profiles_and_monthly_history(): void
    {
        $admin = $this->account('administrator');
        $teacher = $this->account('teacher');
        $second = $this->account('teacher');
        $profiles = \App\Services\KhmerScoreScale::profiles();
        foreach ($profiles as $profile) {
            $limits = \App\Services\KhmerScoreScale::maxima($profile);
            $this->assertSame($profile['grade'] < 11 ? 650 : 725, array_sum($limits));
            $this->assertSame(match ($profile['stream']) {
                'science' => 125, 'social_science' => 75, default => 100,
            }, $limits['Mathematics']);
        }
        $limits = \App\Services\KhmerScoreScale::maxima($profiles[7]);
        $student = $this->student();
        $room = SchoolClass::findOrFail($student->school_class_id);
        $room->update(['program'=>'Khmer', 'name'=>'Grade 7', 'section'=>'B']);
        $payload = ['month'=>'2026-12', 'scores'=>[]];
        foreach ($limits as $name => $max) {
            $subject = Subject::create([
                'name'=>$name, 'code'=>'K'.count($payload['scores']), 'school_class_id'=>$room->id,
                'teacher_id'=>$name === 'Mathematics' ? $teacher->id : $second->id,
            ]);
            $keys[$name] = 'subject'.$subject->id;
            $payload['scores'][$keys[$name]] = [$student->id => $max * .8];
        }
        $url = "/school/examinations/classes/$room->id/scores";
        $page = "/school/examinations?class=$room->id&month=2026-12";
        $this->actingAs($teacher)->get($page)->assertOk()->assertSee('/ 660')->assertSee('Pending');
        $this->post($url, $payload)->assertForbidden();
        $preview = route('teacher.scores.preview', $room);
        $version = $this->get($page)->viewData('version');
        $this->postJson($preview, $payload + ['version'=>$version])->assertForbidden();
        $settings = ['profile'=>7, 'maximums'=>array_replace($limits, ['Biology'=>75])];
        $this->put('/school/examinations/maximums', $settings)->assertForbidden();
        $this->actingAs($admin)->get('/school/examinations?scores=1')->assertOk()->assertSee('Save Grade 7');
        foreach ([-1, 50.01, '2.555', 'bad'] as $bad) {
            $invalid = $payload;
            $invalid['scores'][$keys['Biology']][$student->id] = $bad;
            $this->post($url, $invalid)->assertSessionHasErrors('score');
        }
        $this->assertDatabaseCount('grades', 0);
        $partial = $payload;
        $partial['scores'][$keys['Biology']][$student->id] = '';
        $partial['scores'][$keys['Mathematics']][$student->id] = '80.25';
        $this->post($url, $partial)->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee('490.25')->assertSee('Pending');
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('grades', 11);
        $work = $this->homework($subject, [$student->id=>null]);
        $this->getJson($page)->assertJsonPath("results.$student->id.total", 530)
            ->assertJsonPath("results.$student->id.rank", 1);
        $work->submissions()->update(['score'=>8]);
        $version = $this->get($page)->assertOk()->assertSee('class="sb-total">530<', false)->assertSee('class="sb-mean">80.30<', false)->viewData('version');
        $this->postJson($preview, ['version'=>$version, 'month'=>'2026-12',
            'scores'=>[$keys['Mathematics']=>[$student->id=>52]]])->assertOk()
            ->assertJsonPath("results.$student->id.total", 502);
        $this->getJson($page)->assertJsonPath("results.$student->id.total", 530);
        $this->post($url, ['month'=>'2026-12', 'scores'=>[$keys['Mathematics']=>[$student->id=>52]]])->assertSessionHasNoErrors();
        foreach (['01'=>'absent','02'=>'excused','03'=>'late'] as $day=>$status) {
            \App\Models\ClassAttendance::create(['school_class_id'=>$room->id, 'student_id'=>$student->id,
                'date'=>"2026-12-$day", 'status'=>$status]);
        }
        $this->getJson($page)->assertJsonPath("results.$student->id.total", 499.75)
            ->assertJsonPath("results.$student->id.maximum", 660)
            ->assertJsonPath("results.$student->id.average", '75.72')
            ->assertJsonPath("results.$student->id.provisional", false)
            ->assertJsonPath("results.$student->id.grade", 'C+')->assertJsonPath("results.$student->id.rank", 1);
        $quiz = Examination::create(['name'=>'December quiz', 'subject_id'=>$subject->id,
            'date'=>'2026-12-10', 'total_marks'=>100]);
        Grade::create(['student_id'=>$student->id, 'examination_id'=>$quiz->id, 'marks'=>5]);
        foreach (['asc', 'desc'] as $direction) {
            $this->get('/school/grades?direction='.$direction)->assertOk()
                ->assertDontSee('Monthly total')->assertDontSee('Monthly rank')
                ->assertDontSee('<th>Examination</th>', false)->assertDontSee('class="field-examination_id"', false)
                ->assertSeeInOrder(['Exam rank', '5%']);
        }
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->put('/school/examinations/maximums', $settings)->assertSessionHasNoErrors()->assertRedirect();
        $this->get($page)->assertSee('/ 660')->assertSee('79.96');
        $this->get("/school/examinations?class=$room->id&month=2027-01")->assertOk()->assertSee('/ 685')->assertSee('Pending');
        $this->actingAs($teacher)->post($url, [
            'month'=>'2026-12', 'scores'=>[$keys['Mathematics']=>[$student->id=>'']],
        ])->assertSessionHasNoErrors();
        $grade = Grade::whereHas('examination.subject', fn ($q) => $q->where('name','Mathematics'))->firstOrFail();
        $this->assertEquals(80, $grade->marks);
        $this->assertSame('2026-2027', $grade->academic_context['academic_year']);
        $this->assertSame([$teacher->id], $grade->academic_context['assigned_teacher_ids']);
        $student->studyClasses()->detach($room->id);
        $room->update(['name'=>'Grade 8']);
        $this->assertSame(7, $grade->fresh()->academic_context['grade']);
        $this->assertSame(650, array_sum($grade->examination->score_scheme));
    }

    public function test_history_includes_completed_activity_and_attendance_months_only(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2027-01-01 00:01:00', config('classrooms.timezone')));
        $teacher = $this->account('teacher');
        $room = SchoolClass::create(['name'=>'Grade 1', 'program'=>'English', 'section'=>'A',
            'capacity'=>30, 'teacher_id'=>$teacher->id]);
        $student = $this->student(['school_class_id'=>$room->id]);
        $this->actingAs($teacher);
        \Illuminate\Support\Facades\DB::table('attendance_scores')->insert([
            'school_class_id'=>$room->id, 'student_id'=>$student->id, 'month'=>'2026-11-01', 'marks'=>3,
        ]);
        foreach (['2026-12'=>'hygiene', '2027-01'=>'hygiene'] as $month=>$key) {
            $response = $this->post("/school/examinations/classes/$room->id/scores", [
                'month'=>$month, 'scores'=>[$key=>[$student->id=>8]], 'follow_month'=>$month === '2026-12',
            ])->assertSessionHasNoErrors();
            if ($month === '2026-12') {
                $response->assertRedirect(route('modules.index', ['examinations','class'=>$room->id,'month'=>'2027-01']));
            }
        }
        $url = "/school/examinations?class=$room->id";
        $this->get($url)->assertOk()->assertViewHas('historyMonths', fn ($months) => $months->all() === ['2026-12','2026-11'])
            ->assertSee('<td>Hygiene</td>', false);
        $this->get($url.'&month=2026-11')->assertOk()->assertSee('<td>Attendance</td>', false)
            ->assertViewHas('historyExtras', fn ($rows) => $rows->first()->marks == 10);
    }

    public function test_subject_rename_keeps_saved_english_separate_from_live_history_scores(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-31 23:59:59', config('classrooms.timezone')));
        $teacher = $this->account('teacher');
        $room = SchoolClass::create(['name'=>'Grade 7', 'program'=>'Khmer', 'section'=>'A', 'capacity'=>30]);
        $student = $this->student(['school_class_id'=>$room->id]);
        $subject = Subject::create(['name'=>'English', 'code'=>'ENG', 'teacher_id'=>$teacher->id, 'school_class_id'=>$room->id]);
        $key = 'subject'.$subject->id;
        $url = "/school/examinations?class=$room->id&month=2026-12";
        $save = "/school/examinations/classes/$room->id/scores";
        $this->actingAs($teacher);
        $version = $this->getJson($url)->assertOk()->json('version');
        $payload = ['month'=>'2026-12', 'version'=>$version, 'scores'=>[$key=>[$student->id=>38]]];
        $this->post($save, $payload)->assertSessionHasNoErrors();
        $this->getJson($url.'&version='.$version)->assertJsonStructure(['rows']);
        $subject->update(['name'=>'History']);
        $html = $this->getJson($url.'&version='.$version)->assertOk()->json('sheet');
        $this->assertStringContainsString('class="sb-subject">History</span>', $html);
        $this->assertStringNotContainsString('<td>English</td>', $html);
        $this->get($url)->assertViewHas('marks', fn ($marks) => !isset($marks[$student->id][$key]));
        $this->from($url)->post($save, $payload)->assertSessionHasErrors('scores');
        $payload['version'] = $this->getJson($url)->json('version');
        $payload['scores'][$key][$student->id] = 41;
        $this->post($save, $payload)->assertSessionHasNoErrors();
        $this->get($url)->assertViewHas('marks', fn ($marks) => $marks[$student->id][$key] == 41)
            ->assertViewHas('history', fn ($history) => $history->isEmpty());
        $this->assertEquals(38, Grade::oldest('id')->first()->marks);
        $this->assertSame('History', Grade::latest('id')->first()->academic_context['subject']);
        $this->travel(1)->second();
        $rollover = $this->getJson($url.'&follow_month=1')->assertOk()->assertJsonPath('rollover', true);
        $this->assertStringContainsString('data-month="2027-01"', $rollover->json('sheet'));
        $this->get("/school/examinations?class=$room->id")->assertOk()
            ->assertViewHas('historyMonth', '2026-12')
            ->assertViewHas('history', fn ($history) => $history->count() === 2)
            ->assertViewHas('marks', fn ($marks) => !isset($marks[$student->id][$key]));
        $history = $this->getJson($url.'&history=1')->assertOk()->json('history');
        $this->assertStringContainsString('<td>English</td>', $history);
        $this->assertStringContainsString('<td>History</td>', $history);
        $other = $this->account('teacher');
        $subject->update(['teacher_id'=>$other->id]);
        $this->getJson($url)->assertForbidden();
        $this->actingAs($other)->get($url)->assertOk()->assertViewHas('columns',
            fn ($cols) => $cols[$key]['teacher'] === $other->name && $cols[$key]['editable']);
    }

    public function test_live_score_sheet_shares_saved_marks_only_with_authorized_teachers(): void
    {
        $first = $this->account('teacher');
        $second = $this->account('teacher');
        $student = $this->student();
        $id = $student->school_class_id;
        Subject::create(['name'=>'Math', 'code'=>'MA', 'teacher_id'=>$first->id, 'school_class_id'=>$id]);
        $subject = Subject::create(['name'=>'Art', 'code'=>'AR', 'teacher_id'=>$second->id, 'school_class_id'=>$id]);
        $key = 'subject'.$subject->id;
        $url = "/school/examinations?class=$id&month=";
        $this->actingAs($first)->get($url.'2026-12')->assertOk()->assertSee('data-student="'.$student->id.'"', false);
        $this->actingAs($second)->post("/school/examinations/classes/$id/scores", [
            'month'=>'2026-12', 'scores'=>[$key=>[$student->id=>84.5]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $snapshot = $this->actingAs($first)->getJson($url.'2026-12')->assertOk();
        $this->assertEquals(84.5, $snapshot->json("rows.$student->id.$key"));
        $this->assertTrue($snapshot->headers->hasCacheControlDirective('no-store'));
        $this->getJson($url.'2026-11')->assertOk()->assertJsonPath("rows.$student->id.$key", null);
        $this->actingAs($this->account('teacher'))->getJson($url.'2026-12')->assertForbidden();
    }

    public function test_khmer_subject_teacher_sees_live_monthly_attendance(): void
    {
        $teacher = $this->account('teacher');
        $room = SchoolClass::create(['name'=>'Grade 7', 'program'=>'Khmer', 'section'=>'A', 'capacity'=>30]);
        $student = $this->student(['school_class_id'=>$room->id]);
        Subject::create(['name'=>'Math', 'code'=>'KM', 'teacher_id'=>$teacher->id, 'school_class_id'=>$room->id]);
        $url = "/school/examinations?class=$room->id&month=2026-12";
        $this->actingAs($teacher)->get($url)->assertOk()->assertSee('data-caption="Attendance"', false)
            ->assertViewHas('columns', fn ($cols) => $cols['attendance']['max'] == 10 && !$cols['attendance']['editable'])
            ->assertViewHas('limits', fn ($limits) => $limits['attendance'] === 10);
        Attendance::create(['student_id'=>$student->id, 'date'=>'2026-12-01', 'status'=>'late']);
        $this->getJson($url)->assertOk()->assertJsonPath("rows.$student->id.attendance", 9.25);
        $this->post("/school/examinations/classes/$room->id/scores", [
            'month'=>'2026-12', 'scores'=>['attendance'=>[$student->id=>8]],
        ])->assertForbidden();
    }

    public function test_monthly_attendance_rules_and_read_only_scores(): void
    {
        $admin = $this->account('administrator');
        $teacher = $this->account('teacher');
        $room = SchoolClass::create(['name'=>'Grade 1', 'section'=>'A', 'capacity'=>30,
            'program'=>'English', 'session'=>'Morning', 'teacher_id'=>$teacher->id]);
        $student = $this->student(['school_class_id'=>$room->id]);
        $id = $student->id;
        foreach (['01'=>'absent','02'=>'excused','03'=>'absent','04'=>'present'] as $day=>$status) {
            \App\Models\Attendance::create(['student_id'=>$id, 'date'=>"2026-12-$day", 'status'=>$status]);
        }
        \App\Models\ClassAttendance::create(['school_class_id'=>$room->id, 'student_id'=>$id,
            'date'=>'2026-12-03', 'status'=>'late']);
        $page = "/school/examinations?class=$room->id&month=";
        $save = "/school/examinations/classes/$room->id/scores";
        $settings = route('scores.attendance-rules');
        $rules = ['month'=>'2026-12', 'start'=>10, 'absent'=>2, 'excused'=>1, 'late'=>0.5];
        $this->actingAs($teacher)->put($settings, $rules)->assertForbidden();
        $this->get($page.'2026-12')->assertOk()->assertViewHas('attendance', fn ($a) => $a[$id] == 7.75);
        $this->get($page.'2027-01')->assertViewHas('attendance', fn ($a) => $a[$id] == 10);
        $this->actingAs($admin)->get('/school/examinations?setup=1')->assertSee('Save attendance rules');
        $this->putJson($settings, ['late'=>-1] + $rules)->assertUnprocessable();
        $this->put($settings, $rules)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($teacher)->get($page.'2026-12')->assertViewHas('attendance', fn ($a) => $a[$id] == 6.5);
        $this->post($save, ['month'=>'2026-12', 'scores'=>['hygiene'=>[$id=>9]]])->assertRedirect();
        $this->assertDatabaseCount('attendance_scores', 0);
        $this->post($save, ['month'=>'2026-12', 'scores'=>['attendance'=>[$id=>8]]])->assertForbidden();
        $this->actingAs($admin)->put($settings, ['absent'=>10] + $rules)->assertSessionHasNoErrors();
        $this->post($save, ['month'=>'2026-12', 'scores'=>['attendance'=>[$id=>null]]])->assertForbidden();
        $this->get($page.'2026-12')->assertViewHas('attendance', fn ($a) => $a[$id] == 0);
    }

    public function test_grade_filter_includes_all_sections_and_individual_sections(): void
    {
        $this->actingAs($this->account('administrator'));
        foreach (['B', 'A', 'E', 'D', 'C'] as $section) {
            $room = SchoolClass::create(['name'=>'Grade 7', 'section'=>$section, 'capacity'=>30, 'program'=>'Khmer', 'session'=>'Morning']);
            $subject = Subject::create(['name'=>'Math', 'code'=>'M7'.$section, 'school_class_id'=>$room->id]);
            $exam = Examination::create(['name'=>'Quiz', 'subject_id'=>$subject->id, 'date'=>'2026-12-01', 'total_marks'=>100]);
            $student = $this->student(['school_class_id'=>$room->id, 'name'=>'Student '.$section]);
            Grade::create(['student_id'=>$student->id, 'examination_id'=>$exam->id, 'marks'=>85]);
        }
        $this->get('/school/grades?grade=7')->assertOk()
            ->assertSeeInOrder(['Grade 7', 'All sections', '>A</option>', '>B</option>', '>C</option>', '>D</option>', '>E</option>'], false)
            ->assertViewHas('records', fn ($rows) => $rows->total() === 5);
        $this->get('/school/grades?grade=7&program=Khmer&session=Evening')->assertOk()
            ->assertViewHas('records', fn ($rows) => $rows->total() === 5);
        $this->get('/school/grades?grade=7&section=B&program=Khmer&session=Morning')->assertOk()
            ->assertViewHas('records', fn ($rows) => $rows->total() === 1 && $rows->first()->student->name === 'Student B');
    }

    public function test_teacher_results_only_show_current_homeroom_enrollments(): void
    {
        $teacher = $this->account('teacher');
        $group = \App\Models\ClassGroup::create([
            'name'=>'Grade 9', 'grade'=>9, 'program'=>'Khmer', 'section'=>'E',
            'status'=>'active', 'homeroom_teacher_id'=>$teacher->id,
        ]);
        $room = SchoolClass::create(['name'=>'Grade 9', 'program'=>'Khmer', 'section'=>'E',
            'capacity'=>30, 'class_group_id'=>$group->id]);
        $other = SchoolClass::create(['name'=>'Grade 8', 'program'=>'Khmer', 'section'=>'C', 'capacity'=>30]);
        Subject::create(['name'=>'Math', 'code'=>'M8C', 'teacher_id'=>$teacher->id, 'school_class_id'=>$other->id]);
        $inside = $this->student(['school_class_id'=>$room->id, 'name'=>'Roster Student']);
        $outside = $this->student(['school_class_id'=>$other->id, 'name'=>'Other Student']);
        $url = '/school/grades?month=2026-12';
        $this->actingAs($teacher)->get($url)->assertOk()->assertSee('December 2026')
            ->assertSee('Homeroom programs')->assertSee('selected>Khmer</option>', false)
            ->assertSee($inside->name)->assertSee('Pending')->assertDontSee($outside->name)
            ->assertDontSee('Homework Score')->assertDontSee('class="hw-score"', false);
        $this->get($url.'&search=Other')->assertOk()->assertSee('No matching students');
        $this->get($url.'&class='.$other->id)->assertForbidden();
        $this->get($url.'&records=1&class='.$other->id)->assertForbidden();
        $this->actingAs($this->account('administrator'))->get($url.'&class='.$other->id)
            ->assertOk()->assertViewIs('school.homeroom-results')->assertSee($outside->name)
            ->assertSee('Exam records')->assertDontSee($inside->name);
        $this->actingAs($teacher);
        $group->update(['status'=>'inactive']);
        $this->get($url)->assertOk()->assertSee('no active homeroom')->assertDontSee($inside->name);
    }

    public function test_grade_directory_filters_rank_and_sorts_by_percentage(): void
    {
        $this->actingAs($this->account('administrator'));
        $room = SchoolClass::create(['name'=>'Grade 4', 'section'=>'A', 'capacity'=>30, 'program'=>'English', 'session'=>'Morning']);
        $other = SchoolClass::create(['name'=>'Grade 5', 'section'=>'B', 'capacity'=>30, 'program'=>'Chinese', 'session'=>'Evening']);
        $subject = Subject::create(['name'=>'Math', 'code'=>'M4', 'school_class_id'=>$room->id]);
        $exam = Examination::create(['name'=>'Quiz', 'subject_id'=>$subject->id, 'date'=>'2026-12-01', 'total_marks'=>100]);
        foreach (['Sokha'=>90, 'Jakya'=>90, 'Dara'=>50] as $name=>$score) {
            $student = $this->student(['name'=>$name, 'school_class_id'=>$room->id]);
            Grade::create(['student_id'=>$student->id, 'examination_id'=>$exam->id, 'marks'=>$score]);
        }
        $small = Examination::create(['name'=>'Monthly score', 'subject_id'=>$subject->id, 'score_class_id'=>$other->id,
            'date'=>'2026-12-01', 'total_marks'=>10]);
        Grade::create(['student_id'=>$student->id, 'examination_id'=>$small->id, 'marks'=>10]);
        $url = '/school/grades';
        $this->get($url)->assertOk()->assertSee('Exam rank')->assertSee('Lowest first')
            ->assertSee('Total Students')->assertSee('Monthly results')->assertSee('data-grade-all', false)
            ->assertSee('data-grade-row', false)
            ->assertDontSee('Homework Score')->assertDontSee('class="hw-score"', false)
            ->assertViewHas('records', fn ($rows) => $rows->pluck('marks')->map(fn ($v) => (int)$v)->all() === [10,90,90,50]);
        $this->get($url.'?program=English&grade=4&session=Morning&rank=1,3&direction=asc')->assertOk()
            ->assertDontSee('Monthly total')->assertDontSee('Monthly rank')
            ->assertViewHas('records', fn ($rows) => $rows->pluck('exam_rank')->all() === [3,1,1]);
        $this->get($url.'?search=Dara&rank=3')->assertOk()->assertSee('No. 3')
            ->assertViewHas('records', fn ($rows) => $rows->total() === 1);
        $this->get($url.'?session=Evening')->assertViewHas('records', fn ($rows) => $rows->total() === 1);
        $this->getJson($url.'?rank=bad')->assertUnprocessable();
        $parent = $this->account('parent');
        $student->update(['parent_id'=>$parent->id]);
        $this->actingAs($parent)->get($url.'?rank=3')->assertOk()->assertSee('No. 3')
            ->assertViewHas('records', fn ($rows) => $rows->total() === 1);
        $this->get($url.'?search=Sokha')->assertOk()->assertViewHas('records', fn ($rows) => $rows->total() === 0);
    }

    public function test_admin_samples_fill_overdue_homework_but_keep_recorded_zeros(): void
    {
        $teacher = $this->account('teacher');
        $group = \App\Models\ClassGroup::create([
            'name'=>'Grade 2', 'grade'=>2, 'program'=>'English', 'section'=>'A',
            'status'=>'active', 'homeroom_teacher_id'=>$teacher->id,
        ]);
        $room = SchoolClass::create(['name'=>'Grade 2', 'section'=>'A', 'capacity'=>30,
            'program'=>'English', 'teacher_id'=>$teacher->id, 'class_group_id'=>$group->id]);
        $subject = Subject::create(['name'=>'Math', 'code'=>'M', 'school_class_id'=>$room->id]);
        [$missing, $graded, $manual] = collect(range(1, 3))->map(fn () => $this->student(['school_class_id'=>$room->id])->id)->all();
        $this->homework($subject, [$graded=>0], '2020-01-01');
        \Illuminate\Support\Facades\DB::table('english_activity_scores')->insert([
            'school_class_id'=>$room->id, 'student_id'=>$manual, 'month'=>'2020-01-01', 'activity'=>'homework', 'marks'=>0,
        ]);
        $this->actingAs($this->account('administrator'))->postJson(route('scores.samples', $room), [
            'sample'=>1, 'month'=>'2020-01', 'program'=>'English',
        ])->assertOk();
        $sheet = $this->actingAs($teacher)->get("/school/examinations?class=$room->id&month=2020-01")->assertOk();
        $marks = $sheet->viewData('marks');
        $score = $marks[$missing]['homework'];
        $this->assertContains((int) $score, range(1, 10));
        $sheet->assertSee("name=\"scores[homework][$missing]\" value=\"$score\"", false);
        $this->assertEquals(0, $marks[$graded]['homework']);
        $this->assertEquals(0, $marks[$manual]['homework']);
    }

    public function test_admin_sample_scores_fill_only_missing_monthly_marks(): void
    {
        $admin = $this->account('administrator');
        $teacher = $this->account('teacher');
        $room = SchoolClass::create(['name'=>'Grade 2', 'section'=>'A', 'capacity'=>30,
            'program'=>'English', 'teacher_id'=>$teacher->id]);
        $subject = Subject::create(['name'=>'Math', 'code'=>'M', 'school_class_id'=>$room->id]);
        $ids = collect(range(1, 8))->map(fn () => $this->student(['school_class_id'=>$room->id])->id);
        $quiz = Examination::create(['name'=>'Quiz', 'subject_id'=>$subject->id, 'date'=>'2026-12-02', 'total_marks'=>20]);
        $url = route('scores.samples', $room->id);
        $input = ['sample'=>1, 'month'=>'2026-12', 'program'=>'English'];
        $this->actingAs($teacher)->postJson($url, $input)->assertForbidden();
        $this->actingAs($admin)->get('/school/examinations')->assertOk()->assertSee('Auto Fill')->assertSee($url, false);
        $this->postJson($url, ['program'=>'Chinese'] + $input)->assertUnprocessable();
        $this->post(route('teacher.scores.store', $room->id), [
            'month'=>'2026-12', 'scores'=>['subject'.$subject->id=>[$ids[0]=>0], 'hygiene'=>[$ids[1]=>3]],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, $input)->assertOk()->assertJsonPath('filled', 38);
        $this->assertDatabaseMissing('grades', ['examination_id'=>$quiz->id]);
        $this->assertDatabaseCount('attendance_scores', 0);
        $this->assertDatabaseHas('english_activity_scores', ['student_id'=>$ids[1], 'activity'=>'hygiene', 'marks'=>3]);
        $homework = \Illuminate\Support\Facades\DB::table('english_activity_scores')->where('activity', 'homework')->pluck('marks', 'student_id');
        $this->assertCount(8, $homework);
        $this->assertTrue($homework->every(fn ($score) => $score >= 1 && $score <= 10 && (int) $score == $score));
        $this->assertEquals($homework->all(), app(\App\Services\MonthlyHomeworkScores::class)->calculate($room, $ids->all(), '2026-12'));
        $marks = \App\Models\Grade::whereIn('student_id', $ids)->pluck('marks', 'student_id');
        $this->assertEquals(0, $marks[$ids[0]]);
        $this->assertCount(8, $marks->unique());
        $this->assertTrue($marks->except($ids[0])->every(fn ($value) => $value >= 5 && $value <= 10));
        $this->postJson($url, ['program'=>'*'] + $input)->assertOk()->assertJsonPath('filled', 0);
    }

    public function test_admin_examinations_opens_all_classes_with_filters_and_records_link(): void
    {
        $admin = $this->account('administrator');
        foreach (['Khmer', 'English', 'Chinese', 'Japan'] as $i => $program) {
            SchoolClass::create(['name'=>'Grade '.($i+1), 'section'=>'A', 'capacity'=>30,
                'program'=>$program, 'session'=>$i ? 'Evening' : 'Morning']);
        }
        $page = $this->actingAs($admin)->get('/school/examinations')->assertOk()
            ->assertSee('All Classes')->assertSee('Exam Records')->assertSee('records=1')
            ->assertSee('data-filter="program"', false)->assertSee('data-filter="grade"', false)
            ->assertSee('data-filter="session"', false)->assertSee('Search classes');
        foreach (SchoolClass::all() as $room) {
            $page->assertSee('class='.$room->id.'"', false)->assertSee('data-program="'.$room->program.'"', false);
        }
        $this->get('/school/examinations?records=1')->assertOk()->assertSee('name="records"', false)->assertSee('Add record');
    }

    public function test_exam_directory_year_only_lists_permitted_classes_with_scores(): void
    {
        $teacher = $this->account('teacher');
        $student = $this->student();
        $room = $student->school_class_id;
        $subject = Subject::create(['name'=>'Math','code'=>'EX-DIR','teacher_id'=>$teacher->id,'school_class_id'=>$room]);
        $this->actingAs($teacher)->post("/school/examinations/classes/$room/scores", [
            'month'=>'2021-09', 'scores'=>['subject'.$subject->id=>[$student->id=>90]],
        ])->assertSessionHasNoErrors();
        $this->get('/school/examinations?year=2021')->assertOk()
            ->assertSee('class='.$room.'&amp;month=2021-09',false)->assertSee('2021 – 2022');
        $this->actingAs($this->account('teacher'))->get('/school/examinations?year=2021')->assertNotFound();
    }

    public function test_chinese_and_japanese_monthly_activity_columns(): void
    {
        foreach (['Chinese', 'Japan'] as $program) {
            $teacher = $this->account('teacher');
            $room = SchoolClass::create([
                'name'=>$program, 'section'=>'A', 'capacity'=>30, 'program'=>$program, 'teacher_id'=>$teacher->id,
            ]);
            $student = $this->student(['school_class_id'=>$room->id]);
            $subject = Subject::create(['name'=>'Writing', 'code'=>$program, 'school_class_id'=>$room->id]);
            $this->homework($subject, [$student->id=>8]);
            $values = ['subject'.$subject->id=>10, 'spelling_class'=>7,
                'spelling_home'=>6, 'hygiene'=>9];
            $url = "/school/examinations/classes/$room->id/scores";
            $this->actingAs($teacher)->postJson($url, [
                'month'=>'2026-12', 'scores'=>['attendance'=>[$student->id=>11]],
            ])->assertForbidden();
            $this->post($url, ['month'=>'2026-12', 'scores'=>array_map(fn ($v) => [$student->id=>$v], $values)])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->get("/school/examinations?class=$room->id&month=2026-12")->assertOk()
                ->assertSeeInOrder(['Spelling Bee (In Class)', 'Spelling Bee (At Home)', 'Hygiene', 'Homework', 'Attendance'])
                ->assertViewHas('columns', fn ($cols) => array_column($cols, 'max') === array_fill(0, 6, 10))
                ->assertViewHas('results', fn ($results) => $results[$student->id]['rank'] == 1)
                ->assertSee('class="sb-grade">B</td>', false)
                ->assertViewHas('results', fn ($results) => $results[$student->id]['average'] === '83.33' && $results[$student->id]['maximum'] === 60)
                ->assertDontSee('name="scores[attendance]', false)
                ->assertViewHas('attendance', fn ($marks) => $marks[$student->id] == 10);
        }
    }

    public function test_dual_program_teacher_scores_english_group_session_and_attendance(): void
    {
        $teacher = $this->account('teacher');
        $teacher->update(['program'=>'Khmer', 'teacher_session_programs'=>['evening_1'=>['program'=>'English']]]);
        $khmer = SchoolClass::create(['name'=>'Grade 7', 'section'=>'A', 'program'=>'Khmer', 'capacity'=>30]);
        Subject::create(['name'=>'Math', 'code'=>'KM1', 'teacher_id'=>$teacher->id, 'school_class_id'=>$khmer->id]);
        $group = \App\Models\ClassGroup::create([
            'name'=>'Grade 1', 'grade'=>1, 'program'=>'English', 'teacher_id'=>$teacher->id, 'status'=>'active',
        ]);
        $attributes = ['name'=>'Grade 1', 'section'=>'A', 'program'=>'English', 'class_group_id'=>$group->id, 'capacity'=>30];
        $otherTeacher = $this->account('teacher');
        $room = SchoolClass::create($attributes + ['session'=>'Evening', 'teacher_id'=>$otherTeacher->id]);
        $morning = SchoolClass::create($attributes + ['session'=>'Morning']);
        $first = $this->student(['school_class_id'=>$room->id]);
        $second = $this->student(['school_class_id'=>$room->id]);
        $scores = [
            'spelling_class'=>[$first->id=>9, $second->id=>7],
            'spelling_home'=>[$first->id=>7, $second->id=>8],
            'hygiene'=>[$first->id=>9, $second->id=>0],
        ];
        foreach (['Reading', 'Writing'] as $name) {
            $subject = Subject::create(['name'=>$name, 'code'=>$name, 'school_class_id'=>$room->id]);
            $scores['subject'.$subject->id] = [$first->id=>8, $second->id=>9];
        }
        $this->actingAs($teacher)->get('/school/examinations')->assertOk()
            ->assertSee('data-program="English"', false)->assertSee('data-program="Khmer"', false);
        $this->get("/school/examinations?class=$morning->id")->assertForbidden();
        $this->homework($subject, [$first->id=>10, $second->id=>0]);
        foreach (['subject'.$subject->id, 'spelling_class', 'spelling_home', 'hygiene'] as $key) {
            $this->postJson("/school/examinations/classes/$room->id/scores", [
                'month'=>'2026-12', 'scores'=>[$key=>[$first->id=>10.01]],
            ])->assertUnprocessable();
        }
        $this->post("/school/examinations/classes/$room->id/scores", ['month'=>'2026-12','scores'=>$scores])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('grades', 4);
        $this->assertDatabaseCount('english_activity_scores', 6);
        $this->get("/school/examinations?class=$room->id&month=2026-12")->assertOk()
            ->assertSee('Homework')->assertSee('Spelling Bee (In Class)')->assertSee('Spelling Bee (At Home)')
            ->assertSee('Hygiene')->assertDontSee('class="sb-teachers"', false)
            ->assertViewHas('results', fn ($results) => $results[$first->id]['average'] === '87.14')
            ->assertSee('data-caption="Attendance"', false)
            ->assertViewHas('attendance', fn ($marks) => $marks[$first->id] == 10 && $marks[$second->id] == 10);
        $this->get("/school/examinations?class=$room->id&month=2027-01")->assertOk()
            ->assertViewHas('marks', fn ($marks) => $marks === [])
            ->assertViewHas('results', fn ($results) => $results->every(fn ($result) =>
                $result['total'] === null && $result['average'] === null && $result['rank'] === null && $result['grade'] === null))
            ->assertViewHas('attendance', fn ($marks) => $marks[$second->id] == 10);
        $this->actingAs($otherTeacher)->get("/school/examinations?class=$room->id")->assertForbidden();
        $this->post("/school/examinations/classes/$room->id/scores", ['month'=>'2026-12','scores'=>$scores])->assertForbidden();
    }

    public function test_teacher_score_sheet_limits_columns_and_roster(): void
    {
        $teacher = $this->account('teacher');
        $student = $this->student();
        $other = $this->student();
        $class = $student->school_class_id;
        $math = Subject::create(['name'=>'Math', 'code'=>'M1', 'teacher_id'=>$teacher->id, 'school_class_id'=>$class]);
        $art = Subject::create(['name'=>'Art', 'code'=>'A1', 'school_class_id'=>$class]);
        $url = "/school/examinations/classes/$class/scores";
        $this->actingAs($teacher)->get('/school/examinations')->assertOk()->assertSee('My Classes')
            ->assertSee('Exam Setup')->assertSee('Score Summary')
            ->assertDontSee('class='.$other->school_class_id.'"', false);
        $this->get("/school/examinations?class=$class")->assertOk()
            ->assertSeeInOrder(['<span class="sb-subject">Math</span>', '<span class="sb-subject">Art</span>'], false)
            ->assertSeeInOrder(['class="sb-teachers"', 'data-col="subject'.$math->id.'">'.e($teacher->name).'</th>', 'data-col="subject'.$art->id.'">Unassigned</th>', 'class="sb-subject">Math'], false)
            ->assertSee('data-caption="Math" data-teacher="'.e($teacher->name).'"', false);
        $payload = ['month'=>'2026-12', 'scores'=>['subject'.$math->id=>[$student->id=>82.5]]];
        foreach (['attendance', 'subject'.$art->id] as $key) {
            $bad = $payload;
            $bad['scores'][$key] = [$student->id=>80];
            $this->post($url, $bad)->assertForbidden();
            $this->assertDatabaseCount('grades', 0);
        }
        $bad = $payload;
        $bad['scores']['subject'.$math->id][$other->id] = 90;
        $this->post($url, $bad)->assertForbidden();
        $this->post($url, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('grades', ['student_id'=>$student->id, 'marks'=>82.5]);
        $exam = Examination::create(['name'=>'Quiz', 'subject_id'=>$math->id, 'date'=>'2026-12-31', 'total_marks'=>20]);
        $payload['scores']['exam'.$exam->id] = [$student->id=>21];
        $this->post($url, $payload)->assertSessionHasErrors('score');
        $payload['scores']['exam'.$exam->id] = [$student->id=>0];
        $group = \App\Models\ClassGroup::create([
            'name'=>'Grade 8', 'program'=>'Khmer', 'grade'=>8, 'section'=>'A',
            'status'=>'active', 'homeroom_teacher_id'=>$teacher->id,
        ]);
        SchoolClass::findOrFail($class)->update(['class_group_id'=>$group->id]);
        $payload['scores']['attendance'] = [$student->id=>9.5];
        $this->post($url, $payload)->assertForbidden();
        unset($payload['scores']['attendance']);
        $this->post($url, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('attendance_scores', 0);
        $this->assertDatabaseHas('grades', ['examination_id'=>$exam->id, 'marks'=>0]);
        $this->get("/school/examinations?class=$class&month=2027-01")->assertOk()
            ->assertDontSee('data-col="exam'.$exam->id.'"', false)
            ->assertViewHas('marks', fn ($marks) => $marks === []);
        $this->getJson("/school/examinations?class=$class&month=2027-01")
            ->assertOk()->assertJsonPath("rows.$student->id.attendance", 10);
        $this->get("/school/examinations?class=$class&month=2026-12")->assertOk()->assertDontSee('name="scores[attendance]', false);
        $payload['scores']['subject'.$art->id] = [$student->id=>80];
        $this->post($url, $payload)->assertForbidden();
    }

    public function test_teacher_can_manage_only_assigned_attendance_and_subject_grades(): void
    {
        $teacher = $this->account('teacher');
        $otherTeacher = $this->account('teacher');
        $own = $this->student();
        $own->schoolClass->update(['teacher_id' => $teacher->id]);
        $other = $this->student();
        $subject = Subject::create(['name' => 'Math', 'code' => 'M1', 'school_class_id' => $own->school_class_id, 'teacher_id' => $teacher->id]);
        $exam = Examination::create(['name' => 'Midterm', 'subject_id' => $subject->id, 'date' => today(), 'total_marks' => 100]);
        $this->actingAs($teacher)->post('/school/attendance', ['student_id' => $own->id, 'date' => today()->toDateString(), 'status' => 'present'])->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/school/attendance', ['student_id' => $other->id, 'date' => today()->toDateString(), 'status' => 'present'])->assertSessionHasErrors('student_id');
        $this->post('/school/grades', ['student_id' => $own->id, 'examination_id' => $exam->id, 'marks' => 101])->assertSessionHasErrors('marks');
        $this->post('/school/grades', ['student_id' => $own->id, 'examination_id' => $exam->id, 'marks' => 88])->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/school/grades', ['student_id' => $other->id, 'examination_id' => $exam->id, 'marks' => 88])->assertSessionHasErrors('student_id');
        $attendance = Attendance::first();
        $this->actingAs($otherTeacher)->put('/school/attendance/'.$attendance->id, [])->assertNotFound();
        $this->actingAs($teacher)->post('/school/users', [])->assertForbidden();
    }

    public function test_fee_overpayment_and_duplicate_attendance_are_rejected(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 2));
        $this->actingAs($this->account('administrator'));
        $student = $this->student();
        $fee = Fee::create(['student_id' => $student->id, 'description' => 'Tuition', 'amount' => '100.00', 'paid' => '0.00', 'due_date' => today()]);
        $this->post(route('finance.pay', $fee), ['amount' => '101.00', 'request_key' => (string) \Illuminate\Support\Str::uuid(), 'paid_on' => today()->toDateString(), 'method' => 'cash'])->assertSessionHasErrors('finance');
        $data = ['student_id' => $student->id, 'date' => today()->toDateString(), 'status' => 'present'];
        $this->post('/school/attendance', $data)->assertSessionHasNoErrors();
        $this->post('/school/attendance', $data)->assertSessionHasErrors('date');
    }

    public function test_user_accounts_show_real_totals_and_support_status_sort_and_page_size(): void
    {
        $admin = $this->account('administrator');
        $teacher = User::factory()->create(['role' => 'teacher', 'name' => 'Zuri Teacher', 'status' => 'inactive']);
        User::factory()->count(50)->create(['role' => 'student', 'status' => 'active']);
        $url = route('modules.index', 'users');

        $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee(['User Accounts', 'Total Accounts', 'Rows per page', 'Change password'])
            ->assertViewHas('records', fn ($records) => $records->count() === 50 && $records->total() === 52)
            ->assertViewHas('accountSummary', fn ($summary) => $summary['student'] === 50 && $summary['staff'] === 1);
        $this->get($url.'?status=inactive&order=name:asc&per_page=100', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('Zuri Teacher')
            ->assertViewHas('records', fn ($records) => $records->perPage() === 100 && $records->modelKeys() === [$teacher->id]);
        $this->get($url.'?per_page=5')->assertOk()
            ->assertViewHas('records', fn ($records) => $records->count() === 50);
        $this->get($url.'?search='.$teacher->id)->assertOk()->assertSee('Zuri Teacher');
        $this->actingAs($teacher)->get($url)->assertForbidden();
    }

    public function test_user_accounts_can_filter_for_assigned_homeroom_teachers(): void
    {
        $admin = $this->account('administrator');
        $homeroom = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer']);
        $subjectTeacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer']);
        $englishHomeroom = User::factory()->create(['role' => 'teacher', 'program' => 'English']);
        $url = route('modules.index', 'users');

        foreach ([1, 2] as $grade) {
            \App\Models\ClassGroup::create([
                'name' => 'Grade '.$grade,
                'program' => 'Khmer',
                'grade' => $grade,
                'status' => 'active',
                'teacher_id' => $subjectTeacher->id,
                'homeroom_teacher_id' => $homeroom->id,
            ]);
        }
        \App\Models\ClassGroup::create([
            'name' => 'English Grade 1',
            'program' => 'English',
            'grade' => 1,
            'status' => 'active',
            'homeroom_teacher_id' => $englishHomeroom->id,
        ]);

        $this->actingAs($admin)->get($url.'?homeroom=1')->assertOk()
            ->assertSee('data-account-homeroom-filter  hidden', false)
            ->assertViewHas('records', fn ($records) => $records->total() === 4);
        $this->get($url.'?filter=teacher')->assertOk()
            ->assertDontSee('data-account-homeroom-filter  hidden', false)
            ->assertViewHas('records', fn ($records) => $records->total() === 3);
        $this->get($url.'?filter=teacher&homeroom=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertSeeInOrder([$homeroom->name, 'Khmer Grade 1', 'Khmer Grade 2'])
            ->assertViewHas('records', fn ($records) => $records->modelKeys() === [$homeroom->id]);
    }

    public function test_user_roles_can_be_assigned_only_by_admin_and_self_lockout_is_blocked(): void
    {
        $admin = $this->account('administrator');
        $this->actingAs($admin);
        $this->post('/school/users', ['name' => 'Parent Account', 'email' => 'parent@example.com', 'password' => 'SecurePass123', 'role' => 'parent'])->assertSessionHasNoErrors();
        $this->assertSame('parent', User::where('email', 'parent@example.com')->first()->role);
        $this->put('/school/users/'.$admin->id, ['name' => $admin->name, 'email' => $admin->email, 'role' => 'student'])->assertSessionHasErrors('role');
        $this->delete('/school/users/'.$admin->id)->assertSessionHasErrors('record');
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role' => 'administrator']);
    }

    public function test_administrator_crud_for_all_school_modules(): void
    {
        $this->actingAs($this->account('administrator'));
        $student = $this->student();
        $teacher = $this->account('teacher');
        $subject = Subject::create(['name' => 'Mathematics', 'code' => 'TEST-MATH', 'school_class_id' => $student->school_class_id, 'teacher_id' => $teacher->id]);
        app(\App\Services\TeacherManagementService::class)->saveProfile($teacher, ['Mathematics'], null, [['weekday' => 'Monday', 'start_time' => '07:00', 'end_time' => '11:00', 'unavailable' => false]]);
        $exam = Examination::create(['name' => 'Test exam', 'subject_id' => $subject->id, 'date' => today(), 'total_marks' => 100]);
        $cases = [
            'parents' => ['name' => 'New Guardian', 'email' => 'newguardian@example.com', 'password' => 'SecurePass123'],
            'teachers' => ['name' => 'New Teacher', 'email' => 'newteacher@example.com', 'password' => 'SecurePass123'],
            'classes' => ['name' => 'New Class', 'section' => 'B', 'capacity' => 35, 'room' => 'Room 2', 'teacher_id' => $teacher->id],
            'subjects' => ['name' => 'New Subject', 'code' => 'NEW-SUB', 'school_class_id' => $student->school_class_id, 'teacher_id' => null],
            'attendance' => ['student_id' => $student->id, 'date' => today()->toDateString(), 'status' => 'present'],
            'examinations' => ['name' => 'New Exam', 'subject_id' => $subject->id, 'date' => today()->toDateString(), 'total_marks' => 100],
            'grades' => ['student_id' => $student->id, 'examination_id' => $exam->id, 'marks' => 95],
            'fees' => ['student_id' => $student->id, 'description' => 'Term fee', 'amount' => 200, 'paid' => 50, 'paid_at' => today()->toDateString(), 'due_date' => today()->addDays(7)->toDateString()],
            'assignments' => ['subject_id' => $subject->id, 'title' => 'Practice', 'description' => 'Complete the exercises.', 'due_date' => today()->addDays(7)->toDateString()],
            'schedules' => ['subject_id' => $subject->id, 'day' => 'Monday', 'starts_at' => '08:00', 'ends_at' => '09:00', 'room' => 'Room 1'],
            'announcements' => ['title' => 'Welcome', 'body' => 'Welcome to school.', 'audience' => 'all', 'published_at' => today()->toDateString()],
            'users' => ['name' => 'New Parent', 'email' => 'newparent@example.com', 'password' => 'SecurePass123', 'role' => 'parent'],
        ];
        foreach ($cases as $module => $data) {
            if ($module === 'fees') {
                // Finance records now use immutable invoices and audited ledger operations.
                $this->post('/school/fees', $data)->assertSessionHasErrors('finance');
                $this->assertDatabaseMissing('fees', ['description' => 'Term fee']);
                continue;
            }
            $model = SchoolModules::get($module)['model'];
            $this->post('/school/'.$module, $data)->assertSessionHasNoErrors()->assertRedirect('/school/'.$module);
            $record = $model::latest('id')->firstOrFail();
            $this->get('/school/'.$module.'/'.$record->id.'/edit')->assertOk();
            $updated = match ($module) {
                'attendance' => ['status' => 'late'], 'grades' => ['marks' => 90], 'fees' => ['paid' => 100],
                'assignments', 'announcements' => ['title' => 'Updated title'], 'schedules' => ['room' => 'Room 9'],
                default => ['name' => 'Updated name'],
            };
            $this->put('/school/'.$module.'/'.$record->id, array_merge($data, $updated))->assertSessionHasNoErrors()->assertRedirect('/school/'.$module);
            $this->assertDatabaseHas($record->getTable(), ['id' => $record->id] + $updated);
            $this->delete('/school/'.$module.'/'.$record->id)->assertSessionHasNoErrors()->assertRedirect();
            $this->assertDatabaseMissing($record->getTable(), ['id' => $record->id]);
        }
    }

    public function test_published_result_constraints_survive_examination_edits(): void
    {
        $this->actingAs($this->account('administrator'));
        $student = $this->student();
        $subject = Subject::create(['name' => 'Math', 'code' => 'MATH-1', 'school_class_id' => $student->school_class_id]);
        $exam = Examination::create(['name' => 'Assessment', 'subject_id' => $subject->id, 'date' => today(), 'total_marks' => 100]);
        Grade::create(['student_id' => $student->id, 'examination_id' => $exam->id, 'marks' => 95]);
        $this->put('/school/examinations/'.$exam->id, ['name' => 'Assessment', 'subject_id' => $subject->id, 'date' => today()->toDateString(), 'total_marks' => 90])->assertSessionHasErrors('total_marks');
    }

    public function test_monthly_standings_use_percentage_cutoffs_and_share_tied_ranks(): void
    {
        $percentages = [95, 100, 95, 94.99, 90, 85, 80, 75, 70, 60, 50, 49.99, 0];
        $results = collect($percentages)->map(fn ($p) => ['total'=>$p * 6.5, 'average'=>$p]);
        $results->push(['total'=>null, 'average'=>null]);
        $standings = \App\Services\MonthlyStandings::calculate($results);
        $this->assertSame(['A+', 'A+', 'A+', 'A', 'A', 'B+', 'B', 'C+', 'C', 'D', 'E', 'F', 'F', null],
            $standings->pluck('grade')->all());
        $this->assertSame([2, 1, 2, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, null], $standings->pluck('rank')->all());
        $partial = \App\Services\MonthlyStandings::calculate(collect([['total'=>120, 'average'=>null]]));
        $this->assertNull($partial[0]['rank']);
        $this->assertNull($partial[0]['grade']);
    }
}
