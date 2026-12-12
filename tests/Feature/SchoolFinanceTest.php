<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramPaymentAlert;
use App\Models\ClassGroup;
use App\Models\Fee;
use App\Models\FeePayment;
use App\Models\FeeStructure;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\SchoolFinanceService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SchoolFinanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_tuition_notices_are_private_and_expire_one_day_after_renewal(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12 10:00:00'));
        ['student' => $student, 'parent' => $parent, 'actor' => $admin] = $this->setupEnrollment();
        $studentUser = User::factory()->create(['role' => 'student']);
        $student->update(['user_id' => $studentUser->id, 'name' => 'Tuition Notice Student']);
        $otherParent = User::factory()->create(['role' => 'parent']);
        $otherStudent = User::factory()->create(['role' => 'student']);
        $preview = route('finance.student-payment', ['student' => $student->id]);
        $store = route('finance.student-payment.store', $student);
        $notices = route('school.tuition.announcements');
        $schoolAnnouncements = route('school.days-off.announcements', ['dashboard' => 1, 'tuition_due' => 1]);

        $renew = function () use ($admin, $preview, $store) {
            $quote = $this->actingAs($admin)->get($preview)->assertOk()->viewData('quote');
            $this->postJson($store, [
                'months' => 1, 'fingerprint' => $quote['fingerprint'], 'method' => 'cash',
                'confirmed' => 1, 'request_key' => (string) Str::uuid(),
            ])->assertOk();
        };

        $renew();
        $this->actingAs($studentUser)->get($notices)->assertOk()->assertDontSee('School fee due');
        $this->get($schoolAnnouncements)->assertOk()->assertDontSee('School fee due');

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-02-10 10:00:00'));
        $this->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['School Announcements', 'School fee due today', 'Tuition Notice Student', '10 Feb 2026', '0 days'])
            ->assertDontSee('id="school-announcement-heading"', false);
        $this->get($schoolAnnouncements)->assertOk()->assertSee(['School fee due today', '0 days'])
            ->assertDontSee('id="school-announcement-heading"', false);
        $this->actingAs($parent)->get('/school/announcements')->assertOk()
            ->assertSee(['School fee due today', 'Tuition Notice Student']);
        $this->actingAs($otherParent)->get($notices.'?student='.$student->id)->assertOk()->assertDontSee('Tuition Notice Student');
        $this->actingAs($otherStudent)->get($notices.'?student='.$student->id)->assertOk()->assertDontSee('Tuition Notice Student');
        $this->actingAs($admin)->get($notices)->assertForbidden();

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-02-12 10:00:00'));
        $this->actingAs($studentUser)->get(route('dashboard'))->assertOk()->assertSeeInOrder(['School Announcement', 'School fee overdue']);
        $this->actingAs($parent)->get($notices)->assertOk()->assertSee('School fee overdue');
        $renew();
        $this->actingAs($studentUser)->get(route('dashboard'))->assertOk()
            ->assertSeeInOrder(['School Announcements', 'School fee paid', 'Thank you for paying your school fee!'])
            ->assertDontSee('School fee overdue');
        $this->get($schoolAnnouncements)->assertOk()
            ->assertSee('Thank you for paying your school fee!')->assertDontSee('School fee overdue');
        foreach ([$studentUser, $parent] as $user) {
            $this->actingAs($user)->get($notices)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertSee(['School fee paid', 'Paid on 12 Feb 2026', 'Next payment due 10 Mar 2026'])
                ->assertDontSee('School fee overdue');
        }
        $this->travel(23)->hours();
        $this->get($notices)->assertOk()->assertSee('School fee paid');
        $this->actingAs($studentUser)->get($schoolAnnouncements)->assertOk()->assertSee('Thank you for paying your school fee!');
        $this->travel(1)->hour();
        $this->get($notices)->assertOk()->assertDontSee('School fee paid');
        $this->get($schoolAnnouncements)->assertOk()->assertDontSee('Thank you for paying your school fee!');
    }

    public function test_invoice_search_matches_parent_or_student_name_prefixes(): void
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $parent = User::factory()->create(['name' => 'Sara Guardian', 'role' => 'parent']);
        foreach ([
            ['Sara Wilson', null],
            ['Child of Guardian', $parent->id],
            ['Unrelated Alisara', null],
        ] as [$name, $parentId]) {
            $student = Student::factory()->create(['name' => $name, 'parent_id' => $parentId]);
            $student->fees()->create(['description' => 'Tuition', 'amount' => '10.00', 'paid' => '0.00', 'due_date' => today()]);
        }

        $this->actingAs($admin)->get(route('finance.index', ['search' => 'sara']))
            ->assertOk()->assertSee(['Sara Wilson', 'Child of Guardian'])->assertDontSee('Unrelated Alisara')
            ->assertViewHas('fees', fn ($fees) => $fees->total() === 2);
    }

    public function test_student_search_filters_by_combined_invoice_status(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12'));
        $e = $this->setupEnrollment();
        $this->actingAs($e['actor']);
        $check = function (string $status, bool $matches = true) use ($e) {
            $this->get(route('finance.student-payment', ['payment_status' => $status, 'program' => 'Khmer']), ['X-Requested-With' => 'XMLHttpRequest'])
                ->assertOk()->assertViewHas('students', fn ($students) => $students->contains('id', $e['student']->id) === $matches);
        };
        $check('no_invoices');
        $fee = Fee::create(['student_id' => $e['student']->id, 'description' => 'Tuition', 'amount' => '80.00', 'paid' => '0.00', 'due_date' => today()]);
        $check('no_invoices', false);
        $check('unpaid');
        $fee->update(['paid' => '40.00']);
        $check('partially_paid');
        $check('paid', false);
        $fee->update(['paid' => '80.00']);
        $check('paid');
        $fee->update(['amount' => '0.00', 'paid' => '0.00']);
        $check('waived');
    }

    public function test_fee_search_matches_program_grade_and_session_on_one_enrollment(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12'));
        $e = $this->setupEnrollment();
        $other = SchoolClass::create(['name' => 'Grade 7', 'program' => 'English', 'section' => 'B', 'session' => 'Afternoon']);
        $e['student']->studyClasses()->attach($other);
        $url = route('finance.student-payment');
        $this->actingAs($e['actor'])->get($url.'?program=Khmer&grade=8&session=Morning')
            ->assertOk()->assertSee(['All programs', 'All grades', 'All sessions', $e['student']->student_number]);
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->get($url.'?program=Khmer&session=Afternoon', $headers)
            ->assertOk()->assertSee('No matching active students.');
        $this->get($url.'?program=English&grade=7&session=Afternoon', $headers)
            ->assertOk()->assertSee($e['student']->student_number);
        $this->get($url.'?program=English&grade=8', $headers)
            ->assertOk()->assertSee('No matching active students.');
    }

    public function test_student_tuition_search_and_checkout_extend_every_program_without_duplicate_months(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12'));
        $khmer = $this->setupEnrollment();
        $english = $this->setupEnrollment('English');
        $student = $khmer['student'];
        $student->update(['name' => 'Amara Student']);
        $student->studyClasses()->attach($english['class']->id, ['class_group_id' => $english['group']->id]);
        $english['student']->update(['name' => 'Som Amara']);

        $url = route('finance.student-payment', ['student' => $student->id]);
        $countdown = route('finance.payment-countdown');
        $this->actingAs($khmer['parent'])->get($countdown)->assertForbidden();
        $this->get($url)->assertForbidden();
        $this->actingAs($khmer['actor'])->get(route('finance.student-payment', ['search' => 'A']), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee(['Amara Student', 'Khmer', 'English', 'Morning'])->assertDontSee('Som Amara');
        $this->get($url.'&months=12')->assertOk()
            ->assertViewHas('quote', fn ($quote) => $quote['totals'] === ['USD' => 78000]);

        $store = route('finance.student-payment.store', $student);
        $oneMonth = $this->get($url)->assertOk()->viewData('quote');
        $requestKey = (string) \Illuminate\Support\Str::uuid();
        $submission = ['months' => 1, 'fingerprint' => $oneMonth['fingerprint'], 'method' => 'cash',
            'confirmed' => 1, 'request_key' => $requestKey];
        $confirmation = $this->postJson($store, $submission)->assertOk()
            ->assertJsonPath('next', $url.'#student-payment-invoice')
            ->assertJsonPath('amounts.0.amount', '65.00')->assertJsonPath('amounts.0.currency', 'USD')
            ->assertJsonPath('receipt', fn ($receipt) => is_string($receipt) && $receipt !== '')
            ->json();
        $this->postJson($store, $submission)->assertOk()->assertExactJson($confirmation);
        $this->assertDatabaseCount('fee_payments', 2);
        $this->get($url)->assertOk()->assertSee(['Payment Recorded', 'Paid in Full', 'Open invoice', 'View receipt', '65.00']);
        $this->get($countdown)->assertOk()
            ->assertSeeInOrder(['Amara Student', '10 Feb 2026', '29 days', 'Amara Student', '29 days', 'Som Amara', 'No recorded coverage'])
            ->assertSee(['text-bg-success', 'Next Due: 10 Feb 2026', 'All Statuses', 'All Grades', 'Grade 8']);
        $this->get(route('finance.payment-countdown', ['status' => 'unrecorded']))
            ->assertOk()->assertSee('Som Amara')->assertDontSee('Amara Student');
        foreach (['Amara Student', $student->student_number] as $search) {
            $this->get(route('finance.payment-countdown', ['search' => $search, 'program' => 'English', 'session' => 'Morning']))
                ->assertOk()->assertViewHas('programs', fn ($rows) => $rows->count() === 1
                    && $rows->first()['student']->is($student) && $rows->first()['program'] === 'English');
        }
        $this->get(route('finance.payment-countdown', ['program' => 'English', 'session' => 'Evening']))
            ->assertOk()->assertViewHas('programs', fn ($rows) => $rows->isEmpty());
        $this->get(route('finance.payment-countdown', ['search' => $student->student_number, 'program' => 'English', 'grade' => 8, 'session' => 'Morning']),
            ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee(['Amara Student', 'English', 'Grade 8', 'Morning', '29 days'])
            ->assertDontSee('Som Amara')->assertDontSee('<form', false);
        $this->get(route('finance.payment-countdown', ['grade' => 9]))
            ->assertOk()->assertViewHas('programs', fn ($rows) => $rows->isEmpty());
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-31'));
        $this->get($countdown)->assertOk()->assertSee(['text-bg-warning', '10 days']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-02-05'));
        $this->get($countdown)->assertOk()->assertSee(['text-bg-danger', '5 days']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12'));
        $recorded = FeePayment::orderBy('id')->get();
        $this->assertSame($requestKey, $recorded->first()->receipt_group);
        $this->assertSame($recorded->first()->receipt_group, $recorded->last()->receipt_group);
        $combinedReceipt = route('finance.receipt', $recorded->first());
        $this->get(route('finance.receipt', $recorded->last()))->assertRedirect($combinedReceipt);
        $this->get($combinedReceipt)->assertOk()->assertSee(['Combined Tuition Receipt', 'Khmer Grade 8 tuition', 'English Grade 8 tuition', '65.00 USD', 'Invoice due date', '10 Jan 2026']);
        $this->get($url.'&months=12', ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('<details class="alert alert-warning', false)
            ->assertSee('January 2027')->assertSee('No active, approved rate available today')
            ->assertSee('Edit tuition for Khmer level 8')->assertDontSee('data-payment-record', false);

        $sixMonthsUrl = $url.'&months=6';
        $sixMonths = $this->get($sixMonthsUrl)->assertOk()->viewData('quote');
        $this->assertSame(['USD' => 39000], $sixMonths['totals']);
        foreach ($sixMonths['rows'] as $row) {
            $this->assertSame(['2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07'], $row['dates']);
        }
        $payload = ['months' => 6, 'fingerprint' => $sixMonths['fingerprint'], 'method' => 'cash', 'confirmed' => 1];
        $this->post($store, $payload)->assertRedirect($url)->assertSessionHasNoErrors();
        $this->from($sixMonthsUrl)->post($store, $payload)->assertSessionHasErrors('finance');
        $this->assertDatabaseCount('invoice_periods', 14);
        $this->assertDatabaseCount('fee_payments', 4);
        $sixMonthReceipts = FeePayment::where('receipt_group', FeePayment::latest('id')->firstOrFail()->receipt_group)->get();
        $this->assertSame('6 months', app(\App\Services\TuitionPaymentCoverage::class)->receiptPeriodLabel($sixMonthReceipts));
        $coverage = app(\App\Services\TuitionPaymentCoverage::class)->forChildren(collect([$student]), today()->toImmutable())[$student->id];
        foreach (['Khmer', 'English'] as $program) {
            $this->assertSame(7, $coverage[$program]['months']);
            $this->assertSame('2026-08-10', $coverage[$program]['end']->toDateString());
        }

        $selection = [$khmer['service']->enrollmentKey($english['class'])];
        $selectedUrl = route('finance.student-payment', ['student' => $student->id, 'enrollments' => $selection, 'select_programs' => 1]);
        $selected = $this->get($selectedUrl)->assertOk()->viewData('quote');
        $this->get($selectedUrl, ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('data-payment-preview', false)->assertSee('40.00 USD')->assertDontSee('<!doctype html>', false);
        $this->assertSame(['USD' => 4000], $selected['totals']);
        $this->assertSame(['English'], array_map(fn ($row) => $row['class']->program, $selected['rows']));
        $this->get($url.'&select_programs=1')->assertOk()->assertSee('Select at least one');
        $this->post($store, ['months' => 1, 'fingerprint' => $selected['fingerprint'], 'enrollments' => $selection, 'method' => 'cash', 'confirmed' => 1])
            ->assertRedirect($url)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('invoice_periods', 15);
        $this->assertDatabaseCount('fee_payments', 5);
        $rowOrder = fn ($rows) => $rows->pluck('program')->all();
        $this->get($countdown)->assertOk()
            ->assertViewHas('programs', fn ($rows) => $rowOrder($rows) === ['Khmer', 'English', 'English']);
        $this->get(route('finance.payment-countdown', ['sort' => 'desc']))->assertOk()
            ->assertViewHas('programs', fn ($rows) => $rowOrder($rows) === ['English', 'Khmer', 'English'])
            ->assertSee('Next Due: 10 Aug 2026');
    }

    public function test_khqr_checkout_hides_the_old_code_and_prevents_reference_reuse(): void
    {
        config(['services.bakong.token' => null]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12'));
        ['student' => $student, 'actor' => $admin] = $this->setupEnrollment();
        $storage = \Illuminate\Support\Facades\Storage::fake('local');
        $storage->put('payments/school-qr.png', 'school QR');
        $url = route('finance.student-payment', ['student' => $student->id]);
        $store = route('finance.student-payment.store', $student);
        $quote = $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee('Bakong KHQR')->assertSee('Automatic Bakong checkout is unavailable')
            ->assertDontSee(route('fees.qr'))->viewData('quote');

        $submission = [
            'months' => 1, 'fingerprint' => $quote['fingerprint'], 'method' => 'qr',
            'confirmed' => 1, 'request_key' => (string) Str::uuid(),
        ];
        $this->postJson($store, $submission)->assertUnprocessable()->assertJsonValidationErrors('reference');
        $submission['reference'] = 'KHQR-123';
        $this->postJson($store, $submission)->assertOk();
        $this->postJson($store, $submission)->assertOk();

        $submission['request_key'] = (string) Str::uuid();
        $submission['fingerprint'] = $this->get($url)->assertOk()->viewData('quote')['fingerprint'];
        $this->postJson($store, $submission)->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->assertDatabaseCount('fee_payments', 1);
    }

    public function test_bakong_checkout_records_only_a_matching_payment_and_reuses_the_receipt(): void
    {
        config(['services.telegram_payments' => ['token' => 'test-token', 'chat_id' => '12345']]);
        Queue::fake([SendTelegramPaymentAlert::class]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12 20:17:00'));
        ['student' => $student, 'actor' => $admin, 'parent' => $parent] = $this->setupEnrollment();
        config(['services.bakong' => [
            'token' => 'test-token', 'account' => 'school@devb', 'name' => 'Test school',
            'city' => 'Phnom Penh', 'sandbox' => true,
        ]]);
        $gateway = 'https://sit-api-bakong.nbc.gov.kh/v1/check_transaction_by_md5';
        $transaction = [
            'hash' => str_repeat('a', 64), 'toAccountId' => 'school@devb',
            'currency' => 'USD', 'amount' => 25.0,
        ];
        Http::preventStrayRequests();
        Http::fake([$gateway => Http::sequence()
            ->push(['responseCode' => 1, 'responseMessage' => 'Transaction could not be found.', 'data' => null])
            ->push(['responseCode' => 1, 'responseMessage' => 'Transaction could not be found.', 'data' => null])
            ->push(['responseCode' => 1, 'responseMessage' => 'Transaction could not be found.', 'data' => null])
            ->push(['responseCode' => 0, 'data' => array_replace($transaction, ['amount' => 24.0])])
            ->push(['responseCode' => 1, 'errorCode' => 1, 'data' => null])
            ->push(['responseCode' => 1, 'errorCode' => 1, 'data' => null])
            ->push(['responseCode' => 0, 'data' => array_replace($transaction, ['amount' => 24.0])])
            ->push(['responseCode' => 0, 'data' => $transaction]),
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 101]])]);

        $url = route('finance.student-payment', ['student' => $student->id]);
        $checkout = route('finance.student-payment.bakong', $student);
        $this->actingAs($parent)->postJson($checkout)->assertForbidden();
        $quote = $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee('Generate payment QR')->assertSee('Download Receipt')->assertSee($checkout)->viewData('quote');
        $started = $this->postJson($checkout, ['months' => 1, 'fingerprint' => $quote['fingerprint']])
            ->assertOk()->assertJsonPath('amount', '25.00 USD')->assertJsonPath('expiresIn', 60)->json();
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $started['qr']);
        $this->assertStringContainsString('<svg', base64_decode(explode(',', $started['qr'], 2)[1]));
        $updated = $this->get($url.'&months=6')->assertOk()->viewData('quote');
        $this->postJson($checkout, ['months' => 6, 'fingerprint' => $updated['fingerprint']])
            ->assertOk()->assertJsonPath('attempt', $started['attempt'])->assertJsonMissingPath('qr')
            ->assertJsonPath('amount', '25.00 USD')->assertJsonPath('previousSelection', true);
        $check = ['attempt' => $started['attempt']];
        $this->postJson($checkout, $check)->assertOk()->assertJsonPath('status', 'pending');
        $this->travel(10)->seconds();
        $this->get(route('finance.student-payment'))->assertOk()
            ->assertSee('data-bakong-resume="'.$started['attempt'].'"', false)
            ->assertViewHas('student', fn ($selected) => $selected->is($student));
        $this->postJson($checkout, ['resume' => $started['attempt'], 'months' => 1, 'fingerprint' => $quote['fingerprint']])
            ->assertOk()->assertJsonPath('qr', $started['qr'])->assertJsonPath('expiresIn', 50);
        $this->postJson($checkout, ['months' => 1, 'fingerprint' => $quote['fingerprint']])
            ->assertOk()->assertJsonPath('expiresIn', 50)->assertJsonMissingPath('qr')
            ->assertJsonPath('verificationMessage', 'Bakong did not return a matching payment. Check the transaction before collecting again.');
        $this->travel(50)->seconds();
        $this->get(route('finance.student-payment'))->assertOk()->assertViewHas('resumeAttempt', null)
            ->assertDontSee('data-bakong-resume');
        $this->postJson($checkout, $check)->assertOk()->assertJsonPath('status', 'expired')->assertJsonPath('retryAfter', 20);
        $this->postJson($checkout, ['months' => 1, 'fingerprint' => $quote['fingerprint']])
            ->assertOk()->assertJsonPath('attempt', $started['attempt'])->assertJsonMissingPath('qr');
        $this->postJson($checkout, $check)->assertUnprocessable()->assertJsonValidationErrors('bakong');
        $this->assertDatabaseCount('fee_payments', 0);
        Queue::assertNothingPushed();
        $this->travel(20)->seconds();
        $confirmed = $this->postJson($checkout, $check)->assertOk()->assertJsonPath('amounts.0.amount', '25.00')
            ->assertJsonPath('transactionReference', $transaction['hash'])->json();
        $this->get($confirmed['receipt'])->assertOk();
        $this->postJson($checkout, $check)->assertOk()->assertExactJson($confirmed);
        $this->assertDatabaseCount('fee_payments', 1);
        $this->assertDatabaseHas('fee_payments', ['method' => 'qr', 'reference' => $transaction['hash']]);
        Queue::assertPushed(SendTelegramPaymentAlert::class, 1);
        (new SendTelegramPaymentAlert(FeePayment::sole()->id))->handle();
        Http::assertSent(fn ($request) => $request->url() === 'https://api.telegram.org/bottest-token/sendPhoto'
            && str_contains($request->body(), 'Payment method: Bakong KHQR')
            && str_contains($request->body(), 'Tuition period: 1 month')
            && str_contains($request->body(), 'KHQR transaction hash: <code>'.$transaction['hash'].'</code>'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/sendDocument')
            && $request->hasFile('document', null, FeePayment::sole()->receipt_number.'.pdf'));
        $this->get(route('finance.index'))->assertOk()
            ->assertSee('Paid date & time')->assertSee('12 Jan 2026, 8:18 PM')->assertSee($transaction['hash']);
        Http::assertSent(fn ($request) => $request->url() === $gateway
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && preg_match('/^[a-f0-9]{32}$/', $request['md5']) === 1);
    }

    public function test_bakong_daily_limit_is_reported_and_repeated_checks_are_throttled(): void
    {
        ['student' => $student, 'actor' => $actor] = $this->setupEnrollment();
        config(['services.bakong' => [
            'token' => 'test-token', 'account' => 'school@bkrt', 'name' => 'Test school',
            'city' => 'Phnom Penh', 'sandbox' => false,
        ]]);
        Http::preventStrayRequests();
        Http::fake(['https://api-bakong.nbc.gov.kh/v1/check_transaction_by_md5' => Http::sequence()
            ->push(['responseCode' => 1, 'errorCode' => 17, 'data' => null])
            ->push(['responseCode' => 1, 'errorCode' => 1, 'data' => null])]);

        $url = route('finance.student-payment', ['student' => $student->id]);
        $quote = $this->actingAs($actor)->get($url)->assertOk()->viewData('quote');
        $checkout = route('finance.student-payment.bakong', $student);
        $payload = ['months' => 1, 'fingerprint' => $quote['fingerprint']];
        $attempt = $this->postJson($checkout, $payload)->assertOk()->json('attempt');
        $this->postJson($checkout, ['attempt' => $attempt])->assertUnprocessable()
            ->assertJsonValidationErrors('bakong_limit')->assertSee('daily verification limit');
        $this->get($url)->assertOk()->assertSee('Bakong verification is temporarily unavailable')
            ->assertSee('data-bakong-start  hidden', false);
        $this->travel(61)->seconds();
        $this->postJson($checkout, $payload)->assertUnprocessable()->assertSee('daily verification limit');
        $this->postJson($checkout, ['check_availability' => 1])->assertUnprocessable();
        Http::assertSentCount(1);
        $this->travel(15)->minutes();
        $this->postJson($checkout, ['check_availability' => 1])->assertOk()->assertJsonPath('available', true);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('fee_payments', 0);
    }

    public function test_teacher_dashboard_payment_shortcut_only_opens_checkout_for_linked_children(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $child = Student::factory()->create(['parent_id' => $teacher->id, 'status' => 'active']);
        $outsider = Student::factory()->create(['status' => 'active']);

        $this->actingAs($teacher)->get(route('dashboard'))->assertOk()
            ->assertSee(route('finance.family-payment'));
        $this->get(route('finance.family-payment'))->assertOk()->assertSee($child->name);
        $this->get(route('finance.family-payment', ['student' => $outsider->id]))->assertNotFound();
        $this->postJson(route('finance.family-payment.bakong', $outsider))->assertNotFound();
        $this->postJson(route('finance.student-payment.store', $child))->assertForbidden();
    }

    public function test_parent_can_pick_a_linked_child_and_pay_six_months_through_verified_bakong(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-01-12 20:17:00'));
        ['student' => $student, 'actor' => $admin, 'parent' => $parent] = $this->setupEnrollment();
        $sibling = Student::factory()->create(['name' => 'Linked sibling', 'parent_id' => $parent->id]);
        $outsider = Student::factory()->create(['name' => 'Unlinked student']);
        config(['services.bakong' => [
            'token' => 'test-token', 'account' => 'school@bkrt', 'name' => 'Test school',
            'city' => 'Phnom Penh', 'sandbox' => false,
        ]]);
        $gateway = 'https://api-bakong.nbc.gov.kh/v1/check_transaction_by_md5';
        Http::preventStrayRequests();
        Http::fake([$gateway => Http::sequence()
            ->push(['responseCode' => 1, 'responseMessage' => 'Transaction could not be found.', 'data' => null])
            ->push(['responseCode' => 0, 'data' => [
                'hash' => str_repeat('b', 64), 'toAccountId' => 'school@bkrt',
                'currency' => 'USD', 'amount' => 150,
            ]])]);

        $this->actingAs($parent)->get(route('dashboard'))->assertOk()->assertSee(route('finance.family-payment'))
            ->assertSee('data-open-excuse="'.$student->id.'"', false)
            ->assertSee('id="family-excuse-dialog"', false)
            ->assertSee('id="dashboard-khmer-calendar"', false)
            ->assertSee('js/student-excuses.js');
        $this->get(route('finance.family-payment'))->assertOk()
            ->assertSee('Choose a child')->assertSee($sibling->name)->assertSee($student->name)->assertDontSee($outsider->name);
        $this->get(route('finance.family-payment', ['student' => $outsider->id]))->assertNotFound();
        $this->postJson(route('finance.family-payment.bakong', $outsider))->assertNotFound();
        $this->postJson(route('finance.student-payment.store', $student))->assertForbidden();

        $url = route('finance.family-payment', ['student' => $student->id, 'months' => 6]);
        $quote = $this->get($url)->assertOk()->assertSee(['1 month', '6 months', '12 months', 'Generate payment QR'])
            ->assertDontSee('Collect Payment')->viewData('quote');
        $payload = ['months' => 6, 'fingerprint' => $quote['fingerprint']];
        $checkout = route('finance.family-payment.bakong', $student);
        $attempt = $this->postJson($checkout, $payload)->assertOk()->assertJsonPath('amount', '150.00 USD')->json('attempt');
        $this->actingAs($admin)->postJson(route('finance.student-payment.bakong', $student), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('bakong');
        $this->actingAs($parent)->postJson($checkout, ['attempt' => $attempt])->assertOk()->assertJsonPath('status', 'pending');
        $this->assertDatabaseCount('fee_payments', 0);
        $receipt = $this->postJson($checkout, ['attempt' => $attempt])->assertOk()
            ->assertJsonPath('amounts.0.amount', '150.00')->json('receipt');
        $this->assertDatabaseHas('fee_payments', ['recorded_by' => $parent->id, 'amount' => '150.00', 'method' => 'qr']);
        $this->get($receipt)->assertOk()->assertSee('150.00');
        $this->assertDatabaseCount('fee_payments', 1);
    }

    public function test_fee_report_separates_monthly_receipts_from_the_current_balance(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-22'));
        $e = $this->setupEnrollment();
        $fee = Fee::create(['student_id' => $e['student']->id, 'description' => 'Tuition', 'amount' => '80.00', 'paid' => '0.00', 'due_date' => '2026-10-10']);
        foreach (['2026-10-12' => '25.00', '2026-11-10' => '15.00'] as $date => $amount) {
            $e['service']->payment($fee, ['amount' => $amount, 'paid_on' => $date, 'method' => 'cash', 'request_key' => (string) Str::uuid()], $e['actor']);
        }

        $this->actingAs($e['actor'])->get(route('finance.index', ['report_scope' => 'month', 'report_month' => '2026-10']))
            ->assertOk()->assertSee('October 2026')
            ->assertViewHas('feeReport', fn ($report) => $report['currencies']['USD']['collected'] === 2500
                && $report['currencies']['USD']['billed'] === 8000 && $report['currencies']['USD']['remaining_now'] === 4000);
        $this->get(route('finance.index', ['report_scope' => 'year', 'report_year' => 2025]))
            ->assertOk()->assertViewHas('feeReport', fn ($report) => $report['currencies']['USD']['collected'] === 0);
        $this->get(route('finance.index', ['report_scope' => 'all']))
            ->assertOk()->assertSee('Net collections by month')
            ->assertViewHas('feeReport', fn ($report) => $report['currencies']['USD']['collected'] === 4000
                && $report['currencies']['USD']['monthly'] === ['2026-10' => 2500, '2026-11' => 1500]
                && $report['currencies']['USD']['remaining_now'] === 4000);
    }

    public function test_admin_can_save_and_restore_a_program_picture(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $enrollment = $this->setupEnrollment();
        $program = \App\Models\Program::where('name', $enrollment['structure']->program)->firstOrFail();
        $url = route('finance.programs.banner.update', ['program' => $program->name]);
        $picture = \Illuminate\Http\UploadedFile::fake()->createWithContent('banner.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'));

        $this->actingAs($enrollment['actor'])->post($url, ['action' => 'save', 'banner' => $picture])
            ->assertRedirect(route('finance.index').'#current-program-tuition')->assertSessionHasNoErrors();
        $stored = $program->fresh()->tuition_banner;
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($stored);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/gif');
        $this->get(route('finance.index'))->assertOk()->assertSee('Customize', false)->assertSee($url, false);
        $this->actingAs(User::factory()->create(['role' => 'parent']))->post($url, ['action' => 'reset'])->assertForbidden();

        $this->actingAs($enrollment['actor'])->post($url, ['action' => 'reset'])
            ->assertRedirect(route('finance.index').'#current-program-tuition');
        $this->assertNull($program->fresh()->tuition_banner);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($stored);
        $this->get($url)->assertNotFound();
    }

    public function test_paid_monthly_invoice_renews_one_month_after_payment_without_billing_calendar(): void
    {
        $fee = new Fee(['payment_plan' => 'monthly', 'amount' => '25.00', 'paid' => '25.00', 'due_date' => '2026-11-10']);
        $fee->setRelation('adjustments', collect());
        $fee->setRelation('payments', collect([
            new FeePayment(['paid_on' => '2026-11-01']),
            new FeePayment(['paid_on' => '2026-11-11']),
        ]));

        $this->assertSame('2026-12-11', app(\App\Services\InvoicePaymentSchedule::class)->nextDueDate($fee)?->toDateString());
    }

    public function test_monthly_renewal_clamps_to_end_of_short_month_and_supports_historical_payment_date(): void
    {
        $fee = new Fee(['payment_plan' => 'monthly', 'amount' => '25.00', 'paid' => '25.00', 'paid_at' => '2027-01-31']);
        $fee->setRelation('adjustments', collect());
        $fee->setRelation('payments', collect());

        $this->assertSame('2027-02-28', app(\App\Services\InvoicePaymentSchedule::class)->nextDueDate($fee)?->toDateString());
    }

    public function test_invoice_shows_next_month_due_date_and_skips_prepaid_months(): void
    {
        $e = $this->setupEnrollment();
        $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 11, 1, $e['actor'])[0];
        $schedule = app(\App\Services\InvoicePaymentSchedule::class);

        $this->assertSame('2026-12-10', $schedule->nextDueDate($fee)?->toDateString());
        $this->actingAs($e['actor'])->get(route('finance.invoice', $fee))
            ->assertOk()->assertSee('Next payment due')->assertSee('10 December 2026')
            ->assertSee('Remaining balance')->assertSee('Print / Save as PDF');

        $next = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 12, 1, $e['actor'])[0];
        $next->update(['due_date' => '2026-12-15']);
        $this->assertSame('2026-12-15', $schedule->nextDueDate($fee)?->toDateString());
        $next->update(['paid' => $next->amount]);
        $this->assertNull($schedule->nextDueDate($fee));
    }

    public function test_invoice_does_not_invent_next_payment_for_annual_or_legacy_fees(): void
    {
        $e = $this->setupEnrollment();
        $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'annual', 1, 1, $e['actor'])[0];
        $schedule = app(\App\Services\InvoicePaymentSchedule::class);
        $this->assertNull($schedule->nextDueDate($fee));
        $this->assertNull($schedule->nextDueDate(new Fee(['due_date' => '2026-11-10'])));
        $this->actingAs($e['actor'])->get(route('finance.invoice', $fee))
            ->assertOk()->assertSee('No next date scheduled');
    }

    private function setupEnrollment(string $program = 'Khmer', int $months = 12, string $currency = 'USD'): array
    {
        $actor = User::factory()->create(['role' => 'administrator']);
        $parent = User::factory()->create(['role' => 'parent']);
        $group = ClassGroup::create(['name' => 'Grade 8 '.$program, 'grade' => 8, 'section' => $program === 'Khmer' ? 'A' : null, 'program' => $program, 'capacity' => 30, 'status' => 'active']);
        $class = SchoolClass::create(['name' => 'Grade 8', 'program' => $program, 'section' => $group->section ?: '', 'session' => 'Morning', 'class_group_id' => $group->id]);
        $student = Student::factory()->create(['school_class_id' => $class->id, 'parent_id' => $parent->id]);
        $structure = FeeStructure::create(['academic_year' => '2026-2027', 'program' => $program, 'grade' => 8, 'currency' => $currency, 'monthly_tuition' => match ($program) {
            'English' => '40.00', 'Chinese' => '20.00', default => '25.00'
        }, 'billable_months' => $months, 'semester_months' => 5, 'starts_on' => '2026-01-01', 'effective_from' => '2026-01-01', 'due_day' => 10, 'charges' => ['books' => '0.00'], 'discount' => '0.00', 'status' => 'draft', 'created_by' => $actor->id]);
        $service = app(SchoolFinanceService::class);
        $service->approve($structure, $actor);

        return compact('actor', 'parent', 'group', 'class', 'student', 'structure', 'service');
    }

    public function test_four_programs_use_billable_months_and_keep_enrollments_separate(): void
    {
        $enrollments = [];
        foreach (['Khmer' => '250.00', 'English' => '400.00', 'Chinese' => '200.00', 'Japan' => '250.00'] as $program => $expected) {
            $e = $this->setupEnrollment($program, 10);
            $enrollments[$program] = $e;
            $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'annual', 1, 1, $e['actor'])[0];
            $this->assertSame($expected, $fee->amount);
            $this->assertSame($program, $fee->program);
            $this->assertSame('2026-01-10', $fee->due_date->format('Y-m-d'));
        }
        $this->assertSame(40, DB::table('invoice_periods')->count());
        $a = $enrollments['Khmer'];
        $b = $enrollments['English'];
        $multiStudent = Student::factory()->create(['school_class_id' => $a['class']->id]);
        $a['student'] = $multiStudent;
        $a['student']->studyClasses()->attach($b['class']->id, ['class_group_id' => $b['group']->id]);
        $a['service']->issue($a['student'], $a['class'], $a['structure'], 'monthly', 1, 1, $a['actor']);
        $a['service']->issue($a['student'], $b['class'], $b['structure'], 'monthly', 1, 1, $a['actor']);
        $this->assertSame(6500, $a['student']->fees->sum(fn ($f) => Money::cents($f->amount)));
    }

    public function test_monthly_then_annual_and_duplicate_requests_never_double_charge(): void
    {
        $e = $this->setupEnrollment();
        $s = $e['service'];
        $monthly = $s->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor'])[0];
        $s->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor']);
        $annual = $s->issue($e['student'], $e['class'], $e['structure'], 'annual', 1, 1, $e['actor'])[0];
        $s->issue($e['student'], $e['class'], $e['structure'], 'annual', 1, 1, $e['actor']);
        $this->assertSame('25.00', $monthly->amount);
        $this->assertSame('275.00', $annual->amount);
        $this->assertSame(2, Fee::count());
        $this->assertSame(12, DB::table('invoice_periods')->count());
        // Morning and afternoon sessions do not duplicate the same enrollment.
        $afternoon = SchoolClass::create(['class_group_id' => $e['group']->id, 'name' => 'Grade 8', 'program' => 'Khmer', 'section' => 'A', 'session' => 'Afternoon']);
        $e['student']->studyClasses()->attach($afternoon->id, ['class_group_id' => $e['group']->id]);
        $s->issue($e['student'], $afternoon, $e['structure'], 'annual', 1, 1, $e['actor']);
        $this->assertSame(2, Fee::count());
    }

    public function test_installments_semesters_discounts_and_extra_charges(): void
    {
        $e = $this->setupEnrollment();
        $e['structure']->update(['charges' => ['books' => '10.00'], 'discount' => '5.00', 'discount_reason' => 'Scholarship']);
        $fees = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'installments', 1, 3, $e['actor']);
        $this->assertSame(['30.00', '20.00', '20.00'], array_map(fn ($f) => $f->amount, $fees));
        $this->assertSame(['2026-01-10', '2026-02-10', '2026-03-10'], array_map(fn ($f) => $f->due_date->format('Y-m-d'), $fees));
        $semester = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'semester', 4, 1, $e['actor'])[0];
        $this->assertSame('100.00', $semester->amount);
    }

    public function test_payments_refunds_adjustments_and_receipts_are_idempotent_and_audited(): void
    {
        $e = $this->setupEnrollment();
        $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor'])[0];
        $data = ['amount' => '10.00', 'request_key' => (string) Str::uuid(), 'paid_on' => today()->toDateString(), 'method' => 'cash'];
        $this->actingAs($e['actor']);
        $this->post(route('finance.pay', $fee), $data)->assertSessionHasNoErrors();
        $this->post(route('finance.pay', $fee), $data)->assertSessionHasNoErrors();
        $this->assertSame(1, FeePayment::count());
        $this->assertSame('15.00', $fee->fresh()->balance);
        $this->assertNotSame('paid', $fee->fresh()->payment_status);
        $payment = FeePayment::first();
        $this->get(route('finance.receipt', $payment))->assertOk()
            ->assertSee(['10.00', $payment->receipt_number, 'Payment Receipt', 'Save as PDF', 'Refunded from this payment', 'Invoice balance now']);
        $adjust = ['amount' => '3.00', 'request_key' => (string) Str::uuid(), 'kind' => 'refund', 'reason' => 'Duplicate bank transfer correction', 'fee_payment_id' => $payment->id];
        $this->post(route('finance.adjust', $fee), $adjust)->assertSessionHasNoErrors();
        $this->post(route('finance.adjust', $fee), $adjust)->assertSessionHasNoErrors();
        $this->assertSame('18.00', $fee->fresh()->balance);
        $this->post(route('finance.adjust', $fee), ['amount' => '18.00', 'request_key' => (string) Str::uuid(), 'kind' => 'discount', 'reason' => 'Approved scholarship'])->assertSessionHasNoErrors();
        $this->assertSame('paid', $fee->fresh()->payment_status);
        $summary = $e['service']->summary(Fee::with('payments', 'adjustments')->get())['USD'];
        $this->assertSame(700, $summary['paid']);
        $this->assertSame(700, $summary['billed']);
        $this->assertSame(0, $summary['balance']);
        $this->assertSame(700, $summary['month']);
        $this->assertSame(1, DB::table('finance_audits')->where('action', 'payment')->count());
    }

    public function test_parent_authorization_currency_separation_and_pages(): void
    {
        $a = $this->setupEnrollment();
        $b = $this->setupEnrollment('English', 12, 'KHR');
        $fa = $a['service']->issue($a['student'], $a['class'], $a['structure'], 'monthly', 1, 1, $a['actor'])[0];
        $fb = $b['service']->issue($b['student'], $b['class'], $b['structure'], 'monthly', 1, 1, $b['actor'])[0];
        $payment = $b['service']->payment($fb, ['amount' => '5.00', 'request_key' => (string) Str::uuid(), 'paid_on' => today()->toDateString(), 'method' => 'cash'], $b['actor']);
        $this->actingAs($a['parent']);
        $this->get(route('finance.index'))->assertOk()->assertSee($fa->display_number)->assertDontSee($fb->display_number)
            ->assertDontSee(['Current program tuition', 'Monthly Fee Collection', 'Collected by Program'])
            ->assertSee(['Outstanding balance', 'Fee Collection Progress', 'Quick Actions', 'All Periods', 'All Statuses'])
            ->assertDontSee(['Issue invoices', 'Fee settings']);
        $this->get(route('finance.invoice', $fb))->assertNotFound();
        $this->get(route('finance.receipt', $payment))->assertNotFound();
        $this->post(route('finance.pay', $fa), [])->assertForbidden();
        $this->get(route('finance.settings'))->assertForbidden();
        $this->actingAs($a['actor']);
        $this->get(route('finance.index'))->assertOk()
            ->assertSee(['USD overview', 'KHR overview', 'Monthly Fee Collection', 'Collected by Program', 'Collection Progress'])
            ->assertSee(['data-finance-months', 'data-finance-programs', 'data-finance-mode="column"', 'data-finance-mode="area"'], false);
        $this->get(route('finance.settings'))->assertOk();
        $this->get(route('finance.billing', ['student' => $a['student']->id]))->assertOk();
        $this->get(route('reports'))->assertOk();
        $this->get(route('finance.export'))->assertOk();
    }

    public function test_legacy_amounts_and_invoices_survive_configuration_changes_and_crud_is_blocked(): void
    {
        $e = $this->setupEnrollment();
        $legacy = Fee::create(['student_id' => $e['student']->id, 'description' => 'Historical tuition', 'amount' => '50.00', 'paid' => '30.00', 'opening_paid' => '30.00', 'legacy_reviewed' => true, 'due_date' => today()]);
        $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor'])[0];
        $next = $e['structure']->replicate(['approved_by', 'approved_at']);
        $next->status = 'draft';
        $next->monthly_tuition = '35.00';
        $next->save();
        $e['service']->approve($next, $e['actor']);
        $this->assertSame('25.00', $fee->fresh()->amount);
        $this->assertSame('50.00', $legacy->fresh()->amount);
        $this->assertSame('30.00', $legacy->fresh()->paid);
        $this->actingAs($e['actor']);
        $this->put('/school/fees/'.$legacy->id, ['paid' => '50.00'])->assertSessionHasErrors('finance');
        $this->delete('/school/fees/'.$legacy->id)->assertSessionHasErrors('finance');
        $this->assertSame('30.00', $legacy->fresh()->paid);
    }

    public function test_overpayment_and_refund_of_another_invoice_are_rejected(): void
    {
        $e = $this->setupEnrollment();
        $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor'])[0];
        $this->actingAs($e['actor']);
        $this->post(route('finance.pay', $fee), ['amount' => '25.01', 'request_key' => (string) Str::uuid(), 'paid_on' => today()->toDateString(), 'method' => 'cash'])->assertSessionHasErrors('finance');
        $this->assertSame('0.00', $fee->fresh()->paid);
        $this->post(route('finance.adjust', $fee), ['amount' => '1.00', 'request_key' => (string) Str::uuid(), 'kind' => 'refund', 'reason' => 'Unverified refund'])->assertSessionHasErrors('finance');
    }

    public function test_legacy_coverage_blocks_billing_until_reviewed_without_changing_original_money(): void
    {
        $e = $this->setupEnrollment();
        $legacy = Fee::create(['student_id' => $e['student']->id, 'description' => 'Previously billed tuition', 'amount' => '27.50', 'paid' => '20.00', 'opening_paid' => '20.00', 'due_date' => today()]);
        $this->actingAs($e['actor']);
        $request = ['student_id' => $e['student']->id, 'school_class_id' => $e['class']->id, 'fee_structure_id' => $e['structure']->id, 'plan' => 'annual', 'start_month' => 1, 'count' => 12];
        $this->post(route('finance.issue'), $request)->assertSessionHasErrors('finance');
        $this->get(route('finance.invoice', $legacy))->assertOk()->assertSee('Review historical billing coverage');
        $this->post(route('finance.reconcile', $legacy), ['coverage_type' => 'tuition', 'school_class_id' => $e['class']->id, 'fee_structure_id' => $e['structure']->id, 'start_month' => 1, 'end_month' => 1, 'reason' => 'Verified January ledger'])->assertSessionHasNoErrors();
        $this->post(route('finance.issue'), $request)->assertSessionHasNoErrors();
        $this->assertSame('275.00', Fee::whereNotNull('invoice_number')->sole()->amount);
        $this->assertSame('27.50', $legacy->fresh()->amount);
        $this->assertSame('20.00', $legacy->fresh()->paid);
        $this->assertSame(12, DB::table('invoice_periods')->count());
    }

    public function test_examples_are_drafts_and_approval_does_not_overwrite_existing_prices(): void
    {
        $e = $this->setupEnrollment();
        $this->actingAs($e['actor']);
        $this->post(route('finance.proposals'), ['academic_year' => '2026-2027', 'starts_on' => '2026-01-01', 'billable_months' => 10])->assertSessionHasNoErrors();
        $this->assertSame('active', $e['structure']->fresh()->status);
        $this->assertSame('25.00', $e['structure']->fresh()->monthly_tuition);
        $this->assertSame(1, FeeStructure::where('status', 'active')->count());
        $chinese = FeeStructure::where('program', 'Chinese')->where('grade', 8)->sole();
        $this->assertSame('200.00', $chinese->annual_tuition);
        $this->assertSame('draft', $chinese->status);
        $count = FeeStructure::count();
        $this->post(route('finance.proposals'), ['academic_year' => '2026-2027', 'starts_on' => '2026-01-01', 'billable_months' => 10])->assertSessionHasNoErrors();
        $this->assertSame($count, FeeStructure::count());
        $this->post(route('finance.approve', $chinese))->assertSessionHasNoErrors();
        $this->assertSame('active', $chinese->fresh()->status);
    }

    public function test_approved_calendar_cannot_reanchor_already_billed_months(): void
    {
        $e = $this->setupEnrollment();
        $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor']);
        $next = $e['structure']->replicate(['approved_by', 'approved_at']);
        $next->status = 'draft';
        $next->starts_on = '2026-02-01';
        $next->save();
        $this->actingAs($e['actor'])->post(route('finance.approve', $next))->assertSessionHasErrors('finance');
        $this->assertSame('active', $e['structure']->fresh()->status);
    }

    public function test_fully_waived_and_refunded_statuses_and_wrong_request_key_payloads(): void
    {
        $e = $this->setupEnrollment();
        $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor'])[0];
        $this->actingAs($e['actor']);
        $data = ['amount' => '25.00', 'request_key' => (string) Str::uuid(), 'paid_on' => today()->toDateString(), 'method' => 'cash'];
        $this->post(route('finance.pay', $fee), $data)->assertSessionHasNoErrors();
        $this->post(route('finance.pay', $fee), array_replace($data, ['amount' => '24.00']))->assertSessionHasErrors('finance');
        $this->assertSame('paid', $fee->fresh()->payment_status);
        $this->post(route('finance.adjust', $fee), ['amount' => '25.00', 'request_key' => (string) Str::uuid(), 'kind' => 'refund', 'reason' => 'Payment returned', 'fee_payment_id' => FeePayment::sole()->id])->assertSessionHasNoErrors();
        $this->assertSame('refunded', $fee->fresh()->payment_status);
        $this->post(route('finance.adjust', $fee), ['amount' => '25.00', 'request_key' => (string) Str::uuid(), 'kind' => 'waiver', 'reason' => 'Full scholarship'])->assertSessionHasNoErrors();
        $this->assertSame('waived', $fee->fresh()->payment_status);
    }

    public function test_admin_can_review_save_and_approve_a_revised_fee_without_repricing_invoices(): void
    {
        $e = $this->setupEnrollment();
        $fee = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor'])[0];
        $this->actingAs($e['actor']);
        $this->get(route('finance.settings', ['version' => $e['structure']->id]))->assertOk()->assertSee('Create revised version');
        $data = [
            'academic_year' => '2026-2027', 'program' => 'Khmer', 'grade' => 8, 'currency' => 'USD',
            'monthly_tuition' => '35.00', 'billable_months' => 12, 'semester_months' => 6, 'starts_on' => '2026-01-01',
            'effective_from' => '2026-01-01', 'due_day' => 15, 'discount' => '5.00', 'discount_reason' => 'Approved scholarship',
            'charges' => array_fill_keys(['registration', 'books', 'uniform', 'examination', 'other'], '0.00'), 'supersedes_id' => $e['structure']->id,
        ];
        $this->post(route('finance.settings.save'), $data)->assertSessionHasNoErrors();
        $revised = FeeStructure::latest('id')->first();
        $this->assertSame('draft', $revised->status);
        $this->assertSame('420.00', $revised->annual_tuition);
        $this->assertSame('active', $e['structure']->fresh()->status);
        $this->post(route('finance.approve', $revised))->assertSessionHasNoErrors();
        $this->assertSame('inactive', $e['structure']->fresh()->status);
        $this->get(route('finance.settings'))->assertOk()
            ->assertSeeInOrder(['>Active</span>', 'Replaced by #'.$revised->id], false);
        $this->assertSame('25.00', $fee->fresh()->amount);
        $this->postJson(route('finance.pay', $fee), ['amount' => 10.25, 'request_key' => (string) Str::uuid(), 'paid_on' => today()->toDateString(), 'method' => 'cash'])->assertRedirect();
        $this->assertSame('14.75', $fee->fresh()->balance);
    }

    public function test_old_fees_can_be_archived_without_deleting_receipts_or_current_program_invoices(): void
    {
        $e = $this->setupEnrollment();
        $current = $e['service']->issue($e['student'], $e['class'], $e['structure'], 'monthly', 1, 1, $e['actor'])[0];
        $legacy = Fee::create(['student_id' => $e['student']->id, 'description' => 'Term tuition', 'amount' => '1200.00', 'paid' => '0.00', 'opening_paid' => '0.00', 'due_date' => today()]);
        $payment = $e['service']->payment($legacy, ['amount' => '600.00', 'paid_on' => today()->format('Y-m-d'), 'method' => 'other', 'request_key' => (string) Str::uuid()], $e['actor']);
        $this->assertSame(1, $e['service']->archiveLegacyFees($e['actor']));
        $this->assertNull(Fee::find($legacy->id));
        $this->assertSame('1200.00', Fee::withTrashed()->find($legacy->id)->amount);
        $this->assertSame('600.00', Fee::withTrashed()->find($legacy->id)->paid);
        $this->assertNotNull(Fee::find($current->id));
        $this->assertNotNull($payment->fresh());
        $this->actingAs($e['actor'])->get(route('finance.archive'))->assertOk()->assertSee('LEGACY-'.$legacy->id);
        $this->get(route('finance.index'))->assertOk()->assertDontSee('LEGACY-'.$legacy->id);
        $this->get(route('finance.invoice', $legacy->id))->assertOk()->assertSee('Archived invoice')->assertDontSee('Record payment &amp; receipt');
        $this->get(route('finance.receipt', $payment))->assertOk();
        $this->assertSame(0, $e['service']->archiveLegacyFees($e['actor']));
        $this->actingAs($e['parent'])->get(route('finance.archive'))->assertForbidden();
        $this->get(route('finance.invoice', $legacy->id))->assertNotFound();
    }
}
