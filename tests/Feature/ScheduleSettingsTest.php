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

        $this->post($restore, $params + ['confirm' => true])->assertOk()
            ->assertSeeInOrder(['Grade 7', '<strong>4 h</strong>', '<li>Mathematics</li>'], false);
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
