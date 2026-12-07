<?php

namespace App\Http\Controllers;

use App\Models\ClassGroup;
use App\Models\Fee;
use App\Models\FeePayment;
use App\Models\FeeStructure;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Services\ParentPaymentSchedule;
use App\Services\SchoolFinanceService;
use App\Services\StudentTuitionPayment;
use App\Services\TuitionPaymentCoverage;
use App\Support\Money;
use App\Support\SchoolModules;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SchoolFinanceController extends Controller
{
    public function paymentCountdown(Request $request, TuitionPaymentCoverage $coverage)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'program' => 'nullable|string|max:100',
            'grade' => 'nullable|integer',
            'session' => 'nullable|string|max:100',
            'status' => 'nullable|in:pending,due,overdue,unrecorded',
            'sort' => 'nullable|in:asc,desc',
        ]);
        $program = $filters['program'] ?? null;
        $grade = isset($filters['grade']) ? (int) $filters['grade'] : null;
        $session = $filters['session'] ?? null;
        $today = today()->toImmutable();
        $students = Student::where('status', 'active')
            ->where(fn ($query) => $query->whereNull('enrollment_date')->orWhereDate('enrollment_date', '<=', $today))
            ->search($filters['search'] ?? null)
            ->whereHas('studyClasses', fn ($query) => $query
                ->when($program, fn ($query) => $query->where('program', $program))
                ->when($session, fn ($query) => $query->where('session', $session)))
            ->with(['studyClasses.classGroup', 'user'])->orderBy('name')->orderBy('id')->get();
        $windows = $coverage->forChildren($students, $today);
        $programs = $students->toBase()->flatMap(fn (Student $student) => $student->studyClasses->toBase()
            ->filter(fn (SchoolClass $class) => $class->program
                && ($program === null || $class->program === $program)
                && ($grade === null || StudentTuitionPayment::level($class) === $grade)
                && ($session === null || $class->session === $session))
            ->groupBy('program')->map(fn ($enrollments, string $name) => [
                'student' => $student,
                'program' => $name,
                'grades' => $enrollments->map(StudentTuitionPayment::level(...))->whereNotNull()->unique()->sort(),
                'sessions' => $enrollments->pluck('session')->filter()->unique()->sort(),
                'coverage' => $windows[$student->id]->get($name),
            ])->values())
            ->map(function (array $row) use ($today) {
                $end = $row['coverage']['end'] ?? null;
                $row['status'] = match (true) {
                    $end === null => 'unrecorded',
                    $end->lt($today) => 'overdue',
                    $end->eq($today) => 'due',
                    default => 'pending',
                };

                return $row;
            })
            ->when($filters['status'] ?? null, fn ($rows, $status) => $rows->where('status', $status))
            ->sortBy([
                fn (array $left, array $right) => ($left['coverage'] === null) <=> ($right['coverage'] === null),
                ['coverage.daysLeft', $filters['sort'] ?? 'asc'],
                ['coverage.end', $filters['sort'] ?? 'asc'],
            ])
            ->values();

        $nextDue = $programs->whereIn('status', ['due', 'pending'])->min('coverage.end');
        $view = view('school.finance.payment-countdown', compact('programs', 'filters', 'nextDue'));
        if ($request->ajax()) {
            return response($view->fragment('payment-countdown-results'))->header('Cache-Control', 'private, no-store');
        }

        $classes = SchoolClass::with('classGroup')->get(['name', 'class_group_id', 'program', 'session']);

        return $view->with([
            'programOptions' => $classes->pluck('program')->filter()->unique()->sort(),
            'gradeOptions' => $classes->toBase()->map(StudentTuitionPayment::level(...))->whereNotNull()->unique()->sort(),
            'sessionOptions' => $classes->pluck('session')->filter()->unique()->sort(),
        ]);
    }

    private function invoicePeriods(): \Illuminate\Support\Collection
    {
        $coverage = DB::table('invoice_periods')->selectRaw('fee_id, count(*) as months')
            ->groupBy('fee_id')->pluck('months', 'fee_id');
        $bulk = DB::table('bulk_payment_allocations')
            ->join('bulk_payment_runs', 'bulk_payment_runs.id', '=', 'bulk_payment_allocations.bulk_payment_run_id')
            ->pluck('bulk_payment_runs.months', 'bulk_payment_allocations.fee_id');

        return $bulk->union($coverage);
    }

    private function invoicePeriod(Fee $fee, \Illuminate\Support\Collection $periods): int
    {
        return (int) ($periods[$fee->id] ?? match ($fee->payment_plan) {
            'monthly' => 1,
            'package' => 6,
            default => 0,
        });
    }

    private function familyStatus($fees): string
    {
        $hasDebt = $fees->contains(fn ($fee) => $fee->balanceCents() > 0);
        $hasPayments = $fees->contains(fn ($fee) => Money::cents($fee->paid) > 0);

        return $fees->isEmpty() ? 'no_invoices' : ($hasDebt ? ($hasPayments ? 'partially_paid' : 'unpaid') : ($hasPayments ? 'paid' : 'waived'));
    }

    public function parentDetails(Request $request, User $parent, SchoolFinanceService $service)
    {
        abort_unless($request->user()->role === 'administrator', 403);
        abort_unless($parent->role === 'parent', 404);
        $filters = $request->validate([
            'search' => 'nullable|string|max:100', 'child' => 'nullable|integer',
            'program' => 'nullable|in:Khmer,English,Chinese,Japan,legacy',
            'academic_year' => ['nullable', 'regex:/^(legacy|[0-9]{4}-[0-9]{4})$/'],
            'status' => 'nullable|in:paid,partially_paid,unpaid,overdue,waived,refunded',
            'type' => 'nullable|in:payment,opening,refund,adjustment',
            'from' => 'nullable|date_format:Y-m-d', 'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'page' => 'nullable|integer|min:1|max:100000', 'tab' => 'nullable|in:overview,history,upcoming',
        ]);
        $parent->load(['children.fees.adjustments', 'children.fees.items', 'children.fees.payments', 'children.studyClasses.classGroup']);
        if ($request->filled('child')) {
            abort_unless($parent->children->contains('id', $request->integer('child')), 404);
        }
        $fees = $parent->children->flatMap->fees->unique('id');
        $status = $this->familyStatus($fees);
        $summary = $service->summary($fees);
        $schedule = app(ParentPaymentSchedule::class)->forFamilies(new Collection([$parent]))[$parent->id];
        $allHistory = collect($schedule['history']);
        $history = $allHistory->filter(function ($entry) use ($filters) {
            if (! empty($filters['search']) && ! str_contains(mb_strtolower($entry['child'].' '.$entry['invoice']), mb_strtolower(trim($filters['search'])))) {
                return false;
            }
            foreach (['child' => 'child_id', 'type' => 'type', 'status' => 'status'] as $filter => $field) {
                if (! empty($filters[$filter]) && (string) $filters[$filter] !== (string) $entry[$field]) {
                    return false;
                }
            }
            if (! empty($filters['program']) && ($entry['program'] ?: 'legacy') !== $filters['program']) {
                return false;
            }
            if (! empty($filters['academic_year']) && ($entry['academic_year'] ?: 'legacy') !== $filters['academic_year']) {
                return false;
            }
            if (! empty($filters['from']) && (! $entry['date'] || $entry['date'] < $filters['from'])) {
                return false;
            }
            if (! empty($filters['to']) && (! $entry['date'] || $entry['date'] > $filters['to'])) {
                return false;
            }

            return true;
        })->values();
        $page = $request->integer('page', 1);
        $events = new LengthAwarePaginator($history->forPage($page, 15)->values(), $history->count(), 15, $page, ['path' => route('finance.parents.details', $parent), 'query' => $request->query()]);
        $latestPayment = $allHistory->firstWhere('type', 'payment');
        $recent = $allHistory->take(3);
        $unpaidInvoices = $fees->filter(fn ($fee) => $fee->balanceCents() > 0)->sortBy('due_date');
        $years = $fees->pluck('academic_year')->filter()->unique()->sort()->values();

        $approvedTuition = FeeStructure::where('status', 'active')->whereNotNull('approved_at')
            ->whereDate('effective_from', '<=', today())->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', today()))
            ->orderByDesc('academic_year')->orderByDesc('id')->get();
        $childEnrollments = $parent->children->mapWithKeys(function ($child) use ($approvedTuition) {
            $enrollments = $child->studyClasses->groupBy(function ($class) {
                $grade = $class->classGroup?->grade;
                if (! $grade && preg_match('/(?:Grade\s*)?(\d+)/i', $class->name, $match)) {
                    $grade = (int) $match[1];
                }

                return ($class->program ?: 'Program not recorded').'|'.($grade ?: '');
            })->map(function ($classes) use ($approvedTuition) {
                $class = $classes->first();
                $grade = $class->classGroup?->grade;
                if (! $grade && preg_match('/(?:Grade\s*)?(\d+)/i', $class->name, $match)) {
                    $grade = (int) $match[1];
                }

                return ['program' => $class->program ?: 'Program not recorded', 'grade' => $grade,
                    'sessions' => $classes->pluck('session')->filter()->unique()->join(' / '), 'session_names' => $classes->pluck('session')->filter()->unique()->values()->all(),
                    'tuition' => $grade ? $approvedTuition->first(fn ($fee) => $fee->program === $class->program && (int) $fee->grade === (int) $grade) : null];
            })->values();

            return [$child->id => $enrollments];
        });

        return response()->view('school.finance._parent-drawer', compact('parent', 'fees', 'summary', 'status', 'schedule', 'events', 'latestPayment', 'recent', 'unpaidInvoices', 'years', 'childEnrollments'))->header('Cache-Control', 'private, no-store');
    }

    public function parentReminder(Request $request, User $parent, SchoolFinanceService $service)
    {
        abort_unless($request->user()->role === 'administrator' && $parent->role === 'parent', 403);
        $data = $request->validate(['next_payment_on' => 'nullable|date_format:Y-m-d|after_or_equal:today']);
        $service->locked(function () use ($data, $parent, $request, $service) {
            $previous = DB::table('parent_payment_reminders')->where('parent_id', $parent->id)->first();
            DB::table('parent_payment_reminders')->updateOrInsert(['parent_id' => $parent->id], ['next_payment_on' => $data['next_payment_on'] ?? null, 'recorded_by' => $request->user()->id, 'created_at' => $previous?->created_at ?? now(), 'updated_at' => now()]);
            $service->audit($request->user(), 'set_next_parent_payment', 'parent', $parent->id, ['previous_date' => $previous?->next_payment_on, 'next_date' => $data['next_payment_on'] ?? null]);
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => empty($data['next_payment_on']) ? 'Payment reminder cleared.' : 'Payment reminder saved.'])->header('Cache-Control', 'private, no-store');
        }

        return back()->with('success', 'Next payment date saved.');
    }

    public function parents(Request $request, SchoolFinanceService $service)
    {
        abort_unless($request->user()->role === 'administrator', 403);
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|in:paid,partially_paid,unpaid,waived,no_invoices',
            'year' => 'nullable|integer|between:2000,2100',
            'duration' => 'nullable|in:1,6,12,not_paid',
        ]);
        $paymentYear = (int) ($filters['year'] ?? today()->year);
        $periods = $this->invoicePeriods();
        $families = User::where('role', 'parent')->with(['children.fees.adjustments', 'children.fees.items', 'children.fees.payments'])
            ->orderBy('name')->get()->map(function ($parent) use ($service, $paymentYear, $periods) {
                $fees = $parent->children->flatMap->fees;
                $currencies = $service->summary($fees);
                $status = $this->familyStatus($fees);

                $yearPayments = $fees->flatMap->payments->filter(fn ($payment) => $payment->paid_on && $payment->paid_on->year === $paymentYear && \App\Support\Money::cents($payment->amount) > 0);
                $paidDurations = $fees->filter(fn ($fee) => $fee->netCents() > 0 && $fee->balanceCents() <= 0 && $fee->payments->contains(fn ($payment) => $yearPayments->contains('id', $payment->id)))
                    ->map(fn ($fee) => $this->invoicePeriod($fee, $periods))->filter(fn ($months) => in_array($months, [1, 6, 12], true))->unique()->values();

                return compact('parent', 'currencies', 'status', 'paidDurations') + ['invoice_count' => $fees->count(), 'noYearPayments' => $yearPayments->isEmpty()];
            });
        if ($request->filled('search')) {
            $needle = mb_strtolower(trim($filters['search']));
            $families = $families->filter(fn ($family) => str_contains(mb_strtolower($family['parent']->name.' '.$family['parent']->email.' '.$family['parent']->phone), $needle)
                || $family['parent']->children->contains(fn ($child) => str_contains(mb_strtolower($child->name.' '.$child->student_number), $needle)));
        }
        $counts = $families->countBy('status');
        $durationCounts = [];
        foreach ([1, 6, 12] as $months) {
            $durationCounts[$months] = $families->filter(fn ($family) => $family['paidDurations']->contains($months))->count();
        }
        $durationCounts['not_paid'] = $families->where('noYearPayments', true)->count();
        $chartCounts = $families->countBy(fn ($family) => $family['noYearPayments']
            ? 'not_paid'
            : ($family['paidDurations']->max() ?? 'other'));
        $familyFinance = [];
        foreach ($families as $family) {
            foreach ($family['currencies'] as $currency => $totals) {
                foreach (['billed', 'paid', 'balance', 'overdue'] as $key) {
                    $familyFinance[$currency][$key] = ($familyFinance[$currency][$key] ?? 0) + $totals[$key];
                }
                foreach ($totals['trend'] as $month => $amount) {
                    $familyFinance[$currency]['trend'][$month] = ($familyFinance[$currency]['trend'][$month] ?? 0) + $amount;
                }
            }
        }
        if ($request->filled('duration')) {
            $families = $families->filter(fn ($family) => $filters['duration'] === 'not_paid' ? $family['noYearPayments'] : $family['paidDurations']->contains((int) $filters['duration']));
        }
        if ($request->filled('status')) {
            $families = $families->where('status', $filters['status']);
        }
        $page = max(1, $request->integer('page', 1));
        $families = new LengthAwarePaginator($families->forPage($page, 25)->values(), $families->count(), 25, $page, ['path' => $request->url(), 'query' => $request->query()]);
        $parentsOnPage = new Collection(collect($families->items())->pluck('parent')->all());
        $parentsOnPage->load('children.studyClasses.classGroup');
        $paymentSchedules = app(ParentPaymentSchedule::class)->forFamilies($parentsOnPage);
        $unlinked = Student::whereHas('fees')->whereDoesntHave('parent', fn ($q) => $q->where('role', 'parent'))->count();

        $bulkPlan = null;
        if (($counts['no_invoices'] ?? 0) > 0 && $counts['no_invoices'] === $counts->sum()) {
            $months = (int) $request->input('pay_months', 1);
            abort_unless(in_array($months, [1, 6, 12], true), 422);
            $bulkPlan = app(\App\Services\BulkTuitionPaymentService::class)->preview($months);
        }

        return view('school.finance.parents', compact('families', 'counts', 'unlinked', 'paymentSchedules', 'bulkPlan', 'paymentYear', 'durationCounts', 'chartCounts', 'familyFinance'));
    }

    private function visible(Request $request)
    {
        abort_unless(in_array($request->user()->role, ['administrator', 'parent', 'student']), 403);

        return SchoolModules::query('fees', $request->user())->with(['student', 'items', 'adjustments', 'payments']);
    }

    private function documentQuery(Request $request)
    {
        if (! $request->boolean('family')) {
            return $this->visible($request);
        }

        $guardian = $request->user();
        abort_unless(in_array($guardian->role, User::GUARDIAN_ROLES, true), 403);

        return Fee::whereIn('student_id', $guardian->children()->select('students.id')->getQuery())
            ->with(['student', 'items', 'adjustments', 'payments']);
    }

    public function archive(Request $request, SchoolFinanceService $service)
    {
        abort_unless($request->user()->role === 'administrator', 403);
        $request->attributes->set('finance_archive', true);

        return $this->index($request, $service);
    }

    public function index(Request $request, SchoolFinanceService $service)
    {
        if (! $request->filled('status') && $request->filled('filter')) {
            $request->merge(['status' => $request->filter === 'pending' ? 'unpaid' : $request->filter]);
        }
        $showParent = $request->user()->role === 'administrator';
        $filters = $request->validate([
            'search' => 'nullable|string|max:100', 'program' => 'nullable|string|max:30', 'grade' => 'nullable|integer|between:1,12',
            'academic_year' => ['nullable', 'regex:/^\d{4}-\d{4}$/'], 'status' => 'nullable|in:unpaid,partially_paid,paid,overdue,waived,refunded',
            'duration' => ['nullable', Rule::in($showParent ? ['1', '6', '12', 'not_paid'] : ['1', '6', '12'])],
            'report_month' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.today()->format('Y-m')],
            'report_year' => ['nullable', 'integer', 'between:1900,'.today()->year],
            'report_scope' => 'nullable|in:month,year,all',
        ]);
        $query = $this->visible($request)
            ->when($filters['search'] ?? null, function ($query, $value) use ($showParent) {
                $term = trim($value);
                $parentPattern = (preg_match('/^[\p{L}\p{M}]+$/u', $term) ? '' : '%')
                    .strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

                $query->whereHas('student', fn ($students) => $students->where(fn ($match) => $match
                    ->search($value)
                    ->when($showParent, fn ($student) => $student->orWhereHas('parent', fn ($parent) => $parent
                        ->where('role', 'parent')->whereRaw("LOWER(users.name) LIKE ? ESCAPE '!'", [$parentPattern])))));
            })
            ->when($filters['program'] ?? null, fn ($q, $v) => $q->where('program', $v))
            ->when($filters['grade'] ?? null, fn ($q, $v) => $q->where('grade', $v))
            ->when($filters['academic_year'] ?? null, fn ($q, $v) => $q->where('academic_year', $v));
        if ($request->attributes->get('finance_archive')) {
            $query->onlyTrashed();
        }
        $all = $query->orderByDesc('id')->get();
        $isParent = $request->user()->role === 'parent';
        $latestReceipt = $isParent ? $all->flatMap->payments
            ->sortBy([['paid_on', 'desc'], ['id', 'desc']])->first() : null;
        if ($isParent) {
            $all->loadMissing(['student.schoolClass', 'student.user']);
        }
        $summary = $service->summary($all);
        $feeReport = null;
        if ($showParent && ! $request->attributes->get('finance_archive')) {
            $scope = $filters['report_scope'] ?? 'month';
            $month = $filters['report_month'] ?? today()->format('Y-m');
            $year = (int) ($scope === 'month' ? substr($month, 0, 4) : ($filters['report_year'] ?? today()->year));
            $feeReport = $service->periodReport($all, $summary, $scope, $month, $year);
        }
        $studentSummaries = $request->user()->role === 'administrator' ? collect() : $all->groupBy('student_id')->map(fn ($invoices) => [
            'student' => $invoices->first()->student,
            'currencies' => $service->summary($invoices),
        ]);
        if ($request->filled('status')) {
            $all = $all->filter(fn ($fee) => $fee->payment_status === $request->status);
        }
        if (($filters['duration'] ?? null) === 'not_paid') {
            $parentIds = $all->pluck('student.parent_id')->filter()->unique()->values()->all();
            $unpaidParents = User::whereKey($parentIds)->where('role', 'parent')
                ->whereDoesntHave('children.fees', fn ($fees) => $fees->where(fn ($paid) => $paid
                    ->where('paid', '>', 0)
                    ->orWhereHas('payments', fn ($payments) => $payments->where('amount', '>', 0))))
                ->pluck('id')->flip();
            $all = $all->filter(fn (Fee $fee) => $fee->balanceCents() > 0 && $unpaidParents->has($fee->student->parent_id));
        } elseif (isset($filters['duration'])) {
            $periods = $this->invoicePeriods();
            $all = $all->filter(fn (Fee $fee) => $this->invoicePeriod($fee, $periods) === (int) $filters['duration']
                && $fee->netCents() > 0 && $fee->balanceCents() <= 0
                && $fee->payments->contains(fn (FeePayment $payment) => $payment->paid_on && Money::cents($payment->amount) > 0));
        }
        $page = max(1, $request->integer('page', 1));
        $size = $request->attributes->get('finance_export') ? max(1, $all->count()) : 25;
        if ($request->attributes->get('finance_export')) {
            $page = 1;
        }
        $fees = new LengthAwarePaginator($all->forPage($page, $size)->values(), $all->count(), $size, $page, ['path' => $request->url(), 'query' => $request->query()]);
        if ($showParent && ! $request->attributes->get('finance_export')) {
            $fees->getCollection()->loadMissing('student.parent:id,name,role');
        }

        $programRates = FeeStructure::where('status', 'active')->whereNotNull('approved_at')
            ->whereDate('effective_from', '<=', today())->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', today()))
            ->orderBy('program')->orderBy('grade')->get()->groupBy(fn ($rate) => implode('|', [$rate->program, $rate->academic_year, $rate->currency, $rate->monthly_tuition, $rate->billable_months, $rate->quarterly_tuition, $rate->packageMonths(), json_encode($rate->session_prices)]));

        return view('school.finance.index', compact('fees', 'summary', 'studentSummaries', 'programRates', 'latestReceipt', 'feeReport') + ['records' => $fees]);
    }

    public function invoice(Request $request, int $fee)
    {
        $query = $this->documentQuery($request);
        $documentContext = $request->boolean('family') ? ['family' => 1] : [];
        if (! $documentContext && $request->user()->role === 'administrator') {
            $query->withTrashed();
        }
        $fee = $query->findOrFail($fee);
        $structures = $request->user()->role === 'administrator' ? FeeStructure::whereNotNull('approved_at')->orderBy('program')->get() : collect();

        if ($request->boolean('preview')) {
            return response()->view('school.finance._invoice-preview', compact('fee'))->header('Cache-Control', 'private, no-store');
        }

        $nextPaymentDate = app(\App\Services\InvoicePaymentSchedule::class)->nextDueDate($fee);

        if ($request->user()->role === 'student') {
            return response()->view('school.finance.student-invoice', compact('fee', 'nextPaymentDate'))
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->view('school.finance.invoice', compact('fee', 'structures', 'nextPaymentDate', 'documentContext'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function receipt(Request $request, int $payment)
    {
        $payment = FeePayment::findOrFail($payment);
        $query = $this->documentQuery($request);
        $documentContext = $request->boolean('family') ? ['family' => 1] : [];
        if (! $documentContext && $request->user()->role === 'administrator') {
            $query->withTrashed();
        }
        $fee = (clone $query)->findOrFail($payment->fee_id);

        $allocations = collect();
        if ($payment->receipt_group) {
            $group = FeePayment::where('receipt_group', $payment->receipt_group)->orderBy('id')->get();
            $groupFees = $query->where('student_id', $fee->student_id)->whereKey($group->pluck('fee_id')->unique()->all())->get()->keyBy('id');
            if ($group->count() > 1 && $groupFees->count() === $group->pluck('fee_id')->unique()->count()) {
                if ($group->first()->id !== $payment->id) {
                    return redirect()->route('finance.receipt', ['payment' => $group->first()] + $documentContext);
                }
                $allocations = $group->map(fn ($entry) => ['payment' => $entry, 'fee' => $groupFees->get($entry->fee_id)]);
            }
        }

        return response()->view('school.finance.receipt', compact('fee', 'payment', 'allocations', 'documentContext'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function settings(Request $request)
    {
        $edit = $request->filled('version') ? FeeStructure::findOrFail($request->integer('version')) : null;
        $structures = FeeStructure::orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'draft' THEN 1 ELSE 2 END")
            ->orderByDesc('id')->paginate(30);
        $inactive = $structures->getCollection()->where('status', 'inactive')->keyBy('id');
        $replacements = FeeStructure::whereIn('supersedes_id', $inactive->keys())
            ->whereNotNull('approved_at')->orderByDesc('approved_at')->orderByDesc('id')->get()
            ->filter(function (FeeStructure $replacement) use ($inactive) {
                $previous = $inactive[$replacement->supersedes_id];

                return $replacement->program === $previous->program
                    && $replacement->grade === $previous->grade
                    && $replacement->academic_year === $previous->academic_year;
            })->groupBy('supersedes_id')->map->first();
        $audits = DB::table('finance_audits')->leftJoin('users', 'users.id', '=', 'finance_audits.actor_id')
            ->select('finance_audits.*', 'users.name as actor_name')->orderByDesc('finance_audits.id')->limit(30)->get();

        return view('school.finance.settings', compact('structures', 'edit', 'audits', 'replacements'));
    }

    public function saveStructure(Request $request, SchoolFinanceService $service)
    {
        $money = ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/'];
        $data = $request->validate([
            'academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'], 'program' => ['required', Rule::in(['Khmer', 'English', 'Chinese', 'Japan'])],
            'grade' => 'required|integer|between:1,12', 'currency' => 'required|in:USD,KHR',
            'monthly_tuition' => $money, 'package_months' => 'nullable|integer|in:3,6', 'quarterly_tuition' => ['nullable', 'regex:/^\d{1,9}(\.\d{1,2})?$/'], 'billable_months' => 'required|integer|between:1,12', 'semester_months' => 'required|integer|between:1,12',
            'starts_on' => 'required|date_format:Y-m-d', 'effective_from' => 'required|date_format:Y-m-d', 'effective_until' => 'nullable|date_format:Y-m-d|after_or_equal:effective_from',
            'due_day' => 'required|integer|between:1,28', 'discount' => $money, 'discount_reason' => 'nullable|string|max:255',
            'charges' => 'required|array:registration,books,uniform,examination,other', 'charges.*' => $money,
            'supersedes_id' => 'nullable|integer|exists:fee_structures,id',
        ]);
        if ((int) substr($data['academic_year'], 5) !== (int) substr($data['academic_year'], 0, 4) + 1) {
            $service->fail('Academic year must span two consecutive years.');
        }
        if ($data['program'] === 'Khmer' && $data['grade'] < 7) {
            $service->fail('Khmer fees apply to Grades 7–12.');
        }
        if ($data['program'] === 'Japan' && ! ClassGroup::where('program', 'Japan')->where('grade', $data['grade'])->exists() && ! SchoolClass::where('program', 'Japan')->where('name', 'Grade '.$data['grade'])->exists()) {
            $service->fail('Choose a grade already configured for the Japanese program.');
        }
        if (Money::cents($data['discount']) > Money::cents($data['monthly_tuition'])) {
            $service->fail('Monthly discount cannot exceed monthly tuition.');
        }
        if (Money::cents($data['discount']) > 0 && empty($data['discount_reason'])) {
            $service->fail('Give the scholarship or discount a reason.');
        }
        if ($data['semester_months'] > $data['billable_months']) {
            $service->fail('Semester months cannot exceed billable months.');
        }
        if (! empty($data['supersedes_id'])) {
            $previous = FeeStructure::findOrFail($data['supersedes_id']);
            if (! array_key_exists('quarterly_tuition', $data)) {
                $data['quarterly_tuition'] = $previous->quarterly_tuition;
            }
            $data['session_prices'] = $previous->session_prices;
            $data['package_months'] = $previous->packageMonths();
            if ($data['session_prices']) {
                foreach (['Morning', 'Afternoon'] as $session) {
                    $data['session_prices'][$session]['monthly'] = $data['monthly_tuition'];
                    $data['session_prices'][$session]['quarterly'] = $data['quarterly_tuition'];
                }
            }
        }
        $data['package_months'] ??= 6;
        $preview = new FeeStructure($data);
        foreach (['Morning', 'Afternoon', 'Evening'] as $session) {
            $quarterly = $preview->quarterlyForSession($session);
            if (Money::cents($preview->monthlyForSession($session)) < Money::cents($preview->discount) || ($quarterly !== null && intdiv(Money::cents($quarterly), $preview->packageMonths()) < Money::cents($preview->discount))) {
                $service->fail('Discount exceeds the session or package tuition.');
            }
        }
        $service->locked(function () use ($data, $request, $service) {
            $structure = FeeStructure::create($data + ['status' => 'draft', 'created_by' => $request->user()->id]);
            $service->audit($request->user(), 'draft', 'fee_structure', $structure->id, $structure->toArray());
        });

        return redirect()->route('finance.settings')->with('success', 'New fee version saved as a draft. Review and approve to activate it.');
    }

    public function approve(Request $request, FeeStructure $structure, SchoolFinanceService $service)
    {
        $service->approve($structure, $request->user());

        return back()->with('success', 'Fee version approved. Existing invoices retain their original amounts.');
    }

    public function deactivate(Request $request, FeeStructure $structure, SchoolFinanceService $service)
    {
        $service->locked(function () use ($structure, $request, $service) {
            $structure->update(['status' => 'inactive']);
            $service->audit($request->user(), 'deactivate', 'fee_structure', $structure->id, []);
        });

        return back()->with('success', 'Fee version deactivated. Issued invoices remain unchanged.');
    }

    public function proposals(Request $request, SchoolFinanceService $service)
    {
        $data = $request->validate(['academic_year' => ['required', 'regex:/^\d{4}-\d{4}$/'], 'starts_on' => 'required|date_format:Y-m-d', 'billable_months' => 'required|integer|between:1,12']);
        if ((int) substr($data['academic_year'], 5) !== (int) substr($data['academic_year'], 0, 4) + 1) {
            $service->fail('Academic year must span consecutive years.');
        }
        $service->locked(function () use ($data, $request, $service) {
            $grades = ['Khmer' => range(7, 12), 'English' => range(1, 12), 'Chinese' => range(1, 12), 'Japan' => ClassGroup::where('program', 'Japan')->pluck('grade')->unique()->all()];
            foreach ($grades as $program => $levels) {
                foreach ($levels as $grade) {
                    if (FeeStructure::where('academic_year', $data['academic_year'])->where('program', $program)->where('grade', $grade)->exists()) {
                        continue;
                    }
                    $amount = match ($program) {
                        'Khmer' => $grade <= 9 ? '25.00' : '35.00', 'English' => $grade <= 6 ? '30.00' : '40.00', 'Chinese' => '20.00', default => '25.00'
                    };
                    $structure = FeeStructure::create($data + ['program' => $program, 'grade' => $grade, 'monthly_tuition' => $amount, 'currency' => 'USD', 'semester_months' => min(6, $data['billable_months']), 'effective_from' => $data['starts_on'], 'due_day' => 10, 'charges' => array_fill_keys(['registration', 'books', 'uniform', 'examination', 'other'], '0.00'), 'discount' => '0.00', 'status' => 'draft', 'created_by' => $request->user()->id]);
                    $service->audit($request->user(), 'proposed_example', 'fee_structure', $structure->id, $structure->toArray());
                }
            }
        });

        return back()->with('success', 'Example drafts added for unconfigured grades only. No prices were activated or overwritten.');
    }

    public function billing(Request $request)
    {
        $request->validate(['search' => 'nullable|string|max:100', 'student' => 'nullable|integer|exists:students,id']);
        $students = Student::with('user')->when($request->search, fn ($q, $v) => $q->search($v))->orderBy('name')->limit(50)->get();
        $student = $request->filled('student') ? Student::with('studyClasses.classGroup')->findOrFail($request->integer('student')) : null;
        $structures = FeeStructure::where('status', 'active')->orderBy('program')->orderBy('grade')->get();

        return view('school.finance.billing', compact('students', 'student', 'structures'));
    }

    public function issue(Request $request, SchoolFinanceService $service)
    {
        $data = $request->validate(['student_id' => 'required|integer|exists:students,id', 'school_class_id' => 'required|integer|exists:school_classes,id', 'fee_structure_id' => 'required|integer|exists:fee_structures,id', 'plan' => 'required|in:monthly,quarterly,package,semester,annual,installments', 'start_month' => 'required|integer|between:1,12', 'count' => 'required|integer|between:1,12']);
        $fees = $service->issue(Student::findOrFail($data['student_id']), SchoolClass::findOrFail($data['school_class_id']), FeeStructure::findOrFail($data['fee_structure_id']), $data['plan'], (int) $data['start_month'], (int) $data['count'], $request->user());

        return redirect()->route('finance.invoice', $fees[0])->with('success', 'Invoices ready. Previously billed months were excluded.');
    }

    public function pay(Request $request, int $fee, SchoolFinanceService $service)
    {
        $data = $request->validate(['amount' => ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/'], 'request_key' => 'required|uuid', 'paid_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'method' => 'required|in:cash,bank_transfer,qr,card,other', 'reference' => 'nullable|string|max:255']);
        $payment = $service->payment(Fee::findOrFail($fee), $data, $request->user());

        return redirect()->route('finance.receipt', $payment)->with('success', 'Payment recorded.');
    }

    public function adjust(Request $request, int $fee, SchoolFinanceService $service)
    {
        $data = $request->validate(['amount' => ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/'], 'request_key' => 'required|uuid', 'kind' => 'required|in:discount,waiver,credit,charge,refund', 'reason' => 'required|string|max:500', 'fee_payment_id' => 'nullable|integer|exists:fee_payments,id']);
        $service->adjust(Fee::findOrFail($fee), $data, $request->user());

        return back()->with('success', 'Adjustment recorded in the audit history.');
    }

    public function reconcile(Request $request, int $fee, SchoolFinanceService $service)
    {
        $data = $request->validate(['coverage_type' => 'required|in:tuition,non_tuition', 'school_class_id' => 'nullable|required_if:coverage_type,tuition|integer|exists:school_classes,id', 'fee_structure_id' => 'nullable|required_if:coverage_type,tuition|integer|exists:fee_structures,id', 'start_month' => 'nullable|required_if:coverage_type,tuition|integer|between:1,12', 'end_month' => 'nullable|required_if:coverage_type,tuition|integer|between:1,12', 'reason' => 'required|string|max:500']);
        $service->reconcile(Fee::findOrFail($fee), $data, $request->user());

        return back()->with('success', 'Historical billing coverage reviewed. Original amounts and payments are unchanged.');
    }

    public function export(Request $request)
    {
        if ($request->boolean('archived')) {
            abort_unless($request->user()->role === 'administrator', 403);
            $request->attributes->set('finance_archive', true);
        }
        // Export follows the same authorization and filters as the invoice directory.
        $request->attributes->set('finance_export', true);
        $view = $this->index($request, app(SchoolFinanceService::class));
        $fees = $view->getData()['fees'];

        return response()->streamDownload(function () use ($fees) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Invoice', 'Student', 'Program', 'Grade', 'Year', 'Currency', 'Net billed', 'Paid', 'Balance', 'Status'], escape: '');
            foreach ($fees as $fee) {
                fputcsv($out, array_map(fn ($v) => preg_match('/^[=+@\-\t\r]/', (string) $v) ? "'".$v : $v, [$fee->display_number, $fee->student->name, $fee->program ?: 'Legacy', $fee->grade, $fee->academic_year, $fee->currency, Money::decimal($fee->netCents()), $fee->paid, $fee->balance, $fee->payment_status]), escape: '');
            }
            fclose($out);
        }, 'school-fees.csv', ['Content-Type' => 'text/csv']);
    }
}
