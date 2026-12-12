<?php

namespace App\Http\Controllers;

use App\Exceptions\StudentTuitionRateException;
use App\Models\Fee;
use App\Models\FeePayment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Services\BakongTuitionCheckout;
use App\Services\StudentTuitionPayment;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentTuitionPaymentController extends Controller
{
    private const BAKONG_SETTLEMENT_GRACE_SECONDS = 90;

    public function index(Request $request, StudentTuitionPayment $tuition)
    {
        $isParentCheckout = $request->routeIs('finance.family-payment');
        $checkoutRoute = $isParentCheckout ? 'finance.family-payment' : 'finance.student-payment';
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'payment_status' => 'nullable|in:paid,partially_paid,unpaid,waived,no_invoices',
            'program' => 'nullable|string|max:100',
            'grade' => 'nullable|integer|min:0',
            'session' => 'nullable|in:Morning,Afternoon,Evening',
            'student' => 'nullable|integer',
            'months' => 'nullable|integer|in:1,6,12',
            'select_programs' => 'nullable|in:1',
            'enrollments' => 'nullable|array',
            'enrollments.*' => ['required', 'string', 'distinct', 'regex:/^(group|class):[0-9]+$/'],
        ]);
        $resume = null;
        $hasSearch = ! $isParentCheckout && $request->anyFilled(['search', 'program', 'grade', 'session', 'payment_status']);
        if (! $isParentCheckout && ! $request->ajax() && ! $hasSearch) {
            $actorId = $request->user()->id;
            $id = $filters['student'] ?? $request->session()->get("last_tuition_bakong.$actorId");
            $pending = $id ? $request->session()->get("tuition_bakong.$actorId.$id") : null;
            if ($pending && $pending['expiration'] > now()->timestamp
                && FeePayment::where('receipt_group', $pending['id'])->doesntExist()
                && Student::whereKey($id)->where('status', 'active')->exists()) {
                $filters['student'] = $id;
                if (! isset($filters['months']) && ! isset($filters['select_programs']) && ! isset($filters['enrollments'])) {
                    $filters += $pending['checkout'];
                }
                $resume = $pending;
            }
        }
        $search = $isParentCheckout ? '' : trim($filters['search'] ?? '');
        $children = $isParentCheckout
            ? $request->user()->children()->where('status', 'active')->orderBy('name')->orderBy('id')->get()
            : collect();
        $studentId = $filters['student'] ?? ($children->count() === 1 ? $children->first()->id : null);
        if ($isParentCheckout && $studentId !== null) {
            abort_unless($children->contains('id', (int) $studentId), 404);
        }
        $classes = ! $isParentCheckout && (! $request->ajax() || isset($filters['grade']))
            ? SchoolClass::with('classGroup:id,grade')->get(['id', 'class_group_id', 'name', 'program'])
            : collect();
        $matches = Student::where('status', 'active')
            ->when($search !== '', fn ($query) => $query->search($search))
            ->when($hasSearch && $request->anyFilled(['program', 'grade', 'session']), function ($query) use ($filters, $classes) {
                $query->whereHas('studyClasses', function ($enrollment) use ($filters, $classes) {
                    foreach (['program', 'session'] as $field) {
                        if (isset($filters[$field])) {
                            $enrollment->where("school_classes.$field", $filters[$field]);
                        }
                    }
                    if (isset($filters['grade'])) {
                        $matching = $classes->filter(fn ($class) => StudentTuitionPayment::level($class) === (int) $filters['grade']);
                        $enrollment->whereIntegerInRaw('school_classes.id', $matching->modelKeys());
                    }
                });
            })
            ->orderBy('name')->orderBy('id');
        $students = collect();
        if ($hasSearch) {
            $status = $filters['payment_status'] ?? null;
            if ($status === 'no_invoices') {
                $matches->whereDoesntHave('fees');
            } elseif ($status) {
                $matches->whereHas('fees');
                $ids = (clone $matches)->select('students.id')->with('fees.adjustments')->lazy(150)
                    ->filter(fn ($student) => Fee::aggregateStatus($student->fees) === $status)
                    ->take(31)->pluck('id')->all();
                $matches->whereKey($ids);
            }
            $students = $matches->with(['studyClasses.classGroup', 'user'])->limit(31)->get();
        }
        if (! $isParentCheckout && $request->ajax() && $studentId === null) {
            return response()->view('school.finance._student-payment-results', compact('students', 'search', 'hasSearch'))
                ->header('Cache-Control', 'private, no-store');
        }

        $student = $studentId !== null
            ? Student::with(['schoolClass.classGroup', 'studyClasses.classGroup', 'user'])->findOrFail($studentId) : null;
        $months = (int) ($filters['months'] ?? 1);
        $quote = null;
        $problem = null;
        $rateIssue = null;
        $choices = collect();
        $selection = $filters['enrollments'] ?? (isset($filters['select_programs']) ? [] : null);
        if ($student) {
            $finance = app(\App\Services\SchoolFinanceService::class);
            $choices = $student->studyClasses->sortBy('id')->unique(fn ($class) => $finance->enrollmentKey($class))
                ->keyBy(fn ($class) => $finance->enrollmentKey($class));
            $selection ??= $choices->keys()->all();
            try {
                $quote = $tuition->quote($student, $months, $selection);
            } catch (StudentTuitionRateException $exception) {
                $problem = $exception->errors()['finance'][0];
                $rateIssue = $exception->details;
            } catch (ValidationException $exception) {
                $problem = $exception->errors()['finance'][0];
            }
        }
        $receipts = FeePayment::whereIn('id', $request->session()->get('student_tuition_receipts', []))
            ->whereHas('fee', fn ($fees) => $fees->where('student_id', $student?->id))->get();
        $invoices = Fee::with(['items', 'adjustments'])->where('student_id', $student?->id)
            ->whereIn('id', $request->session()->get('student_tuition_invoices', []))->orderBy('id')->get();

        $bakong = app(BakongTuitionCheckout::class);
        $hasBakong = $quote && $bakong->available()
            && (! $isParentCheckout || ! config('services.bakong.sandbox'));
        $bakongLimited = $hasBakong && $bakong->isLimited();
        $view = view('school.finance.student-payment', compact('students', 'search', 'hasSearch', 'student', 'months', 'quote', 'problem', 'rateIssue', 'receipts', 'invoices', 'choices', 'selection', 'hasBakong', 'bakongLimited', 'isParentCheckout', 'checkoutRoute', 'children'))
            ->with('searchPrograms', collect(['Khmer', 'English', 'Chinese', 'Japan'])
                ->merge($isParentCheckout ? [] : \App\Models\Program::names())
                ->merge($classes->pluck('program'))->filter()->unique())
            ->with('searchGrades', $classes->map(fn ($class) => StudentTuitionPayment::level($class))->reject(fn ($grade) => $grade === null)->unique()->sort());

        $view->with('resumeAttempt', $hasBakong && ! $bakongLimited && $resume
            && hash_equals($resume['checkout']['fingerprint'], $quote['fingerprint']) ? $resume['id'] : null);

        return $request->ajax()
            ? response($view->fragment('student-payment-preview'))->header('Cache-Control', 'private, no-store')
            : $view;
    }

    public function store(Request $request, Student $student, StudentTuitionPayment $tuition)
    {
        $data = $request->validate([
            'months' => 'required|integer|in:1,6,12',
            'fingerprint' => 'required|string|size:64',
            'request_key' => 'nullable|uuid',
            'method' => 'required|in:cash,bank_transfer,qr,other',
            'reference' => [Rule::requiredIf($request->input('method') === 'qr'), 'nullable', 'string', 'max:120'],
            'confirmed' => 'accepted',
            'enrollments' => 'sometimes|required|array|min:1',
            'enrollments.*' => ['required', 'string', 'distinct', 'regex:/^(group|class):[0-9]+$/'],
        ]);
        return $this->record($request, $student, $tuition, $data);
    }

    public function bakong(Request $request, Student $student, StudentTuitionPayment $tuition, BakongTuitionCheckout $bakong)
    {
        $actor = $request->user();
        $isParentCheckout = $request->routeIs('finance.family-payment.bakong');
        if ($isParentCheckout) {
            abort_unless((int) $student->parent_id === (int) $actor->id && $student->status === 'active', 404);
        } else {
            abort_unless($actor->role === 'administrator', 403);
        }
        if (! $bakong->available() || ($isParentCheckout && config('services.bakong.sandbox'))) {
            $bakong->fail('Automatic KHQR verification has not been configured.');
        }

        if ($request->boolean('check_availability')) {
            $bakong->transaction($bakong->create(['USD' => 100]));

            return response()->json(['available' => true])->header('Cache-Control', 'private, no-store');
        }

        $reservation = 'tuition-bakong:'.$student->id;

        return Cache::lock($reservation.':lock', 20)->block(10, fn () =>
            $this->handleBakong($request, $student, $tuition, $bakong, $reservation));
    }

    private function handleBakong(Request $request, Student $student, StudentTuitionPayment $tuition, BakongTuitionCheckout $bakong, string $reservation)
    {
        $actor = $request->user();
        $key = 'tuition_bakong.'.$request->user()->id.'.'.$student->id;
        $attempt = $request->session()->get($key);
        $reserved = Cache::get($reservation);
        if ($reserved && (int) $reserved['actor'] === (int) $actor->id) {
            $attempt = $reserved['attempt'];
        }
        if ($request->filled('resume')) {
            abort_unless($attempt && $request->input('resume') === $attempt['id'], 409);
        }
        if ($request->filled('attempt')) {
            abort_unless($attempt && $request->input('attempt') === $attempt['id'], 404);
            $hash = FeePayment::where('receipt_group', $attempt['id'])->value('reference')
                ?? $bakong->transaction($attempt);
            if ($hash === null) {
                $now = now()->timestamp;
                $expired = $now >= $attempt['expiration'];
                return response()->json([
                    'status' => $expired ? 'expired' : 'pending',
                    'retryAfter' => $expired ? min(20, max(0, $attempt['expiration'] + self::BAKONG_SETTLEMENT_GRACE_SECONDS - $now)) : 0,
                ]);
            }

            $payment = $tuition->recordVerifiedBakong($student, $attempt['checkout'], $actor, $attempt['id'], $hash);

            return $this->paymentResponse($request, $student, $payment);
        }

        if ($reserved && (int) $reserved['actor'] !== (int) $actor->id) {
            $other = $reserved['attempt'];
            if (FeePayment::where('receipt_group', $other['id'])->doesntExist()
                && (now()->timestamp < $other['expiration'] + self::BAKONG_SETTLEMENT_GRACE_SECONDS || $bakong->transaction($other) !== null)) {
                $bakong->fail('A payment is already open for this student. Check the original checkout before paying again.');
            }
        }

        $checkout = $request->validate([
            'months' => 'required|integer|in:1,6,12',
            'fingerprint' => 'required|string|size:64',
            'enrollments' => 'sometimes|required|array|min:1',
            'enrollments.*' => ['required', 'string', 'distinct', 'regex:/^(group|class):[0-9]+$/'],
        ]);
        if ($attempt && FeePayment::where('receipt_group', $attempt['id'])->doesntExist()) {
            $remaining = max(0, $attempt['expiration'] - now()->timestamp);
            try {
                $transaction = $bakong->transaction($attempt);
            } catch (ValidationException $exception) {
                if ($remaining === 0) {
                    throw $exception;
                }

                return response()->json([
                    'attempt' => $attempt['id'], 'expiresIn' => $remaining,
                    'verificationMessage' => $exception->getMessage(),
                    'requestLimited' => isset($exception->errors()['bakong_limit']),
                ])->header('Cache-Control', 'private, no-store');
            }
            if ($transaction !== null || ($remaining === 0 && now()->timestamp < $attempt['expiration'] + self::BAKONG_SETTLEMENT_GRACE_SECONDS)) {
                return response()->json(['attempt' => $attempt['id'], 'status' => 'check']);
            }
            if (now()->timestamp < $attempt['expiration']) {
                $original = $attempt['checkout'];
                if (! hash_equals($original['fingerprint'], $checkout['fingerprint'])) {
                    return response()->json([
                        'attempt' => $attempt['id'],
                        'previousSelection' => true,
                        'amount' => Money::display($attempt['amount']).' '.$attempt['currency'],
                        'expiresIn' => $remaining,
                    ])->header('Cache-Control', 'private, no-store');
                }
                $quote = $tuition->quote($student, (int) $original['months'], $original['enrollments'] ?? null);
                if (! hash_equals($original['fingerprint'], $quote['fingerprint'])) {
                    $bakong->fail('The fees for the open KHQR have changed. If you already paid, check your bank receipt before trying again.');
                }

                return $this->bakongQr($attempt, $bakong);
            }
        }

        // A page restore must never issue a replacement QR.
        if ($request->filled('resume')) {
            return response()->json(['attempt' => $attempt['id'], 'status' => 'check']);
        }
        $bakong->ensureCanStart();
        $quote = $tuition->quote($student, (int) $checkout['months'], $checkout['enrollments'] ?? null);
        if (! hash_equals($quote['fingerprint'], $checkout['fingerprint'])) {
            $bakong->fail('The payment preview changed. Refresh it before generating a QR.');
        }
        $attempt = $bakong->create($quote['totals']) + ['checkout' => $checkout];
        $result = $this->bakongQr($attempt, $bakong);
        Cache::put($reservation, ['actor' => $actor->id, 'attempt' => $attempt], now()->addDay());
        $request->session()->put($key, $attempt);
        $request->session()->put("last_tuition_bakong.$actor->id", $student->id);

        return $result;
    }

    private function bakongQr(array $attempt, BakongTuitionCheckout $bakong)
    {
        return response()->json([
            'attempt' => $attempt['id'],
            'qr' => $bakong->image($attempt['payload']),
            'amount' => Money::display($attempt['amount']).' '.$attempt['currency'],
            'expiresIn' => max(0, $attempt['expiration'] - now()->timestamp),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function record(Request $request, Student $student, StudentTuitionPayment $tuition, array $data)
    {
        return $this->paymentResponse($request, $student, $tuition->record($student, $data, $request->user()));
    }

    private function paymentResponse(Request $request, Student $student, array $payment)
    {
        $request->session()->flash('student_tuition_receipts', $payment['receipts']);
        $request->session()->flash('student_tuition_invoices', $payment['invoices']);
        $request->session()->flash('success', $payment['receipts'] ? 'Student tuition payment recorded.' : 'Tuition coverage recorded. No amount was due.');
        $isParentCheckout = $request->routeIs('finance.family-payment.bakong');
        $next = route($isParentCheckout ? 'finance.family-payment' : 'finance.student-payment', ['student' => $student->id]);

        if (! $request->expectsJson()) {
            return redirect()->to($next);
        }

        $receipts = FeePayment::whereKey($payment['receipts'])->orderBy('id')->get();
        $amounts = $receipts->groupBy('currency')->map(fn ($entries, $currency) => [
            'amount' => Money::display($entries->sum(fn ($entry) => Money::cents($entry->amount))),
            'currency' => $currency,
        ])->values();

        return response()->json([
            'next' => $next.'#student-payment-invoice',
            'amounts' => $amounts,
            'receipt' => $receipts->isNotEmpty() ? route('finance.receipt', ['payment' => $receipts->first()] + ($isParentCheckout ? ['family' => 1] : [])) : null,
            'transactionReference' => $receipts->first()?->reference,
            'recordedAt' => $receipts->first()?->created_at?->translatedFormat('M j, Y · g:i A'),
        ]);
    }
}
