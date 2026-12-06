<?php

namespace Tests\Feature;

use App\Models\{Schedule, SchoolClass, SchoolLocation, Subject, User};
use App\Services\TeacherScanAttendance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeacherScanAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_evening_class_assignment_accepts_a_real_scan_without_generating_an_absence(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-04 17:35'));
        $admin = User::factory()->create(['role' => 'administrator']);
        $period = \App\Models\EveningStudyPeriod::where('program', 'English')->orderBy('starts_at')->firstOrFail();
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer',
            'teacher_session_programs' => ['evening_1' => ['program' => 'English', 'period' => $period->id, 'attendance_starts_on' => '2026-12-04']]]);
        $other = User::factory()->create(['role' => 'teacher', 'program' => 'English']);
        \App\Models\EmployeeSalaryProfile::create(['teacher_id' => $teacher->id, 'updated_by' => $admin->id,
            'day_sessions' => 2, 'evening_sessions' => 1, 'service_started_on' => '2026-12-01']);
        $class = SchoolClass::create(['name' => 'Grade 1', 'section' => 'A', 'program' => 'English', 'session' => 'Evening', 'teacher_id' => $teacher->id]);
        $subject = Subject::create(['name' => 'English Reading', 'code' => 'ENG-R', 'school_class_id' => $class->id]);
        Schedule::withoutEvents(fn () => Schedule::create(['school_class_id' => $class->id, 'subject_id' => $subject->id,
            'teacher_id' => $other->id, 'day' => 'Friday', 'starts_at' => '17:30', 'ends_at' => '18:30', 'room' => 'E01']));

        $service = app(TeacherScanAttendance::class);
        $service->refresh($teacher, '2026-12-04');
        $this->assertDatabaseMissing('teacher_session_attendances', ['teacher_id' => $teacher->id, 'session' => 'Evening']);
        $this->assertSame('Evening', $service->scan($teacher)['session']);
        $this->assertDatabaseHas('teacher_session_attendances', ['teacher_id' => $teacher->id, 'session' => 'Evening', 'status' => 'present']);

        $profile = \App\Models\EmployeeSalaryProfile::where('teacher_id', $teacher->id)->sole();
        $scans = \App\Models\TeacherSessionAttendance::where('teacher_id', $teacher->id)->get();
        $payroll = app(\App\Services\EmployeeSalaryDeductions::class);
        $salary = ['base_cents' => 10000, 'total_cents' => 10000, 'weekend_cents' => 0];
        $calculated = $payroll->payroll($salary, $profile, collect(), $scans, collect(),
            \Carbon\Carbon::parse('2027-01-01'), today(), false);
        $this->assertSame(125, $calculated['verified_evening_cents']);
        $this->assertSame(10125, $calculated['base_cents']);

        $this->actingAs($admin)->get(route('timetables.index', [
            'view' => 'teachers', 'teacher' => $teacher->id, 'academic_year' => '2026-2027',
        ]))->assertOk()->assertSeeInOrder(['Evening schedule', 'English Reading', 'Class timetable']);

        Schedule::where('school_class_id', $class->id)->update(['teacher_id' => $teacher->id]);
        $calculated = $payroll->payroll($salary, $profile, collect(), $scans, collect(),
            \Carbon\Carbon::parse('2027-01-01'), today(), false);
        $this->assertArrayNotHasKey('verified_evening_cents', $calculated);
    }

    public function test_monthly_status_can_be_filtered_to_a_specific_day(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'English']);
        foreach (['2026-11-09' => 'absent', '2026-11-13' => 'present'] as $date => $status) {
            \App\Models\TeacherSessionAttendance::create(['teacher_id' => $teacher->id, 'date' => $date, 'session' => 'Morning', 'status' => $status]);
        }
        $filters = ['month' => '2026-11', 'program' => 'English', 'session' => 'Morning', 'status' => 'absent'];
        $this->actingAs($admin)->get(route('teacher-attendance.monthly', $filters))
            ->assertOk()->assertViewHas('groups', fn ($groups) => $groups->has('English'));
        $this->get(route('teacher-attendance.monthly', $filters + ['date' => '2026-11-13']))
            ->assertOk()->assertViewHas('groups', fn ($groups) => $groups->isEmpty());
        $filters['status'] = 'present';
        $this->get(route('teacher-attendance.monthly', $filters + ['date' => '2026-11-13']))
            ->assertOk()->assertViewHas('groups', fn ($groups) => $groups->has('English'))->assertSee('13 Nov 2026');
        $this->getJson(route('teacher-attendance.monthly', ['date' => 'invalid']))->assertUnprocessable();
    }

    public function test_monthly_single_session_teacher_has_one_row(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Chinese', 'name' => 'Chan Sothea']);
        \App\Models\SchoolClass::create(['name' => 'Chinese evening', 'section' => 'A', 'session' => 'Evening', 'teacher_id' => $teacher->id]);
        $this->actingAs($admin)->get(route('teacher-attendance.monthly', ['month' => '2026-11']))
            ->assertOk()->assertDontSee('Daily summary')
            ->assertViewHas('groups', function ($groups) use ($teacher) {
                $rows = $groups->get('Chinese');
                return $rows->count() === 1 && $rows->first()['teacher']->id === $teacher->id
                    && $rows->first()['session'] === 'Evening';
            });
    }

    public function test_monthly_grid_shows_the_planned_evening_start_before_any_scan(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer', 'teacher_session_programs' => [
            'evening_1' => ['program' => 'English', 'attendance_starts_on' => '2026-12-07'],
        ]]);
        \App\Models\TeacherAttendance::create(['teacher_id' => $teacher->id, 'date' => '2026-12-04',
            'program' => 'Khmer', 'status' => 'present', 'recorded_by' => $admin->id]);

        $this->actingAs($admin)->get(route('teacher-attendance.monthly', ['month' => '2026-12', 'session' => 'Evening']))
            ->assertOk()->assertSee('Starts 07 Dec 2026')->assertSee('First day of this session')
            ->assertSee('Before session start')->assertDontSee('Administrator daily mark');
    }

    public function test_monthly_two_session_teacher_has_two_rows(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer']);
        foreach (['Morning', 'Afternoon'] as $session) {
            SchoolClass::create(['name' => $session.' class', 'section' => 'A', 'session' => $session, 'teacher_id' => $teacher->id]);
        }

        $this->actingAs($admin)->get(route('teacher-attendance.monthly', ['month' => '2026-11']))
            ->assertOk()->assertDontSee('Daily summary')
            ->assertViewHas('groups', fn ($groups) => $groups['Khmer']->pluck('session')->all() === ['Morning', 'Afternoon']);
    }

    public function test_monthly_rosters_show_all_matching_teachers_in_each_program(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        foreach (range(1, 9) as $number) {
            $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer', 'name' => 'Roster Teacher '.$number]);
            foreach (['Morning', 'Afternoon'] as $session) {
                SchoolClass::create(['name' => $session.' class', 'section' => 'A', 'session' => $session, 'teacher_id' => $teacher->id]);
            }
        }
        foreach (range(1, 16) as $number) {
            User::factory()->create(['role' => 'teacher', 'program' => 'Chinese', 'name' => sprintf('Chinese Teacher %02d', $number)]);
        }

        $url = ['month' => '2026-11'];
        $this->actingAs($admin)->get(route('teacher-attendance.monthly', $url))
            ->assertOk()->assertSee(['16 teachers', '9 teachers', 'Chinese Teacher 16', 'Roster Teacher 9', 'Print full report'])
            ->assertViewHas('groups', fn ($groups) => $groups['Chinese']->count() === 16 && $groups['Khmer']->count() === 18);
        $this->get(route('teacher-attendance.monthly', $url + ['program' => 'Chinese', 'page_chinese' => 2]))
            ->assertOk()->assertSee(['Chinese Teacher 01', 'Chinese Teacher 16'])->assertDontSee('Roster Teacher 9');
        $this->get(route('teacher-attendance.monthly', $url + ['print' => 1]))
            ->assertOk()->assertSee(['Chinese Teacher 16', 'Roster Teacher 9']);
    }

    public function test_monthly_grid_shows_program_and_three_separate_sessions(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 10));
        $teacher = $this->teacher();
        app(TeacherScanAttendance::class)->scan($teacher);
        $admin = User::factory()->create(['role' => 'administrator']);
        $this->actingAs($admin)->get(route('teacher-attendance.monthly', ['month' => '2026-11']))
            ->assertOk()->assertSee($teacher->name)->assertSee('Khmer')->assertSee('<td>3</td><td>Morning</td>', false)->assertDontSee('Morning, Afternoon, Evening')
            ->assertSee('Scanned 07:10')->assertSee('Afternoon · Not recorded')->assertSee('Evening · Not recorded');
        $this->get(route('teacher-attendance.monthly', ['month' => 'bad']))->assertSessionHasErrors('month');
        $this->actingAs(User::factory()->create(['role' => 'teacher']))
            ->get(route('teacher-attendance.monthly', ['month' => '2026-11']))->assertOk()->assertDontSee($teacher->name);
        $this->actingAs(User::factory()->create(['role' => 'student']))
            ->get(route('teacher-attendance.monthly'))->assertForbidden();
    }

    public function test_monthly_cells_show_actual_arrival_and_minutes_late_without_inventing_admin_scan_times(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 23));
        $teacher = $this->teacher();
        app(TeacherScanAttendance::class)->scan($teacher);
        $admin = User::factory()->create(['role' => 'administrator']);
        $url = route('teacher-attendance.monthly', ['month' => '2026-11', 'session' => 'Morning']);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('In 07:23')->assertSee('23 min late');
        $this->travelTo(now()->setTime(7, 45));
        app(TeacherScanAttendance::class)->scan($teacher);
        $this->get($url)->assertSee('In 07:23')->assertSee('23 min late')->assertDontSee('In 07:45');
        $this->travelTo(now()->addWeek()->setTime(7, 0));
        app(TeacherScanAttendance::class)->scan($teacher);
        $this->get($url)->assertSee('In 07:00');
        \App\Models\TeacherAttendance::create(['teacher_id' => $teacher->id, 'date' => '2026-11-12',
            'program' => 'Khmer', 'status' => 'late', 'recorded_by' => $admin->id]);
        $this->get($url)->assertOk()->assertDontSee('0 min late');
    }

    public function test_monthly_scan_out_remains_visible_after_an_administrator_overrides_status(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 23));
        $teacher = $this->teacher();
        $service = app(TeacherScanAttendance::class);
        $service->scan($teacher);
        $admin = User::factory()->create(['role' => 'administrator']);
        $url = route('teacher-attendance.monthly', ['month' => '2026-11', 'session' => 'Morning']);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('Not scanned')->assertDontSee('Out 11:30');
        $this->travelTo(now()->setTime(11, 30));
        $service->checkout($teacher, []);
        \App\Models\TeacherAttendance::where('teacher_id', $teacher->id)->update([
            'status' => 'excused', 'recorded_by' => $admin->id,
        ]);
        $this->get($url)->assertOk()->assertSee('In 07:23')->assertSee('Out 11:30')
            ->assertSee('23 min late')->assertSee('Administrator daily mark')
            ->assertSee('mark-excused')->assertDontSee('Out <span>Not scanned</span>', false);
    }

    public function test_manual_present_and_late_marks_show_scan_out_ticks_without_scan_times(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'English']);
        $mark = \App\Models\TeacherAttendance::create(['teacher_id' => $teacher->id, 'date' => today(),
            'program' => 'English', 'status' => 'present', 'recorded_by' => $admin->id]);
        foreach (['present', 'late', 'absent', 'excused'] as $status) {
            $mark->update(['status' => $status]);
            $response = $this->actingAs($admin)->get(route('teacher-attendance.monthly'))->assertOk();
            if (in_array($status, ['present', 'late'])) {
                $response->assertSee('scan-out-complete')->assertSee('no scan time recorded')
                    ->assertSee('<span class="attendance-out-symbol" aria-hidden="true">✓</span>', false);
            } else {
                $response->assertDontSee('scan-out-complete');
            }
        }
        $this->assertDatabaseCount('teacher_session_attendances', 0);
    }

    public function test_monthly_scan_out_changes_from_pending_to_missing_and_complete(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 0));
        $teacher = $this->teacher();
        $service = app(TeacherScanAttendance::class);
        $service->scan($teacher);
        $admin = User::factory()->create(['role' => 'administrator']);
        $url = route('teacher-attendance.monthly', ['month' => '2026-11']);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('Scan in')->assertSee('Scan out')
            ->assertDontSee('scan-out-missing')->assertDontSee('scan-out-complete')
            ->assertDontSee('$allCheckedOut')->assertDontSee('@else')
            ->assertSee('<span class="attendance-out-symbol" aria-hidden="true">—</span>', false);
        $this->travelTo(now()->setTime(11, 31));
        $this->get($url)->assertOk()->assertSee('scan-out-missing')->assertSee('Missing scan-out');
        $service->checkout($teacher, []);
        $this->get($url)->assertOk()->assertSee('scan-out-complete')->assertSee('Out 11:31')
            ->assertDontSee('scan-out-missing');
    }

    public function test_monthly_status_buttons_filter_effective_session_marks(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 0));
        $teacher = $this->teacher();
        app(TeacherScanAttendance::class)->scan($teacher);
        $admin = User::factory()->create(['role' => 'administrator']);
        foreach (['present', 'absent', 'late', 'excused'] as $status) {
            \App\Models\TeacherAttendance::updateOrCreate(['teacher_id' => $teacher->id, 'date' => today()],
                ['program' => 'Khmer', 'status' => $status, 'recorded_by' => $admin->id]);
            $this->actingAs($admin)->get(route('teacher-attendance.monthly', [
                'month' => '2026-11', 'program' => 'Khmer', 'session' => 'Morning', 'status' => $status,
            ]))->assertOk()->assertSee('All statuses')->assertViewHas('groups', fn ($groups) => $groups->flatten(1)->count() === 1);
            $other = $status === 'present' ? 'absent' : 'present';
            $this->get(route('teacher-attendance.monthly', ['month' => '2026-11', 'session' => 'Morning', 'status' => $other]))
                ->assertOk()->assertViewHas('groups', fn ($groups) => $groups->isEmpty());
        }
        $this->getJson(route('teacher-attendance.monthly', ['status' => 'invalid']))->assertUnprocessable();
    }

    public function test_monthly_daily_summary_uses_the_same_administrator_marks_as_the_overview(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Khmer']);
        \App\Models\TeacherAttendance::create(['teacher_id' => $teacher->id, 'date' => today(), 'program' => 'Khmer', 'status' => 'excused', 'recorded_by' => $admin->id]);
        $this->actingAs($admin)->get(route('teacher-attendance.monthly'))
            ->assertOk()->assertSee($teacher->name)->assertSee('Daily summary')
            ->assertSee('Daily summary · excused')->assertSee('mark-excused');
    }

    public function test_monthly_session_honors_admin_marks_like_the_overview_without_claiming_a_scan(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(19, 0));
        $teacher = $this->teacher();
        $admin = User::factory()->create(['role' => 'administrator']);
        \App\Models\TeacherAttendance::create(['teacher_id' => $teacher->id, 'date' => today(), 'program' => 'Khmer', 'status' => 'present', 'recorded_by' => $admin->id]);
        app(TeacherScanAttendance::class)->refreshDate(today()->toDateString());
        $this->actingAs($admin)->get(route('teacher-attendance.monthly', ['month' => '2026-11', 'session' => 'Evening']))
            ->assertOk()->assertSee('Evening · present · Administrator daily mark')->assertDontSee('>Admin</small>', false);
        $this->assertDatabaseHas('teacher_session_attendances', ['teacher_id' => $teacher->id, 'session' => 'Evening', 'status' => 'absent', 'scanned_at' => null]);
    }

    public function test_dashboard_administrator_can_record_in_and_out_without_overwriting_times(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 0));
        $teacher = $this->teacher();
        $admin = User::factory()->create(['role' => 'administrator']);
        $in = route('dashboard.teacher-attendance.bulk', 'scan-in');
        $out = route('dashboard.teacher-attendance.bulk', 'scan-out');
        $this->actingAs($teacher)->post($in)->assertForbidden();
        $this->post($out)->assertForbidden();
        $this->actingAs($admin)->post($out, ['session' => 'Morning'])->assertRedirect();
        $this->assertDatabaseCount('teacher_session_attendances', 0);
        $this->post($in, ['session' => 'Morning'])->assertRedirect();
        $record = \App\Models\TeacherSessionAttendance::where('teacher_id', $teacher->id)->firstOrFail();
        $this->assertSame('07:00', $record->scanned_at->format('H:i'));
        $this->assertSame('present', $record->status);
        $this->assertNull($record->checked_out_at);
        $this->travelTo(now()->setTime(7, 30));
        $this->post($in, ['session' => 'Morning'])->assertRedirect();
        $this->post($out, ['session' => 'Morning'])->assertRedirect();
        $this->assertSame('07:00', $record->fresh()->scanned_at->format('H:i'));
        $this->assertNull($record->fresh()->checked_out_at);
        $this->travelTo(now()->setTime(11, 31));
        $this->post($out, ['session' => 'Afternoon'])->assertRedirect();
        $this->assertNull($record->fresh()->checked_out_at);
        $this->post($out, ['session' => 'Morning'])->assertRedirect();
        $this->assertSame('11:31', $record->fresh()->checked_out_at->format('H:i'));
        $this->travelTo(now()->setTime(11, 45));
        $this->post($out, ['session' => 'Morning'])->assertRedirect();
        $this->assertSame('11:31', $record->fresh()->checked_out_at->format('H:i'));
    }

    private function teacher(): User
    {
        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active', 'program' => 'Khmer']);
        foreach (['Morning' => ['07:00', '11:00'], 'Afternoon' => ['13:00', '16:00'], 'Evening' => ['16:30', '18:30']] as $session => [$start, $end]) {
            $class = SchoolClass::create(['name' => $session, 'section' => 'A', 'program' => 'Khmer', 'session' => $session]);
            $subject = Subject::create(['name' => $session, 'code' => $session, 'school_class_id' => $class->id, 'teacher_id' => $teacher->id]);
            Schedule::create(['subject_id' => $subject->id, 'day' => 'Wednesday', 'starts_at' => $start, 'ends_at' => $end, 'room' => 'A']);
        }
        return $teacher;
    }

    public function test_checkout_requires_verified_location_arrival_and_session_end_and_is_idempotent(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 0));
        $teacher = $this->teacher();
        $admin = User::factory()->create(['role' => 'administrator']);
        $location = SchoolLocation::create(['name' => 'Campus', 'latitude' => 11.6, 'longitude' => 104.94,
            'radius_meters' => 100, 'is_active' => true, 'created_by' => $admin->id]);
        \App\Models\AttendanceSessionSetting::create(['session' => 'Morning', 'starts_at' => '07:00', 'ends_at' => '11:30', 'grace_minutes' => 10]);
        $payload = fn ($action) => ['action' => $action, 'latitude' => 11.6, 'longitude' => 104.94,
            'accuracy' => 10, 'sampled_at' => now()->toIso8601String()];
        $this->actingAs($teacher)->get(route('dashboard'))->assertOk()->assertSee('Start work scan')->assertDontSee('data-finish-work', false);
        $this->postJson(route('school.map.scan'), $payload('check_out'))->assertUnprocessable()->assertJsonPath('success', false);
        $this->postJson(route('school.map.scan'), $payload('check_in'))->assertOk()->assertJsonPath('status', 'present');
        $this->travelTo(now()->setTime(11, 29));
        $this->postJson(route('school.map.scan'), $payload('check_out'))->assertUnprocessable();
        $this->travelTo(now()->setTime(11, 30));
        $this->postJson(route('school.map.scan'), array_replace($payload('check_out'), ['latitude' => 0]))->assertUnprocessable();
        $this->assertDatabaseMissing('teacher_session_attendances', ['teacher_id' => $teacher->id, 'checked_out_at' => now()]);
        $stamp = now()->toIso8601String();
        $this->postJson(route('school.map.scan'), $payload('check_out'))->assertOk()
            ->assertJsonPath('action', 'check_out')->assertJsonPath('scanned_at', $stamp)->assertJsonPath('status', 'present');
        $this->travelTo(now()->addMinutes(5));
        $this->postJson(route('school.map.scan'), $payload('check_out'))->assertOk()->assertJsonPath('scanned_at', $stamp)
            ->assertJsonPath('already_scanned', true)->assertJsonPath('encouragement', 'You already scanned.');
        $this->postJson(route('school.map.scan'), $payload('check_out'))->assertOk()->assertJsonPath('scanned_at', $stamp)
            ->assertJsonPath('encouragement', 'You already scanned.');
        $record = \App\Models\TeacherSessionAttendance::where('teacher_id', $teacher->id)->where('session', 'Morning')->firstOrFail();
        $this->assertSame('07:00', $record->scanned_at->format('H:i'));
        $this->assertSame('11:30', $record->checked_out_at->format('H:i'));
        $this->assertSame($location->id, $record->checkout_location_id);
        $this->assertDatabaseCount('school_location_check_ins', 1);
        $this->actingAs($admin)->get(route('teacher-attendance.monthly'))->assertOk()->assertSee('Out 11:30');
    }

    public function test_single_work_scan_switches_at_session_end_and_resets_for_next_session(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 0));
        $teacher = $this->teacher();
        $this->actingAs($teacher)->getJson(route('school.map.scan-state'))->assertOk()
            ->assertJsonPath('action', 'check_in')->assertJsonPath('label', 'Start work scan');
        app(TeacherScanAttendance::class)->scan($teacher);
        $this->travelTo(now()->setTime(10, 59));
        $this->getJson(route('school.map.scan-state'))->assertJsonPath('action', 'check_in');
        $this->travelTo(now()->setTime(11, 0));
        $this->getJson(route('school.map.scan-state'))->assertJsonPath('action', 'check_out')
            ->assertJsonPath('label', 'Finish work scan');
        app(TeacherScanAttendance::class)->checkout($teacher, []);
        $this->getJson(route('school.map.scan-state'))->assertJsonPath('action', 'check_out')
            ->assertJsonPath('label', 'Work finished')->assertJsonPath('finished', true);
        $this->travelTo(now()->setTime(13, 0));
        $this->getJson(route('school.map.scan-state'))->assertJsonPath('action', 'check_in');
        $this->travelTo(now()->addDay()->setTime(7, 0));
        $this->getJson(route('school.map.scan-state'))->assertJsonPath('action', 'check_in');
        $this->actingAs(User::factory()->create(['role' => 'student']))
            ->getJson(route('school.map.scan-state'))->assertForbidden();
    }

    public function test_weekend_scan_uses_the_same_finish_states_as_weekdays(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(7, 0));
        $teacher = $this->teacher();
        Schedule::query()->where('teacher_id', $teacher->id)->where('day', 'Wednesday')->update(['day' => 'Sunday']);
        $service = app(TeacherScanAttendance::class);
        $url = route('school.map.scan-state');

        $this->actingAs($teacher)->getJson($url)->assertJsonPath('label', 'Start work scan');
        $this->assertTrue($service->scan($teacher)['success']);
        $dutyEnd = $service->sessions($teacher, today()->toDateString())->get('Morning')['end'];
        $this->travelTo($dutyEnd->copy()->addMinute());
        $this->getJson($url)->assertJsonPath('label', 'Finish work scan')->assertJsonPath('finished', false);
        $checkout = $service->checkout($teacher, []);
        $this->assertTrue($checkout['success']);
        $this->assertSame($dutyEnd->toIso8601String(), $checkout['scheduled_end']);
        $this->assertSame(now()->toIso8601String(), $checkout['scanned_at']);
        $this->getJson($url)->assertJsonPath('label', 'Work finished')->assertJsonPath('finished', true);
    }

    public function test_weekday_evening_slots_and_weekend_cutoffs_are_configured_separately(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(17, 35));
        $admin = User::factory()->create(['role' => 'administrator']);
        $teacher = User::factory()->create(['role' => 'teacher', 'program' => 'Chinese']);
        $evening = SchoolClass::create(['name' => 'Grade 3', 'section' => 'A', 'program' => 'Chinese', 'session' => 'Evening']);
        $morning = SchoolClass::create(['name' => 'Grade 4', 'section' => 'A', 'program' => 'Khmer', 'session' => 'Morning']);
        foreach ([['17:30', '18:30'], ['18:30', '19:30']] as [$start, $end]) {
            Schedule::withoutEvents(fn () => Schedule::create([
                'teacher_id' => $teacher->id, 'school_class_id' => $evening->id, 'day' => 'Wednesday',
                'starts_at' => $start, 'ends_at' => $end, 'room' => 'E01',
            ]));
        }
        Schedule::withoutEvents(fn () => Schedule::create([
            'teacher_id' => $teacher->id, 'school_class_id' => $morning->id,
            'day' => 'Saturday', 'starts_at' => '07:00', 'ends_at' => '11:00', 'room' => 'A01',
        ]));
        $this->actingAs($admin)->get(route('attendance-settings.edit'))->assertOk()
            ->assertSee(['Weekday', 'Weekend', 'Evening 1', 'Evening 2']);
        $save = function (string $schedule, array $times) {
            $sessions = [];
            foreach (\App\Models\AttendanceSessionSetting::workSessions($schedule) as $session) {
                [$start, $end, $grace] = $times[$session] ?? [null, null, 10];
                $sessions[$session] = ['starts_at' => $start, 'ends_at' => $end, 'grace_minutes' => $grace];
            }
            $this->put(route('attendance-settings.update'), compact('schedule', 'sessions'))
                ->assertRedirect()->assertSessionHasNoErrors();
        };
        $save('weekday', ['Morning' => ['06:40', '11:00', 10], 'Evening 1' => ['17:30', '18:30', 10], 'Evening 2' => ['18:30', '19:30', 0]]);
        $save('weekend', ['Morning' => ['07:30', '11:15', 5]]);
        $service = app(TeacherScanAttendance::class);
        $this->assertSame('Evening 1', $service->scan($teacher)['session']);
        $this->travelTo(now()->setTime(18, 30));
        $this->assertSame('check_out', $service->scanState($teacher)['action']);
        $this->assertSame('Evening 1', $service->checkout($teacher, [])['session']);
        $this->travelTo(now()->addMinute());
        $scan = $service->scan($teacher);
        $this->assertSame('Evening 2', $scan['session']);
        $this->assertSame('late', $scan['status']);
        $this->travelTo(now()->setDate(2026, 11, 14)->setTime(7, 36));
        $scan = $service->scan($teacher);
        $this->assertSame('Morning', $scan['session']);
        $this->assertSame('late', $scan['status']);
        $this->assertSame('07:30', \Carbon\Carbon::parse($scan['scheduled_start'])->format('H:i'));
        $this->get(route('teacher-attendance.monthly', ['month' => '2026-11', 'session' => 'Evening']))
            ->assertOk()->assertSee(['Evening 1', 'Evening 2', 'In 17:35', 'Out 18:30', 'In 18:31']);
    }

    public function test_administrator_can_configure_each_session_and_other_roles_cannot(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $sessions = [];
        foreach (['Morning' => '07:15', 'Afternoon' => '13:15', 'Evening' => '16:45'] as $session => $start) {
            $sessions[$session] = ['starts_at' => $start, 'ends_at' => null, 'grace_minutes' => 0];
        }
        $this->actingAs($admin)->get(route('attendance-settings.edit'))->assertOk()->assertSee('Work start time');
        $this->put(route('attendance-settings.update'), ['sessions' => $sessions])->assertRedirect(route('attendance-settings.edit'));
        $this->assertDatabaseHas('attendance_session_settings', ['session' => 'Morning', 'starts_at' => '07:15', 'grace_minutes' => 0]);
        $sessions['Morning']['ends_at'] = '11:30';
        $this->put(route('attendance-settings.update'), ['sessions' => $sessions])->assertRedirect();
        $this->assertDatabaseHas('attendance_session_settings', ['session' => 'Morning', 'ends_at' => '11:30']);
        $sessions['Morning']['ends_at'] = '06:00';
        $this->putJson(route('attendance-settings.update'), ['sessions' => $sessions])->assertUnprocessable();
        $sessions['Morning']['starts_at'] = '25:15';
        $this->putJson(route('attendance-settings.update'), ['sessions' => $sessions])->assertUnprocessable();
        foreach (['teacher', 'student', 'parent'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get(route('attendance-settings.edit'))->assertForbidden();
            $this->putJson(route('attendance-settings.update'), ['sessions' => $sessions])->assertForbidden();
        }
    }

    public function test_custom_cutoffs_apply_per_session_and_preserve_first_scan_timing(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 15));
        $teacher = $this->teacher();
        foreach (['Morning' => '07:15', 'Afternoon' => '13:15', 'Evening' => '16:45'] as $session => $start) {
            \App\Models\AttendanceSessionSetting::create(['session' => $session, 'starts_at' => $start, 'grace_minutes' => 0]);
        }
        $service = app(TeacherScanAttendance::class);
        $this->assertSame('present', $service->scan($teacher)['status']);
        $this->travelTo(now()->setTime(13, 16));
        $scan = $service->scan($teacher);
        $this->assertSame('Afternoon', $scan['session']);
        $this->assertSame('late', $scan['status']);
        $this->assertSame(1, $scan['late_minutes']);
        \App\Models\AttendanceSessionSetting::where('session', 'Afternoon')->update(['starts_at' => '13:30']);
        $this->assertSame(1, $service->scan($teacher)['late_minutes']);
        $this->travelTo(now()->setTime(16, 45, 1));
        $this->assertSame('late', $service->scan($teacher)['status']);
    }

    public function test_ten_minute_boundary_and_first_scan_are_preserved_for_every_session(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 10));
        $teacher = $this->teacher();
        $service = app(TeacherScanAttendance::class);
        $this->assertSame('present', $service->scan($teacher)['status']);
        $this->travelTo(now()->setTime(7, 11));
        $this->assertSame('present', $service->scan($teacher)['status']);
        $this->travelTo(now()->setTime(13, 10, 1));
        $this->assertSame('late', $service->scan($teacher)['status']);
        $this->travelTo(now()->setTime(16, 39));
        $this->assertSame('present', $service->scan($teacher)['status']);
        $this->assertDatabaseCount('teacher_session_attendances', 3);
        $this->assertDatabaseHas('teacher_attendances', ['teacher_id' => $teacher->id, 'status' => 'late']);
    }

    public function test_missing_scan_is_absent_only_after_grace_and_can_be_replaced_by_late_scan(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 10));
        $teacher = $this->teacher();
        $service = app(TeacherScanAttendance::class);
        $service->refreshDate('2026-11-11');
        $this->assertDatabaseCount('teacher_session_attendances', 0);
        $this->travelTo(now()->setTime(7, 10, 1));
        $this->artisan('attendance:refresh-teachers')->assertSuccessful();
        $this->assertDatabaseHas('teacher_session_attendances', ['teacher_id' => $teacher->id, 'session' => 'Morning', 'status' => 'absent']);
        $this->assertSame('late', $service->scan($teacher)['status']);
        $this->travelTo(now()->setTime(13, 11));
        $service->refreshDate('2026-11-11');
        $this->assertDatabaseHas('teacher_session_attendances', ['teacher_id' => $teacher->id, 'session' => 'Afternoon', 'status' => 'absent']);
        $this->assertDatabaseMissing('teacher_session_attendances', ['session' => 'Evening']);
    }

    public function test_after_hours_scan_returns_a_distinct_session_notice_without_recording_attendance(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(22, 0));
        $teacher = $this->teacher();
        $result = app(TeacherScanAttendance::class)->scan($teacher);
        $this->assertFalse($result['success']);
        $this->assertSame('outside_session', $result['reason']);
        $this->assertDatabaseCount('teacher_session_attendances', 0);
    }

    public function test_session_messages_follow_live_cutoff_and_thank_teachers_on_departure(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 0));
        $teacher = $this->teacher();
        $service = app(TeacherScanAttendance::class);
        foreach ([['Morning', 7, 0, 11, 0], ['Afternoon', 13, 0, 16, 0], ['Evening', 16, 30, 18, 30]] as [$session, $hour, $minute, $endHour, $endMinute]) {
            $this->travelTo(now()->setTime($hour, $minute)->subMinute());
            $arrival = $service->scan($teacher);
            $this->assertSame($session, $arrival['session']);
            $this->assertStringContainsString('Good '.strtolower($session), $arrival['encouragement']);
            $this->travelTo(now()->setTime($hour, $minute)->addMinutes(10));
            $this->assertNotNull($service->scan($teacher)['encouragement']);
            $this->travelTo(now()->addSecond());
            $this->assertSame('You already scanned.', $service->scan($teacher)['encouragement']);
            $this->travelTo(now()->setTime($endHour, $endMinute));
            $departure = $service->checkout($teacher, []);
            $this->assertTrue($departure['success']);
            $this->assertStringContainsString('Thank you', $departure['encouragement']);
            $this->assertStringContainsString(strtolower($session), $departure['encouragement']);
        }
    }

    public function test_late_arrival_has_no_motivation_and_custom_allowance_is_respected(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 15));
        $teacher = $this->teacher();
        \App\Models\AttendanceSessionSetting::create(['session' => 'Morning', 'starts_at' => '07:15', 'grace_minutes' => 0]);
        $service = app(TeacherScanAttendance::class);
        $this->assertNotNull($service->scan($teacher)['encouragement']);
        $this->travelTo(now()->addWeek()->addSecond());
        $scan = $service->scan($teacher);
        $this->assertSame('late', $scan['status']);
        $this->assertNull($scan['encouragement']);
    }

    public function test_timecard_highlights_only_arrivals_after_the_configured_allowance(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(6, 50));
        $teacher = $this->teacher();
        \App\Models\AttendanceSessionSetting::create(['session' => 'Morning', 'starts_at' => '06:40', 'grace_minutes' => 10]);
        $service = app(TeacherScanAttendance::class);
        $this->assertSame('present', $service->scan($teacher)['status']);

        $this->travelTo(now()->addWeek()->addMinute());
        $this->assertSame('late', $service->scan($teacher)['status']);
        $this->travelTo(now()->setTime(11, 30));
        $this->assertTrue($service->checkout($teacher, [])['success']);

        $response = $this->actingAs(User::factory()->create(['role' => 'administrator']))
            ->get(route('employee-salaries.teacher-reports', [
                'report' => 'attendance', 'month' => '2026-11', 'teacher' => $teacher->id,
            ]))->assertOk();
        $response->assertSee(['06:50', '06:51', '11:30']);
        $this->assertMatchesRegularExpression('/<time class="attendance-record-late" datetime="[^"]*T06:51:00/', $response->getContent());
        $this->assertSame(1, substr_count($response->getContent(), '<time class="attendance-record-late"'));
    }

    public function test_verified_scan_updates_directory_and_records_each_session_check_in_once(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->setTime(7, 11));
        $teacher = $this->teacher();
        $admin = User::factory()->create(['role' => 'administrator']);
        SchoolLocation::create(['name' => 'School', 'is_active' => true, 'latitude' => 11.6, 'longitude' => 104.94, 'radius_meters' => 100, 'created_by' => $admin->id]);
        $scan = fn () => ['latitude' => 11.6, 'longitude' => 104.94, 'accuracy' => 10, 'sampled_at' => now()->toIso8601String()];
        $originalTime = now()->toIso8601String();
        $this->actingAs($teacher)->postJson(route('school.map.scan'), $scan())->assertOk()->assertJsonPath('status', 'late')->assertJsonPath('session', 'Morning')
            ->assertJsonPath('teacher_name', $teacher->name)->assertJsonPath('scanned_at', $originalTime)
            ->assertJsonPath('late_minutes', 11)->assertJsonPath('location_name', 'School');
        $this->travelTo(now()->setTime(7, 25));
        $this->postJson(route('school.map.scan'), $scan())->assertOk()->assertJsonPath('scanned_at', $originalTime)->assertJsonPath('late_minutes', 11)
            ->assertJsonPath('already_scanned', true)->assertJsonPath('encouragement', 'You already scanned.');
        $this->postJson(route('school.map.scan'), $scan())->assertOk()->assertJsonPath('scanned_at', $originalTime)
            ->assertJsonPath('encouragement', 'You already scanned.');
        $this->assertDatabaseCount('school_location_check_ins', 1);
        $this->travelTo(now()->setTime(13, 5));
        $this->postJson(route('school.map.scan'), $scan())->assertOk()->assertJsonPath('status', 'present')->assertJsonPath('session', 'Afternoon')->assertJsonPath('late_minutes', 0);
        $this->assertDatabaseCount('school_location_check_ins', 2);
        $this->actingAs($admin)->get(route('modules.index', ['module' => 'teachers', 'session' => 'Afternoon']))
            ->assertOk()->assertViewHas('rowAttendance', fn ($records) => $records->get($teacher->id)?->status === 'present');
    }
}
