<?php

namespace Tests\Feature;

use App\Models\{ClassGroup, CurriculumProfile, SchoolClass, Subject, User};
use App\Support\KhmerLessonDuration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ScheduleSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_class_records_filter_cohorts_days_and_hours_by_week(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        foreach (['weekday' => 'A', 'weekend' => 'B', 'mixed' => 'C'] as $type => $section) {
            $group = $type === 'mixed' ? null : ClassGroup::create(['name' => 'Grade 8 '.$section,
                'grade' => 8, 'program' => 'English', 'section' => $section, 'class_days' => $type, 'status' => 'active']);
            $classes[$type] = SchoolClass::create(['name' => 'Grade 8', 'section' => $section,
                'class_group_id' => $group?->id, 'program' => 'English', 'session' => 'Morning']);
        }
        $mixed = $classes['mixed'];
        $subject = Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $mixed->id]);
        foreach (['Monday', 'Saturday'] as $day) {
            DB::table('schedules')->insert(['academic_year' => $year, 'school_class_id' => $mixed->id,
                'subject_id' => $subject->id, 'day' => $day, 'entry_type' => 'academic',
                'starts_at' => '07:00', 'ends_at' => '08:00', 'room' => '8C']);
        }
        $url = route('timetables.class-records');
        foreach (['weekday' => ['Monday', 'Saturday'], 'weekend' => ['Saturday', 'Monday']] as $type => [$show, $hide]) {
            $response = $this->get($url.'?'.http_build_query(['academic_year' => $year, 'class_days' => $type, 'class' => $mixed->id]))
                ->assertOk()->assertSee('name="class_days"', false)->assertSee('class-record-'.$show)->assertDontSee('class-record-'.$hide);
            $this->assertEqualsCanonicalizing([$classes[$type]->id, $mixed->id], $response->viewData('matching')->modelKeys());
            $this->assertSame(60, $response->viewData('weeklySubjects')->get($subject->id)['minutes']);
        }
        $this->getJson($url.'?academic_year='.$year.'&class_days=invalid')->assertJsonValidationErrors('class_days');
    }

    public function test_weekend_language_hours_use_one_hour_per_subject_and_keep_weekday_targets(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        \App\Models\Program::firstOrCreate(['name' => 'Japan'], ['sessions' => ['Morning']]);
        foreach (['English', 'Japan', 'Chinese'] as $program) {
            $class = SchoolClass::create(['name' => 'Grade 1', 'section' => $program[0], 'program' => $program, 'session' => 'Morning']);
            foreach (['Grammar', 'Listening', 'Reading', 'Speaking', 'Vocabulary', 'Writing'] as $i => $name) {
                $subject = Subject::create(['name' => $program.' '.$name, 'code' => $program.$i,
                    'school_class_id' => $class->id, 'required_weekly_minutes' => in_array($i, [2, 5]) ? 240 : 180]);
                foreach ([$i < 3 ? 'Saturday' : 'Sunday', $i < 3 ? 'Monday' : 'Tuesday'] as $day) {
                    DB::table('schedules')->insert(['academic_year' => '2026-2027', 'school_class_id' => $class->id,
                        'subject_id' => $subject->id, 'day' => $day, 'entry_type' => 'academic', 'room' => $program,
                        'starts_at' => sprintf('%02d:00', 7 + $i % 3), 'ends_at' => sprintf('%02d:00', 8 + $i % 3)]);
                }
            }
            $url = route('timetables.class-records', ['academic_year' => '2026-2027', 'class' => $class->id]);
            $weekend = $this->get($url.'&class_days=weekend')->assertOk()->assertSee('6/6 h')->assertDontSee('1/4 h');
            $this->assertSame(12, substr_count($weekend->getContent(), '1/1 h'));
            $this->get($url.'&class_days=weekday')->assertOk()->assertSee('6/20 h')->assertSee('1/4 h')->assertSee('1/3 h');
            $settings = route('timetables.schedule-settings', ['academic_year' => '2026-2027', 'program' => $program]);
            $this->get($settings.'&class_days=weekend')->assertOk()->assertSee($program.' Reading')
                ->assertSee('6 h study')->assertSee('<strong>1 h</strong>', false)->assertDontSee('20 h study')
                ->assertDontSee('data-schedule-subject-form')->assertDontSee('Khmer Literature');
            $this->get($settings.'&class_days=weekday')->assertOk()->assertSee('20 h study')
                ->assertSee('<strong>4 h</strong>', false)->assertDontSee('6 h study');
        }
        $settings = route('timetables.schedule-settings', ['academic_year' => '2026-2027']);
        $this->get($settings.'&program=Khmer&class_days=weekend')->assertOk()
            ->assertSee('No classes for this program and week.')->assertDontSee('English Reading');
        $this->getJson($settings.'&program=Unknown&class_days=invalid')->assertJsonValidationErrors(['program', 'class_days']);
    }

    public function test_settings_use_the_week_of_the_class_even_before_lessons_are_scheduled(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $group = ClassGroup::create(['name' => 'Grade 2', 'grade' => 2, 'program' => 'English', 'class_days' => 'weekend', 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Grade 2', 'section' => 'B', 'program' => 'English', 'session' => 'Morning', 'class_group_id' => $group->id]);
        Subject::create(['name' => 'Reading', 'code' => 'READ', 'school_class_id' => $class->id, 'required_weekly_minutes' => 240]);
        $settings = route('timetables.schedule-settings', ['academic_year' => '2026-2027', 'program' => 'English']);
        $this->get($settings.'&class_days=weekday')->assertOk()->assertDontSee('Reading');
        $this->get($settings.'&class_days=weekend')->assertOk()->assertSee('Reading')->assertSee('1 h study');
    }

    public function test_restore_reinstates_original_allocations_and_keeps_lessons_and_catalog(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $params = ['academic_year' => '2026-2027'];
        $restore = route('timetables.schedule-settings.restore-hours');

        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->postJson($restore, $params + ['confirm' => true])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson($restore, $params)->assertUnprocessable()->assertJsonValidationErrors('confirm');
        $this->post(route('timetables.schedule-settings.subjects.store'), $params + ['name' => 'Digital Art'])->assertOk();
        $this->post(route('timetables.schedule-settings.transfer-hour'), $params + [
            'grade' => 7, 'donor' => 'Mathematics', 'name' => 'Digital Art',
        ])->assertOk()->assertSeeInOrder(['Grade 7', '<strong>3 h</strong>', '<li>Mathematics</li>'], false);
        $math = $class->subjects()->where('name', 'Mathematics')->firstOrFail();
        DB::table('schedules')->insert([
            'school_class_id' => $class->id, 'subject_id' => $math->id, 'academic_year' => $params['academic_year'],
            'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '09:00', 'room' => '7A',
        ]);

        $records = route('timetables.class-records', $params + ['class' => $class->id]);
        $this->get($records)->assertOk()->assertSee('data-follow-hours', false);
        $this->post($restore, $params + ['confirm' => true])->assertOk()
            ->assertSeeInOrder(['Grade 7', '<strong>4 h</strong>', '<li>Mathematics</li>'], false);
        $this->get($records)->assertOk()->assertDontSee('data-follow-hours', false);
        $this->assertSame(240, (int) $math->refresh()->required_weekly_minutes);
        $this->assertSame(120, KhmerLessonDuration::minutes($math));
        $this->assertSame(0, (int) $class->subjects()->where('name', 'Digital Art')->value('required_weekly_minutes'));
        $this->assertDatabaseHas('schedule_catalog_subjects', ['name' => 'Digital Art']);
        $this->assertDatabaseHas('schedules', ['subject_id' => $math->id, 'ends_at' => '09:00']);
        $backup = Storage::disk('local')->files('timetable-backups');
        $this->assertCount(1, $backup);
        $tables = json_decode(Storage::disk('local')->get($backup[0]), true, flags: JSON_THROW_ON_ERROR)['tables'];
        $this->assertSame(['curriculum_profiles', 'curriculum_requirements', 'school_classes', 'subjects'], array_keys($tables));
    }

    public function test_follow_requires_a_selected_hour_and_keeps_the_remaining_block(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        foreach (['A', 'B'] as $section) {
            $class = SchoolClass::create(['name' => 'Grade 7', 'section' => $section, 'program' => 'Khmer', 'session' => 'Morning']);
            app(\App\Services\KhmerCurriculumService::class)->configure($class);
            $math = $class->subjects()->where('name', 'Mathematics')->firstOrFail();
            $classes[$section] = $class;
            $lessons[$section] = DB::table('schedules')->insertGetId([
                'school_class_id' => $class->id, 'subject_id' => $math->id, 'academic_year' => $year,
                'day' => 'Monday', 'starts_at' => '07:00', 'ends_at' => '09:00', 'room' => '7'.$section,
            ]);
        }
        $this->post(route('timetables.schedule-settings.subjects.store'), ['academic_year' => $year, 'name' => 'Chinese'])->assertOk();
        $this->postJson(route('timetables.schedule-settings.save-hours'), [
            'academic_year' => $year,
            'transfers' => [['group' => '7:', 'donor' => 'Mathematics', 'name' => 'Chinese']],
        ])->assertNoContent();
        SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon']);
        $this->get(route('timetables.class-records', ['academic_year' => $year, 'class' => $classes['A']->id]))
            ->assertOk()->assertSee('data-follow-picker', false)->assertSee('Choose hour')->assertSee('All classes in this grade or stream')
            ->assertSeeInOrder(['7A Morning', '7A Afternoon', '7B Morning']);
        $follow = route('timetables.schedule-settings.follow');
        $params = ['academic_year' => $year, 'group' => '7:'];
        $this->postJson($follow, $params + ['section' => '*'])->assertUnprocessable()->assertJsonValidationErrors('lesson');
        $this->assertNull(DB::table('schedules')->where('id', $lessons['A'])->value('cancelled_at'));
        $this->postJson($follow, $params + [
            'section' => 'A', 'lesson' => $lessons['A'], 'recipient' => 'Chinese', 'starts_at' => '07:00',
        ])->assertNoContent();
        $this->assertNull(DB::table('schedules')->where('id', $lessons['B'])->value('cancelled_at'));
        $this->postJson($follow, $params + [
            'section' => 'B', 'lesson' => $lessons['B'], 'recipient' => 'Chinese', 'starts_at' => '08:00',
        ])->assertNoContent();

        foreach ($classes as $section => $class) {
            $this->assertNotNull(DB::table('schedules')->where('id', $lessons[$section])->value('cancelled_at'));
            $active = \App\Models\Schedule::where('school_class_id', $class->id)->with('subject')->orderBy('starts_at')->get();
            $this->assertSame($section === 'A' ? ['Chinese', 'Mathematics'] : ['Mathematics', 'Chinese'], $active->pluck('subject.name')->all());
            $this->assertSame(['07:00', '08:00'], $active->pluck('starts_at')->map(fn ($time) => substr($time, 0, 5))->all());
            $this->assertSame(['08:00', '09:00'], $active->pluck('ends_at')->map(fn ($time) => substr($time, 0, 5))->all());
        }

        $restore = route('timetables.schedule-settings.restore-follow');
        $this->get(route('timetables.class-records', ['academic_year' => $year, 'class' => $classes['A']->id]))
            ->assertOk()->assertSee('data-can-restore-follow', false);
        $this->postJson($restore, ['academic_year' => $year, 'class' => $classes['A']->id])->assertNoContent();
        $this->assertNull(DB::table('schedules')->where('id', $lessons['A'])->value('cancelled_at'));
        $this->assertNotNull(DB::table('schedules')->where('id', $lessons['B'])->value('cancelled_at'));
        $this->assertSame(240, $classes['A']->subjects()->where('name', 'Mathematics')->value('required_weekly_minutes'));
        $this->assertSame(0, $classes['A']->subjects()->where('name', 'Chinese')->value('required_weekly_minutes'));
        $this->assertSame(1, \App\Models\Schedule::where('school_class_id', $classes['A']->id)->count());

        // Older schedules may reference a shared subject from another class.
        $sharedMathId = $classes['A']->subjects()->where('name', 'Mathematics')->value('id');
        DB::table('schedules')->where('school_class_id', $classes['B']->id)->where('starts_at', '07:00')
            ->update(['subject_id' => $sharedMathId]);
        DB::table('schedule_follow_changes')->where('school_class_id', $classes['B']->id)->delete();
        $this->postJson(route('timetables.schedule-settings.restore-hours'), ['academic_year' => $year, 'confirm' => true])->assertOk();
        $this->postJson($restore, ['academic_year' => $year, 'class' => $classes['B']->id])->assertNoContent();
        $this->assertNull(DB::table('schedules')->where('id', $lessons['B'])->value('cancelled_at'));
        $this->assertSame(240, $classes['B']->subjects()->where('name', 'Mathematics')->value('required_weekly_minutes'));
    }

    public function test_class_hour_transfer_splits_the_selected_block_and_preserves_twenty_hours(): void
    {
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $class = SchoolClass::create(['name' => 'Grade 10', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        app(\App\Services\KhmerCurriculumService::class)->configure($class);
        $english = $class->subjects()->where('name', 'English')->firstOrFail();
        $biology = $class->subjects()->where('name', 'Biology')->firstOrFail();
        $params = ['academic_year' => '2026-2027', 'class' => $class->id];
        $lesson = DB::table('schedules')->insertGetId([
            'school_class_id' => $class->id, 'subject_id' => $english->id, 'academic_year' => $params['academic_year'],
            'day' => 'Friday', 'starts_at' => '09:00', 'ends_at' => '11:00', 'room' => '10A',
        ]);
        $slot = "$lesson-$english->id-10:00";
        $this->get(route('timetables.class-records', $params))->assertOk()->assertSee('data-class-transfer', false)->assertSee($slot);
        $url = route('timetables.class-transfer');
        $data = $params + ['slot' => $slot, 'subject' => $biology->id];
        $this->postJson($url, ['subject' => $english->id] + $data)->assertUnprocessable();
        $this->postJson($url, $data)->assertNoContent();
        $this->postJson($url, $data)->assertUnprocessable();
        $this->assertEquals(60, $english->refresh()->required_weekly_minutes);
        $this->assertEquals(120, $biology->refresh()->required_weekly_minutes);
        $this->assertEquals(1200, $class->subjects()->sum('required_weekly_minutes'));
        $this->assertDatabaseHas('schedules', ['starts_at' => '10:00', 'subject_id' => $biology->id, 'cancelled_at' => null]);
        $this->assertDatabaseHas('schedules', ['ends_at' => '10:00', 'subject_id' => $english->id, 'cancelled_at' => null]);
        $change = DB::table('schedule_follow_changes')->where('school_class_id', $class->id)->sole();
        $snapshot = json_decode($change->snapshot, true);
        $deadline = now()->setTimestamp($snapshot['changed_at'] + 86400);
        $this->travelTo($deadline->copy()->subSecond(), function () use ($params, $change, $deadline) {
            $this->get(route('timetables.class-records', $params))->assertOk()
                ->assertSee('data-can-restore-follow="'.$change->id.'"', false)
                ->assertSee('Until '.$deadline->format('d M, g:i:s A'))
                ->assertSee('data-undo-remaining="1000"', false);
        });
        $this->travelTo($deadline, function () use ($params, $change, $biology, $snapshot) {
            $this->get(route('timetables.class-records', $params))->assertOk()->assertDontSee('data-can-restore-follow', false);
            $this->postJson(route('timetables.schedule-settings.restore-follow'), $params + ['step' => (string) $change->id])
                ->assertUnprocessable()->assertJsonValidationErrors('class');
            $this->assertEquals(120, $biology->refresh()->required_weekly_minutes);
            $this->assertDatabaseHas('schedules', ['starts_at' => '10:00', 'subject_id' => $biology->id, 'cancelled_at' => null]);
            unset($snapshot['changed_at']);
            DB::table('schedule_follow_changes')->where('id', $change->id)->update(['snapshot' => json_encode($snapshot)]);
            $this->get(route('timetables.class-records', $params))->assertOk()->assertDontSee('data-can-restore-follow', false);
        });
        app(\App\Services\ScheduleSubjectHours::class)->restoreFollow($params['academic_year'], $class);
        $this->assertEquals(120, $english->refresh()->required_weekly_minutes);
        $this->assertDatabaseHas('schedules', ['id' => $lesson, 'cancelled_at' => null]);
    }

    public function test_replace_uses_the_selected_english_period(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\KhmerCurriculumSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $year = '2026-2027';
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Afternoon']);
        app(\App\Services\KhmerCurriculumService::class)->configure($class);
        $english = $class->subjects()->where('name', 'English')->firstOrFail();
        foreach (['Monday', 'Tuesday', 'Thursday'] as $day) {
            $lessons[$day] = DB::table('schedules')->insertGetId([
                'school_class_id' => $class->id, 'subject_id' => $english->id, 'academic_year' => $year,
                'day' => $day, 'starts_at' => '14:00', 'ends_at' => '15:00', 'room' => '7A',
            ]);
        }
        $this->post(route('timetables.schedule-settings.subjects.store'), ['academic_year' => $year, 'name' => 'Chinese'])->assertOk();
        $this->postJson(route('timetables.schedule-settings.save-hours'), [
            'academic_year' => $year,
            'transfers' => [['group' => '7:', 'donor' => 'English', 'name' => 'Chinese']],
        ])->assertNoContent();
        $page = $this->get(route('timetables.class-records', ['academic_year' => $year, 'class' => $class->id]))->assertOk();
        $this->assertSame(3, substr_count($page->getContent(), 'Replace with Chinese'));

        $this->postJson(route('timetables.schedule-settings.follow'), [
            'academic_year' => $year, 'group' => '7:', 'section' => 'A',
            'lesson' => $lessons['Thursday'], 'recipient' => 'Chinese', 'starts_at' => '14:00',
        ])->assertNoContent();

        $active = \App\Models\Schedule::where('school_class_id', $class->id)
            ->with('subject')->get()->pluck('subject.name', 'day');
        $this->assertSame('Chinese', $active['Thursday']);
        $this->assertSame('English', $active['Monday']);
        $this->assertSame('English', $active['Tuesday']);
        $this->assertSame(120, $english->refresh()->required_weekly_minutes);

        $catalogTeacher = User::factory()->create(['role' => 'teacher', 'name' => 'Catalog Teacher']);
        $chinese = $class->subjects()->where('name', 'Chinese')->firstOrFail();
        DB::table('subjects')->where('id', $chinese->id)->update(['teacher_id' => $catalogTeacher->id]);
        $recordsUrl = route('timetables.class-records', ['academic_year' => $year, 'class' => $class->id]);
        $this->get($recordsUrl)->assertOk()->assertSee('Unassigned · 7A')->assertDontSee($catalogTeacher->name)
            ->assertSee('class="class-record-week-time" style="grid-area: 3 / 1">14:00–15:00', false)
            ->assertSee('class="class-record-week-heading" style="grid-area: 1 / 2">Monday', false)
            ->assertSee('class="class-record-lesson" style="grid-area: 3 / 2 / 4"', false)
            ->assertViewHas('weeklyTeacherCount', 0)
            ->assertViewHas('weeklySubjects', fn ($subjects) => $subjects->get($chinese->id)['teachers'] === []);
        \App\Models\Schedule::where('school_class_id', $class->id)->where('subject_id', $chinese->id)
            ->update(['teacher_id' => $catalogTeacher->id]);
        $this->get($recordsUrl)->assertOk()->assertSee($catalogTeacher->name)
            ->assertViewHas('weeklyTeacherCount', 1)
            ->assertViewHas('weeklySubjects', fn ($subjects) => $subjects->get($chinese->id)['teachers'] === [$catalogTeacher->name]);

        $this->postJson(route('timetables.schedule-settings.restore-hours'), [
            'academic_year' => $year, 'confirm' => true,
        ])->assertOk();
        $this->assertSame(180, $english->refresh()->required_weekly_minutes);
        $this->postJson(route('timetables.schedule-settings.restore-follow'), [
            'academic_year' => $year, 'class' => $class->id,
        ])->assertNoContent();
        $this->assertSame(180, $english->refresh()->required_weekly_minutes);
        $this->assertNull(DB::table('schedules')->where('id', $lessons['Thursday'])->value('cancelled_at'));
        $this->assertSame(0, $class->subjects()->where('name', 'Chinese')->value('required_weekly_minutes'));
    }

    public function test_grade_can_transfer_an_hour_from_math_to_a_new_or_existing_subject(): void
    {
        $profile = CurriculumProfile::create(['program' => 'Khmer', 'grade' => 7, 'stream' => '']);
        $profile->requirements()->createMany([
            ['name' => 'Mathematics', 'weekly_minutes' => 240, 'lesson_minutes' => 120, 'position' => 1],
            ['name' => 'English', 'weekly_minutes' => 960, 'lesson_minutes' => 60, 'position' => 2],
        ]);
        $class = SchoolClass::create(['name' => 'Grade 7', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        $url = route('timetables.schedule-settings.transfer-hour');
        $params = ['academic_year' => '2026-2027', 'grade' => 7, 'name' => 'Digital Art'];
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson($url, $params + ['donor' => 'Mathematics'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->post(route('timetables.schedule-settings.subjects.store'), $params)->assertOk()
            ->assertSee('Digital Art, available to add')
            ->assertSee('Mathematics, already in this grade');
        $this->post($url, $params + ['donor' => 'Mathematics'])->assertOk()
            ->assertSee('Digital Art, already in this grade')
            ->assertSeeInOrder(['Grade 7', '<strong>1 h</strong>', '<li>Digital Art</li>', '<strong>3 h</strong>', '<li>Mathematics</li>'], false);

        $math = $class->subjects()->where('name', 'Mathematics')->firstOrFail();
        $this->assertSame(180, (int) $math->required_weekly_minutes);
        $this->assertSame(60, KhmerLessonDuration::minutes($math));
        $this->post($url, $params + ['donor' => 'English'])->assertOk()
            ->assertSeeInOrder(['Grade 7', '<strong>2 h</strong>', '<li>Digital Art</li>'], false);
        $this->assertSame(1200, (int) $profile->requirements()->sum('weekly_minutes'));
        $this->assertSame(120, (int) $class->subjects()->where('name', 'Digital Art')->value('required_weekly_minutes'));
        $this->postJson($url, $params + ['donor' => 'Digital Art'])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_administrator_can_add_a_catalog_subject_without_assigning_it_to_a_grade(): void
    {
        $params = ['academic_year' => '2026-2027'];
        $store = route('timetables.schedule-settings.subjects.store');
        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->postJson($store, $params + ['name' => 'Digital Art'])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->post($store, $params + ['name' => 'Digital   Art'])->assertOk()
            ->assertSeeInOrder(['All subjects', '(1)', 'Digital Art', 'Grade 7']);

        $this->postJson($store, $params + ['name' => 'digital art'])->assertUnprocessable()
            ->assertJsonValidationErrors('name');
        $this->assertDatabaseCount('schedule_catalog_subjects', 1);
        $this->assertDatabaseCount('subjects', 0);
        $this->get(route('timetables.schedule-settings', $params))->assertOk()
            ->assertSeeInOrder(['All subjects', '(1)', 'Digital Art', 'Grade 7']);
    }

    public function test_schedule_settings_combines_sections_and_shows_unscheduled_curriculum_subjects(): void
    {
        $profile = CurriculumProfile::updateOrCreate(['program' => 'Khmer', 'grade' => 10, 'stream' => '']);
        $profile->requirements()->updateOrCreate(['name' => 'English'], ['weekly_minutes' => 120, 'lesson_minutes' => 60, 'position' => 1]);

        foreach (['A', 'B'] as $section) {
            $class = SchoolClass::create([
                'name' => 'Grade 10', 'section' => $section, 'program' => 'Khmer', 'session' => 'Morning',
            ]);
            $subject = Subject::create([
                'name' => 'Khmer Literature', 'code' => 'SETTINGS-'.$section, 'school_class_id' => $class->id, 'required_weekly_minutes' => 240,
            ]);
            Subject::create([
                'name' => 'Legacy Music', 'code' => 'SETTINGS-MUSIC-'.$section, 'school_class_id' => $class->id, 'required_weekly_minutes' => 0,
            ]);
            DB::table('schedules')->insert([
                'school_class_id' => $class->id, 'subject_id' => $subject->id, 'day' => 'Monday',
                'starts_at' => '07:00', 'ends_at' => $section === 'A' ? '11:00' : '10:12', 'room' => '10'.$section,
                'academic_year' => '2026-2027',
            ]);
        }

        $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->get(route('timetables.schedule-settings', ['academic_year' => '2026-2027']))
            ->assertOk()
            ->assertSeeInOrder(['All subjects', '(3)', 'English', 'Khmer Literature', 'Legacy Music', 'Grade 7'])
            ->assertSeeInOrder(['Grade 7', 'Grade 8', 'Grade 9', 'Grade 10', '<strong>2 h</strong>', '<li>English</li>', '<strong>4 h</strong>', '<li>Khmer Literature</li>', 'Grade 11', 'Grade 12'], false)
            ->assertSee(ClassGroup::STREAMS['science'])
            ->assertSee(ClassGroup::STREAMS['social_science'])
            ->assertDontSee('Grade 10 A')
            ->assertDontSee('Grade 10 B');
    }
}
