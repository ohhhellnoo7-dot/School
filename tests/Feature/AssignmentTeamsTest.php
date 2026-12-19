<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssignmentTeamsTest extends TestCase
{
    use RefreshDatabase;

    private function cohort($section, $program = 'Khmer', $teacher = null)
    {
        return SchoolClass::create(['name' => 'Grade 7', 'section' => $section, 'program' => $program,
            'session' => 'Morning', 'teacher_id' => $teacher?->id]);
    }

    private function pupil($class)
    {
        $account = User::factory()->create(['role' => 'student']);
        Student::factory()->create(['school_class_id' => $class->id, 'user_id' => $account->id]);
        return $account;
    }

    public function test_individual_grade_uses_the_due_month_subject_limit_and_updates_existing_marks(): void
    {
        $teacher = User::factory()->create(['role'=>'teacher']);
        $class = $this->cohort('A');
        $subject = Subject::create(['school_class_id'=>$class->id, 'teacher_id'=>$teacher->id, 'name'=>'Mathematics', 'code'=>'MATH']);
        $work = Assignment::create(['subject_id'=>$subject->id, 'author_id'=>$teacher->id, 'title'=>'Algebra',
            'description'=>'Solve', 'due_date'=>today()->addMonthNoOverflow()->startOfMonth()]);
        $student = $this->pupil($class);
        $id = $student->student->id;
        $month = $work->due_date->format('Y-m');
        $key = 'subject'.$subject->id;
        $this->actingAs($student)->postJson(route('assignments.submit', $work), [
            'file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('answers.txt', 'answers'),
        ])->assertOk();
        $file = $work->submissions()->sole();
        $this->actingAs($teacher)->post(route('teacher.scores.store', $class), [
            'month'=>$month, 'scores'=>[$key=>[$id=>55]],
        ])->assertSessionHasNoErrors();
        $url = route('assignments.score', [$work, $file]);
        $this->getJson(route('assignments.live', ['ids'=>[$work->id]]))->assertSee('data-max=\\"100\\"', false);
        $this->patchJson($url, ['revision'=>$file->revision, 'score'=>100.01])->assertJsonValidationErrors('score');
        $this->assertNull($file->fresh()->score);
        $this->assertEquals(55, \App\Models\Grade::sole()->marks);
        $this->patchJson($url, ['revision'=>$file->revision, 'score'=>100])->assertOk();
        $this->assertEquals(100, \App\Models\Grade::sole()->marks);
        $this->getJson("/school/examinations?class=$class->id&month=$month")->assertJsonPath("rows.$id.$key", 100);
        $this->actingAs($student)->get(route('assignments.inbox'))->assertSee('Score 100 / 100');
    }

    public function test_team_grade_is_shared_without_sharing_files_or_grading_other_teams(): void
    {
        $teacher = User::factory()->create(['role'=>'teacher']);
        $class = $this->cohort('A');
        $subject = Subject::create(['school_class_id'=>$class->id, 'teacher_id'=>$teacher->id, 'name'=>'Science', 'code'=>'SCI']);
        $work = Assignment::create(['subject_id'=>$subject->id, 'author_id'=>$teacher->id, 'title'=>'Project',
            'description'=>'Research', 'due_date'=>today()->addDay(), 'team_size'=>3]);
        $students = collect([0, 1, 1, 0])->map(function ($team) use ($work, $class) {
            $student = $this->pupil($class);
            $this->actingAs($student)->post(route('assignments.join', $work), ['team'=>$team])->assertSessionHasNoErrors();
            return $student;
        });
        foreach ($students->take(2) as $student) {
            $this->actingAs($student)->postJson(route('assignments.submit', $work), [
                'file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('private.txt', 'test'),
            ])->assertOk();
        }
        [$first, $second] = $work->submissions()->orderBy('id')->get();
        $pending = route('assignments.pending');
        $this->getJson($pending)->assertForbidden();
        $this->actingAs(User::factory()->create(['role'=>'teacher']))->getJson($pending)->assertExactJson(['pending'=>0]);
        $this->actingAs($teacher)->getJson($pending)->assertExactJson(['pending'=>2]);
        $this->get('/school/assignments')->assertOk()->assertSee('data-pending-reviews', false)
            ->assertSee('2 submissions awaiting grading');
        $url = route('assignments.score', [$work->id, $first->id]);
        $revision = $this->actingAs($teacher)->patchJson($url, ['revision'=>$first->revision, 'score'=>8])
            ->assertOk()->json('revision');
        $this->assertEquals(8, $second->fresh()->score);
        $this->getJson($pending)->assertExactJson(['pending'=>0]);
        $this->patchJson(route('assignments.score', [$work->id, $second->id]),
            ['revision'=>$second->revision, 'score'=>2])->assertStatus(409);
        $this->actingAs($students[2])->get(route('assignments.inbox'))->assertOk()
            ->assertSee('Team score 8 / 100')->assertDontSee('private.txt');
        $page = "/school/examinations?class=$class->id&month=".$work->due_date->format('Y-m');
        $sheet = $this->actingAs($teacher)->getJson($page)->assertOk();
        foreach ($students->take(3) as $member) {
            $sheet->assertJsonPath("rows.{$member->student->id}.subject$subject->id", 8);
        }
        $sheet->assertJsonPath("rows.{$students[3]->student->id}.subject$subject->id", null);
        $this->actingAs($teacher)->patchJson($url, ['revision'=>$revision, 'score'=>0])->assertOk();
        $ids = $students->map(fn ($user) => $user->student->id)->all();
        $marks = app(\App\Services\MonthlyHomeworkScores::class)->calculate($class, $ids, $work->due_date->format('Y-m'));
        $this->assertEquals(array_fill_keys(array_slice($ids, 0, 3), 0), $marks);
        $report = app(\App\Services\MonthlyHomeworkScores::class)->report($class, $ids, $work->due_date->format('Y-m'));
        foreach (array_slice($ids, 0, 3) as $id) {
            $this->assertSame(1, $report['students'][$id]['graded']);
            $this->assertSame(1, $report['students'][$id]['eligible']);
        }
        $this->assertSame(2, $work->submissions()->count());
    }

    public function test_live_status_tracks_publication_reads_and_edits_for_enrolled_students_only(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A');
        $student = $this->pupil($class);
        $other = $this->pupil($this->cohort('B'));
        $subject = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'name' => 'English', 'code' => 'ENG']);
        $url = route('assignments.status');
        $initial = $this->actingAs($student)->getJson($url.'?version=initial')->assertOk()
            ->assertJson(['unread' => 0, 'upcoming' => 0])->json('version');
        $data = ['subject_id' => $subject->id, 'title' => 'Writing practice', 'description' => 'Write a letter',
            'due_date' => today()->addDay()->toDateString()];
        $this->actingAs($teacher)->getJson($url)->assertForbidden();
        $this->post('/school/assignments', $data)->assertSessionHasNoErrors();
        $work = Assignment::firstOrFail();
        $this->actingAs($other)->getJson($url.'?version='.$initial)->assertJson(['unread' => 0, 'upcoming' => 0])->assertJsonMissingPath('html');
        $this->actingAs($student)->getJson($url)->assertExactJson(['unread' => 1, 'upcoming' => 1]);
        $version = $this->getJson($url.'?version='.$initial)->assertOk()->assertSee('Writing practice')->json('version');
        $this->getJson($url.'?version='.$version)->assertJsonMissingPath('html');
        $this->postJson(route('assignments.read'), ['ids' => [$work->id]])->assertNoContent();
        $this->getJson($url)->assertExactJson(['unread' => 0, 'upcoming' => 1]);
        $this->actingAs($teacher)->put('/school/assignments/'.$work->id, ['description' => 'Write two letters'] + $data)->assertSessionHasNoErrors();
        $this->actingAs($student)->getJson($url.'?version='.$initial)->assertJson(['unread' => 1])->assertSee('Write two letters');
    }

    public function test_teacher_and_student_assignment_workflow(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $a = $this->cohort('A');
        $b = $this->cohort('B');
        $english = Subject::create(['school_class_id' => $a->id, 'teacher_id' => $teacher->id, 'name' => 'English', 'code' => 'ENG7']);
        Subject::create(['school_class_id' => $b->id, 'teacher_id' => $teacher->id, 'name' => 'Mathematics', 'code' => 'MAT7']);
        Subject::create(['school_class_id' => $a->id, 'teacher_id' => $teacher->id, 'name' => 'Mathematics', 'code' => 'MAT7A']);
        $foreign = Subject::create(['school_class_id' => $a->id, 'name' => 'Other lesson', 'code' => 'OTHER']);
        $url = '/school/assignments';
        $page = $this->actingAs($teacher)->get($url)->assertOk()->assertSee('Create assignment')
            ->assertSeeInOrder(['aw-subject', 'Mathematics', 'aw-class'])->assertDontSee('Other lesson');
        $this->assertSame(1, substr_count($page->getContent(), 'value="Mathematics"'));
        $this->assertSame(2, substr_count($page->getContent(), 'data-subject="Mathematics"'));
        $payload = ['subject_id' => $english->id, 'mode' => 'team', 'team_size' => 2, 'title' => 'Poetry',
            'description' => 'Write two verses', 'due_date' => today()->addDay()->toDateString(), 'due_time' => '15:00'];
        $this->post($url, ['subject_id' => $foreign->id] + $payload)->assertSessionHasErrors('subject_id');
        $this->post($url, ['team_size' => 1] + $payload)->assertSessionHasErrors('team_size');
        $this->post($url, $payload)->assertSessionHasNoErrors()->assertRedirect($url);
        $work = Assignment::firstOrFail();
        $this->get("$url/$work->id/edit")->assertOk()->assertSee('Edit assignment');
        $one = $this->pupil($a);
        $two = $this->pupil($a);
        $three = $this->pupil($a);
        $other = $this->pupil($b);
        $join = route('assignments.join', $work->id);
        $inbox = route('assignments.inbox');
        $this->actingAs($other)->get($url)->assertRedirect($inbox);
        $this->get($inbox)->assertOk()->assertDontSee('Write two verses')->assertDontSee('data-assignment-count');
        $this->post($join, ['team' => 0])->assertNotFound();
        $this->actingAs($one)->get('/dashboard')->assertOk()->assertSee('data-assignment-count');
        $this->get($inbox)->assertOk()->assertSee($teacher->name)->assertSee('1 unread')->assertSee('Write two verses')->assertSee('data-assignment-count');
        $this->postJson(route('assignments.read'), ['ids' => [$work->id]])->assertNoContent();
        $this->get($inbox)->assertDontSee('1 unread')->assertDontSee('data-assignment-count');
        $this->post($join, ['team' => 0])->assertSessionHasNoErrors();
        $this->post($join, ['team' => 0])->assertSessionHasErrors('team');
        $this->actingAs($two)->post($join, ['team' => 1])->assertSessionHasNoErrors();
        $one->student->update(['photo' => 'students/team-member.png']);
        $this->actingAs($three)->get($inbox)->assertSee('Full')->assertSee('2/2')
            ->assertSee(route('classmates.photo', $one->student))->assertSee($one->student->name)->assertSee('data-avatar');
        $this->post($join, ['team' => 1])->assertSessionHasErrors('team');
        $this->actingAs($teacher)->get($url)->assertOk()->assertSee('2/2')
            ->assertSee(route('students.photo', $one->student))->assertSee($two->student->name);
        $this->put("$url/$work->id", ['team_size' => 3] + $payload)->assertSessionHasErrors('team_size');
        $this->put("$url/$work->id", ['description' => 'Write three verses'] + $payload)->assertSessionHasNoErrors();
        $this->actingAs($one)->get($inbox)->assertSee('Write three verses')->assertSee('1 unread')->assertSee('Your team');
        $this->travelTo($work->deadline()->subMinute());
        $this->assertTrue(Assignment::byDeadline()->whereKey($work->id)->exists());
        $this->travelTo($work->deadline()->addMinute());
        $this->assertTrue(Assignment::byDeadline(true)->whereKey($work->id)->exists());
        $this->assertFalse(Assignment::byDeadline()->whereKey($work->id)->exists());
        $this->actingAs($three)->post($join, ['team' => 0])->assertSessionHasErrors('team');
    }

    public function test_all_classes_only_publishes_to_the_teachers_matching_subjects(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $other = User::factory()->create(['role' => 'teacher']);
        foreach (['A', 'B', 'C'] as $section) {
            $class = $this->cohort($section);
            $math = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $section === 'C' ? $other->id : $teacher->id,
                'name' => 'Math', 'code' => 'M'.$section]);
            if ($section !== 'C') {
                $expected[] = $math->id;
            }
        }
        Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'name' => 'Reading', 'code' => 'READ']);
        $this->actingAs($teacher)->get('/school/assignments')->assertSee('All classes');
        $data = ['subject_id' => 'all', 'subject_name' => 'Math', 'mode' => 'team', 'team_size' => 3,
            'title' => 'Fractions', 'description' => 'Solve together', 'due_date' => today()->addDay()->toDateString()];
        $this->post('/school/assignments', ['subject_name' => 'Science'] + $data)->assertSessionHasErrors('subject_name');
        $this->post('/school/assignments', $data)->assertSessionHasNoErrors();
        $this->assertSame($expected, Assignment::orderBy('id')->pluck('subject_id')->all());
        $this->assertSame(2, Assignment::where('team_size', 3)->count());
        $url = '/school/assignments/'.Assignment::first()->id;
        $this->get($url.'/edit')->assertSee('value="all"', false);
        $ids = Assignment::orderBy('id')->pluck('id')->all();
        Assignment::query()->update(['publication_id' => null]);
        $this->put($url, ['title' => 'Revised'] + $data)->assertSessionHasNoErrors();
        $this->assertSame(2, Assignment::where('title', 'Revised')->count());
        $this->put($url, ['title' => 'Final'] + $data)->assertSessionHasNoErrors();
        $this->assertSame($ids, Assignment::orderBy('id')->pluck('id')->all());
        $this->assertSame(2, Assignment::where('title', 'Final')->count());
    }

    public function test_editing_one_assignment_for_all_classes_preserves_teams_and_is_atomic(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        foreach (['A', 'B'] as $section) {
            $class = $this->cohort($section);
            $subject = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id,
                'name' => 'Science', 'code' => 'SCI'.$section]);
        }
        $data = ['title' => 'Project', 'description' => 'Explore', 'team_size' => 2, 'mode' => 'team',
            'due_date' => today()->addDay()->toDateString()];
        $this->actingAs($teacher)->post('/school/assignments', ['subject_id' => $subject->id] + $data)->assertSessionHasNoErrors();
        $original = Assignment::firstOrFail();
        $this->actingAs($this->pupil($class))->post(route('assignments.join', $original->id), ['team' => 0])->assertSessionHasNoErrors();
        $bulk = ['subject_id' => 'all', 'subject_name' => 'Science'] + $data;
        $this->actingAs($teacher)->put('/school/assignments/'.$original->id, $bulk)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('assignments', 2);
        $this->assertSame(1, $original->participants()->count());
        $this->assertSame($subject->id, $original->fresh()->subject_id);
        $this->put('/school/assignments/'.$original->id, ['team_size' => 4] + $bulk)->assertSessionHasErrors('team_size');
        $this->assertSame(2, Assignment::where('team_size', 2)->count());
    }

    public function test_english_group_lead_can_publish_only_in_their_evening_session(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer',
            'teacher_session_programs' => ['evening_1' => ['program' => 'English', 'period' => 3]]]);
        $other = User::factory()->create(['role' => 'teacher']);
        $group = \App\Models\ClassGroup::create(['name' => 'Grade 1', 'grade' => 1, 'program' => 'English',
            'teacher_id' => $teacher->id, 'status' => 'active']);
        foreach (['Morning', 'Evening'] as $session) {
            $room = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'program' => 'English',
                'session' => $session, 'class_group_id' => $group->id, 'teacher_id' => $other->id]);
            $lessons[$session] = Subject::create(['school_class_id' => $room->id, 'teacher_id' => $other->id,
                'name' => 'English Writing', 'code' => 'W'.$session]);
        }
        $this->actingAs($teacher)->get('/school/assignments')->assertOk()
            ->assertSee('Grade 1 · A · English · Evening')->assertDontSee('Grade 1 · A · English · Morning');
        $data = ['program' => 'English', 'title' => 'Short story', 'description' => 'Write a story',
            'due_date' => today()->addDay()->toDateString()];
        $this->post('/school/assignments', ['subject_id' => $lessons['Morning']->id] + $data)->assertSessionHasErrors('subject_id');
        $this->post('/school/assignments', ['subject_id' => $lessons['Evening']->id] + $data)->assertSessionHasNoErrors();
        $this->get('/school/assignments')->assertSee('Short story');
        $this->actingAs($other)->get('/school/assignments')->assertDontSee('Short story');
        $this->actingAs($this->pupil($room))->get(route('assignments.inbox'))->assertSee($teacher->name)->assertSee('Short story');
    }

    public function test_evening_program_is_shown_before_subjects_are_assigned(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer',
            'teacher_session_programs' => ['evening_1' => ['program' => 'English', 'period' => 3]]]);
        $this->actingAs($teacher)->get('/school/assignments')->assertOk()->assertSee('id="aw-program"', false);
        $math = Subject::create(['school_class_id' => $this->cohort('A')->id, 'teacher_id' => $teacher->id,
            'name' => 'Math', 'code' => 'M7']);
        $this->get('/school/assignments')->assertOk()->assertSeeInOrder(['aw-program', 'English', 'Khmer', 'aw-subject']);
        $data = ['subject_id' => $math->id, 'title' => 'Numbers', 'description' => 'Count', 'due_date' => today()->addDay()->toDateString()];
        $this->post('/school/assignments', ['program' => 'English'] + $data)->assertSessionHasErrors('subject_id');
        $this->post('/school/assignments', ['program' => 'Khmer'] + $data)->assertSessionHasNoErrors();
    }

    public function test_program_selection_limits_individual_and_all_class_publication(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        foreach (['A' => 'Khmer', 'B' => 'Khmer', 'C' => 'English'] as $section => $program) {
            $subjects[$section] = Subject::create(['school_class_id' => $this->cohort($section, $program)->id,
                'teacher_id' => $teacher->id, 'name' => 'Math', 'code' => 'M'.$section]);
        }
        $this->actingAs($teacher)->get('/school/assignments')
            ->assertSeeInOrder(['aw-program', 'English', 'Khmer', 'aw-subject', 'aw-class']);
        $data = ['subject_id' => 'all', 'subject_name' => 'Math', 'title' => 'Numbers',
            'description' => 'Count', 'due_date' => today()->addDay()->toDateString()];
        $this->post('/school/assignments', $data)->assertSessionHasErrors('program');
        $this->post('/school/assignments', ['program' => 'Japan'] + $data)->assertSessionHasErrors('program');
        $this->post('/school/assignments', ['program' => 'Khmer', 'subject_id' => $subjects['C']->id] + $data)
            ->assertSessionHasErrors('subject_id');
        $this->post('/school/assignments', ['program' => 'Khmer'] + $data)->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$subjects['A']->id, $subjects['B']->id], Assignment::pluck('subject_id')->all());
    }

    public function test_chinese_all_classes_publishes_once_per_class_without_a_subject(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Chinese']);
        foreach (['A' => ['Reading', 'Writing'], 'B' => ['Speaking']] as $section => $names) {
            $room = $this->cohort($section, 'Chinese', $teacher);
            foreach ($names as $name) {
                Subject::create(['school_class_id' => $room->id, 'name' => $name, 'code' => $section.$name]);
            }
        }
        $page = $this->actingAs($teacher)->get('/school/assignments')->assertOk()->assertDontSee('Reading');
        $this->assertSame(2, substr_count($page->getContent(), 'data-program="Chinese"'));
        $this->post('/school/assignments', ['subject_id' => 'all', 'title' => 'Practice',
            'description' => 'Review', 'due_date' => today()->addDay()->toDateString()])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('assignments', 2);
        $this->assertCount(2, Assignment::with('subject')->get()->pluck('subject.school_class_id')->unique());
    }

    public function test_grading_closes_a_team_with_space_even_for_a_zero_score(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A');
        $subject = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'name' => 'English', 'code' => 'ENG']);
        $work = Assignment::create(['subject_id' => $subject->id, 'author_id' => $teacher->id, 'title' => 'Write',
            'description' => 'Write a poem', 'due_date' => today()->addDay(), 'team_size' => 3]);
        $join = route('assignments.join', $work);
        $this->actingAs($this->pupil($class))->post($join, ['team' => 0])->assertSessionHasNoErrors();
        $this->actingAs($this->pupil($class))->post($join, ['team' => 1])->assertSessionHasNoErrors();
        $this->actingAs($this->pupil($class));
        $status = route('assignments.status').'?version=';
        $version = $this->getJson($status.'initial')->assertOk()->json('version');
        $work->participants()->where('team', 1)->update(['team_score' => 0]);
        $graded = $this->getJson($status.$version)->assertOk()->json();
        $this->assertStringContainsString('Graded · Closed', $graded['html']);
        $this->getJson($status.$graded['version'])->assertJsonMissingPath('html');
        $this->get(route('assignments.inbox'))
            ->assertSee('Graded · Closed')->assertDontSee('name="team" value="1">Join', false);
        $this->postJson($join, ['team' => 1])->assertJsonValidationErrors('team');
        $this->assertSame(2, $work->participants()->where('team', 1)->count());
        $this->post($join, ['team' => 0])->assertSessionHasNoErrors();
        $version = $this->getJson($status.$graded['version'])->assertOk()->json('version');
        $work->participants()->where('team', 2)->update(['team' => 3]);
        $this->getJson($status.$version)->assertOk()->assertSee('Team 3');
    }

    public function test_team_actions_update_the_live_inbox_without_redirects(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A');
        $subject = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'name' => 'English', 'code' => 'ENG']);
        $work = Assignment::create(['subject_id' => $subject->id, 'author_id' => $teacher->id, 'title' => 'Write',
            'description' => 'Write a poem', 'due_date' => today()->addDay(), 'team_size' => 3]);
        $join = route('assignments.join', $work);
        $status = route('assignments.status').'?version=';
        $student = $this->pupil($class);
        $this->actingAs($student)->postJson($join, ['team' => 0])->assertNoContent();
        $version = $this->getJson($status.'initial')->assertSee('Leave group')->json('version');
        $this->actingAs($this->pupil($class))->postJson($join, ['team' => 1])->assertNoContent();
        $this->actingAs($student)->post(route('assignments.leave', $work),
            ['_method' => 'DELETE', 'team' => 1], ['Accept' => 'application/json'])->assertNoContent();
        $version = $this->getJson($status.$version)->assertSee('Start a team')->assertDontSee('Leave group')->json('version');
        $this->postJson($join, ['team' => 1])->assertNoContent();
        $this->getJson($status.$version)->assertSee('Leave group');
    }

    public function test_student_must_unsubmit_before_leaving_a_team_before_deadline(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A');
        $subject = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'name' => 'English', 'code' => 'ENG']);
        $work = Assignment::create(['subject_id' => $subject->id, 'author_id' => $teacher->id, 'title' => 'Write',
            'description' => 'Write a poem', 'due_date' => today()->addDay(), 'team_size' => 2]);
        [$one, $two, $three] = [$this->pupil($class), $this->pupil($class), $this->pupil($class)];
        $join = route('assignments.join', $work);
        $leave = route('assignments.leave', $work);
        $this->actingAs($one)->post($join, ['team' => 0])->assertSessionHasNoErrors();
        $this->actingAs($two)->post($join, ['team' => 1])->assertSessionHasNoErrors();
        $this->get(route('assignments.inbox'))->assertSee('Leave group');
        $this->postJson(route('assignments.submit', $work), ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('poem.txt', 'verse')])->assertOk();
        $this->get(route('assignments.inbox'))->assertDontSee('Leave group')->assertSee('poem.txt');
        $this->deleteJson($leave, ['team' => 1])->assertUnprocessable()->assertJsonValidationErrors('team');
        $this->assertEquals(1, $work->participants()->where('student_id', $two->student->id)->value('team'));
        $this->actingAs($one)->get(route('assignments.inbox'))->assertSee('Leave group');
        $this->actingAs($three)->deleteJson($leave, ['team' => 1, 'student_id' => $one->student->id])->assertUnprocessable();
        $this->actingAs($two)->delete(route('assignments.unsubmit', $work))->assertRedirect();
        $this->get(route('assignments.inbox'))->assertSee('Leave group');
        $this->actingAs($two)->delete($leave, ['team' => 1])->assertRedirect(route('assignments.inbox').'#teams-'.$work->id);
        $this->assertNull($work->participants()->where('student_id', $two->student->id)->firstOrFail()->team);
        $this->get(route('assignments.inbox'))->assertDontSee('Leave group')->assertDontSee('poem.txt');
        $this->actingAs($three)->post($join, ['team' => 1])->assertSessionHasNoErrors();
        $this->actingAs($two)->post($join, ['team' => 0])->assertSessionHasNoErrors();
        $this->travelTo($work->deadline()->addMinute());
        $this->deleteJson($leave, ['team' => 2])->assertUnprocessable();
        $this->get(route('assignments.inbox'))->assertDontSee('Leave group');
    }

    public function test_teacher_and_admin_boards_use_the_shared_styles_and_theme_picker(): void
    {
        foreach (['teacher', 'administrator'] as $role) {
            $page = $this->actingAs(User::factory()->create(['role' => $role]))
                ->get('/school/assignments')->assertOk()
                ->assertSee('css/teacher-assignments.css')->assertDontSee('class="ta-campus"', false);
            foreach (array_keys(config('scholar-themes')) as $theme) {
                $page->assertSee('data-theme-choice="'.$theme.'"', false);
            }
        }
    }

    public function test_admin_assignment_board_lists_all_teachers_and_filters_by_owner(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        foreach (['A', 'B'] as $section) {
            $teacher = User::factory()->create(['role' => 'teacher']);
            $class = $this->cohort($section, 'Khmer', $teacher);
            $subject = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'name' => 'English', 'code' => 'ENG'.$section]);
            Assignment::create(['subject_id' => $subject->id, 'title' => 'Worksheet '.$section,
                'author_id' => $section === 'A' ? $teacher->id : null, 'due_date' => today()->addDay(), 'description' => 'Practice']);
        }
        $this->actingAs($admin)->get('/school/assignments')->assertOk()->assertViewIs('school.assignments.teacher')
            ->assertSee(['All teachers', 'Worksheet A', 'Worksheet B', $teacher->name])->assertDontSee('data-live=', false);
        $this->get('/school/assignments?teacher='.$teacher->id)->assertOk()
            ->assertSee('Worksheet B')->assertDontSee('Worksheet A');
        $this->actingAs($teacher)->get('/school/assignments')->assertOk()
            ->assertSee('Worksheet B')->assertDontSee(['Worksheet A', 'All teachers']);
    }

    public function test_assignment_dashboard_filters_and_publication_visibility(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A', 'Khmer', $teacher);
        $student = $this->pupil($class);
        $subject = Subject::create(['school_class_id' => $class->id, 'teacher_id' => $teacher->id, 'name' => 'English', 'code' => 'ENG']);
        $index = '/school/assignments';
        $inbox = route('assignments.inbox');
        $this->actingAs($teacher)->post($index, [
            'subject_id' => $subject->id, 'title' => 'Compose a letter', 'description' => 'Include a greeting',
            'due_date' => today()->addDay()->toDateString(), 'publication_state' => 'draft', 'term' => 'Spring',
        ])->assertSessionHasNoErrors();
        $work = Assignment::sole();
        $state = route('assignments.publication', $work->id);
        $this->get($index)->assertOk()->assertDontSee('Compose a letter');
        $this->get($index.'?state=draft')->assertOk()->assertSee('Compose a letter');
        $this->actingAs($student)->get($inbox)->assertDontSee('Compose a letter');
        $this->patch($state, ['state' => 'published'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role'=>'teacher']))->patch($state, ['state'=>'published'])->assertNotFound();
        $this->actingAs($teacher)->patch($state, ['state'=>'published'])->assertRedirect();
        $this->get($index.'?course=English&grade=Grade%207&term=Spring&search=letter')->assertOk()->assertSee('Compose a letter');
        $this->get($index.'?term=Winter')->assertDontSee('Compose a letter');
        $this->actingAs($student)->get($inbox)->assertSee('Compose a letter');
        $this->actingAs($teacher)->patch($state, ['state'=>'archived'])->assertRedirect();
        $this->get($index.'?state=archived')->assertSee('Compose a letter');
        $this->actingAs($student)->get($inbox)->assertDontSee('Compose a letter');
        $this->actingAs($teacher)->patch($state, ['state'=>'published'])->assertRedirect();
        $this->actingAs($student)->get($inbox)->assertSee('Compose a letter');
    }

    public function test_teacher_can_review_live_submissions_and_grade_only_the_current_file(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A', 'Japan', $teacher);
        $subject = Subject::create(['school_class_id' => $class->id, 'name' => 'Reading', 'code' => 'READ']);
        $this->actingAs($teacher)->post('/school/assignments', ['subject_id' => $subject->id, 'mode' => 'individual',
            'title' => 'Read', 'description' => 'Read chapter one', 'due_date' => today()->addDay()->toDateString()])->assertSessionHasNoErrors();
        $work = Assignment::firstOrFail();
        $student = $this->pupil($class);
        $live = route('assignments.live', ['ids' => [$work->id]]);
        $upload = fn () => $this->actingAs($student)->postJson(route('assignments.submit', $work->id),
            ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('draft.txt', 'hello world')])->assertOk();
        $download = $upload()->json('download');
        $file = $work->submissions()->sole();
        $score = route('assignments.score', [$work->id, $file->id]);
        $payload = ['revision' => $file->revision, 'score' => 9.5];
        $this->patchJson($score, $payload)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'teacher']))->getJson($live)->assertDontSee('draft.txt');
        $this->patchJson($score, $payload)->assertNotFound();
        $this->actingAs($teacher)->getJson($live)->assertOk()->assertSee('draft.txt')->assertSee('Submitted files (1)');
        $this->get($download)->assertHeader('X-Preview-Type', 'text/plain')->assertHeader('X-Submission-Revision', $file->revision);
        foreach ([-1, 10.01, 'abc'] as $invalid) {
            $this->patchJson($score, ['score' => $invalid] + $payload)->assertJsonValidationErrors('score');
        }
        $this->travel(5)->minutes();
        $revision = $this->patchJson($score, $payload)->assertOk()->json('revision');
        $this->assertTrue($file->updated_at->equalTo($file->fresh()->updated_at));
        $this->getJson($live)->assertSee('9.5');
        $this->actingAs($student)->get(route('assignments.inbox'))->assertSee('Score 9.5 / 10');
        $upload();
        $this->assertNull($file->fresh()->score);
        $this->actingAs($teacher)->patchJson($score, ['revision' => $revision, 'score' => 10])->assertStatus(409);
        foreach ([0, 10] as $value) {
            $this->patchJson($score, ['revision' => $file->fresh()->revision, 'score' => $value])->assertOk();
        }
        $this->actingAs($student)->delete(route('assignments.unsubmit', $work->id))->assertRedirect();
        $this->actingAs($teacher)->getJson($live)->assertSee('Submitted files (0)');
    }

    public function test_only_the_submitting_student_can_unsubmit_before_the_deadline(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A', 'Japan', $teacher);
        $subject = Subject::create(['school_class_id' => $class->id, 'name' => 'Reading', 'code' => 'READ']);
        $this->actingAs($teacher)->post('/school/assignments', ['subject_id' => $subject->id, 'mode' => 'individual',
            'title' => 'Read', 'description' => 'Read chapter one', 'due_date' => today()->addDay()->toDateString()])->assertSessionHasNoErrors();
        $work = Assignment::firstOrFail();
        $owner = $this->pupil($class);
        $url = route('assignments.unsubmit', $work->id);
        $upload = fn () => $this->actingAs($owner)->postJson(route('assignments.submit', $work->id),
            ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('notes.txt', 'notes')])->assertOk();
        $download = $upload()->json('download');
        $this->get(route('assignments.inbox'))->assertSee('Yes, unsubmit')->assertSee('notes.txt');
        $this->actingAs($teacher)->delete($url)->assertForbidden();
        $this->actingAs($this->pupil($class))->delete($url)->assertNotFound();
        $this->actingAs($owner)->delete($url)->assertRedirect(route('assignments.inbox').'#submit-'.$work->id);
        $this->get(route('assignments.inbox'))->assertDontSee('notes.txt')->assertSee('Not submitted');
        $this->actingAs($teacher)->get($download)->assertNotFound();
        $upload();
        $this->travelTo($work->deadline()->addMinute());
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->get(route('assignments.inbox'))->assertDontSee('Yes, unsubmit')->assertSee('notes.txt');
    }

    public function test_assignment_files_can_be_replaced_and_downloaded(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A', 'Japan', $teacher);
        $subject = Subject::create(['school_class_id' => $class->id, 'name' => 'Reading', 'code' => 'READ']);
        $this->actingAs($teacher)->post('/school/assignments', ['subject_id' => $subject->id, 'mode' => 'individual',
            'title' => 'Read', 'description' => 'Read chapter one', 'due_date' => today()->addDay()->toDateString()])->assertSessionHasNoErrors();
        $work = Assignment::firstOrFail();
        $student = $this->pupil($class);
        $url = route('assignments.submit', $work->id);
        $this->actingAs($student)->get(route('assignments.inbox'))->assertOk()->assertSee('id="submission"', false);
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($url, ['file' => \Illuminate\Http\UploadedFile::fake()->create('large.zip', 2049)])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->postJson($url, ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('draft.txt', 'draft')])
            ->assertOk()->assertJson(['filename' => 'draft.txt', 'size' => 5])
            ->assertJsonStructure(['submittedAt', 'download']);
        $this->get(route('assignments.inbox'))->assertSee('draft.txt');
        foreach (['notes.txt' => 'hello', 'data.bin' => "abc\0\xff"] as $name => $data) {
            $this->actingAs($student)->post($url, ['file' => \Illuminate\Http\UploadedFile::fake()->createWithContent($name, $data)])->assertSessionHasNoErrors();
            $file = $work->submissions()->sole();
            $download = route('assignments.download', [$work->id, $file->id]);
            $this->actingAs($teacher)->get($download)->assertDownload($name)->assertContent($data);
        }
        $this->actingAs($student)->post($url, ['file' => \Illuminate\Http\UploadedFile::fake()->create('large.zip', 2049)])->assertSessionHasErrors('file');
        $file->update(['filename' => null, 'pdf' => base64_encode('%PDF-legacy')]);
        $this->get($download)->assertDownload("assignment-{$work->id}-student-{$file->student_id}.pdf")->assertContent('%PDF-legacy');
    }

    public function test_single_class_teacher_can_publish_individual_work_without_a_class_picker(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $class = $this->cohort('A', 'Japan', $teacher);
        $subject = Subject::create(['school_class_id' => $class->id, 'name' => 'Reading', 'code' => 'READ']);
        $this->actingAs($teacher)->get('/school/assignments')->assertOk()->assertDontSee('Reading')->assertSee('Japan')
            ->assertDontSee('id="aw-subject"', false)
            ->assertDontSee('id="aw-class"', false)->assertDontSee('id="aw-program"', false);
        $this->post('/school/assignments', ['subject_id' => $subject->id, 'mode' => 'individual', 'title' => 'Read',
            'description' => 'Read chapter one', 'due_date' => today()->addDay()->toDateString()])->assertSessionHasNoErrors();
        $work = Assignment::firstOrFail();
        $this->actingAs($this->pupil($class))->get(route('assignments.inbox'))->assertSee($teacher->name)->assertSee('Individual')->assertDontSee('Reading');
        $this->post(route('assignments.join', $work->id), ['team' => 0])->assertSessionHasErrors('team');
    }
}
