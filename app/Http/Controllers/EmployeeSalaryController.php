<?php

namespace App\Http\Controllers;

use App\Jobs\SendTelegramSchoolBalance;
use App\Services\SchoolHolidayClosure;
use App\Models\{EmployeeSalaryAttendance, EmployeeSalaryPayment, EmployeeSalaryProfile, TeacherAttendance, TeacherSessionAttendance, User};
use App\Services\EmployeeAttendanceBonus;
use App\Services\CombinedClassPay;
use App\Services\EmployeeSalaryCalculator;
use App\Services\EmployeeSalaryAdvances;
use App\Services\EmployeeSalaryDeductions;
use App\Services\EmployeeSalaryRates;
use App\Services\TeacherWeekdaySalary;
use App\Services\{TeacherLeaveReport, TeacherManagementService, TeacherSessionStops};
use App\Support\AttendanceSession;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeSalaryController extends Controller
{
    private function month(Request $request): Carbon
    {
        $data = $request->validate(['month' => 'nullable|date_format:Y-m']);

        return Carbon::createFromFormat('!Y-m', $data['month'] ?? today()->format('Y-m'));
    }

    private function teacher(User $teacher): void
    {
        abort_unless($teacher->role === 'teacher', 404);
    }

    private function assessmentDate(Carbon $month): Carbon
    {
        if ($month->gte(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH)) {
            return $month->copy();
        }
        return $month->isCurrentMonth() ? today() : $month->copy()->endOfMonth()->startOfDay();
    }

    private function settledTransitionAttendance(Carbon $month, array $ids): array
    {
        $first = Carbon::parse(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH);
        $previous = $first->copy()->subMonthNoOverflow();
        $other = match ($month->toDateString()) {
            $first->toDateString() => $previous,
            $previous->toDateString() => $first,
            default => null,
        };

        if (!$other) {
            return [];
        }
        $advances = app(EmployeeSalaryAdvances::class);
        $earlyTeachers = $advances->earlyPayoutsInMonth($ids, $previous)->keys()
            ->merge($advances->approvedEarlyRequestsInMonth($ids, $previous)->keys())->flip();
        $payments = EmployeeSalaryPayment::whereIn('teacher_id', $ids)->whereDate('salary_month', $other)
            ->get(['teacher_id', 'deduction_details']);
        if ($month->isSameMonth($previous)) {
            return $payments->pluck('teacher_id')->merge($earlyTeachers->keys())->flip()->all();
        }

        return $payments->filter(fn ($payment) => !$earlyTeachers->has($payment->teacher_id) || !empty($payment->deduction_details))
            ->pluck('teacher_id')->flip()->all();
    }

    private function salary(EmployeeSalaryProfile $profile, ?EmployeeSalaryProfile $attendanceProfile, Carbon $month, EmployeeSalaryCalculator $calculator, int $assignedMinutes, ?\Illuminate\Support\Collection $advances = null, ?int $coverageCents = null): array
    {
        $deductions = app(EmployeeSalaryDeductions::class);
        $attendanceMonth = $deductions->attendanceMonth($month);
        $from = $attendanceMonth->toDateString();
        $until = $month->copy()->addMonth()->toDateString();

        $salary = $deductions->payroll(
            $calculator->calculate($profile, $this->assessmentDate($month), $assignedMinutes,
                $calculator->settledTransitionWeekend($month, [$profile->teacher_id])->has($profile->teacher_id) ? collect() : null,
                weekendMonth: $attendanceMonth), $attendanceProfile,
            TeacherAttendance::where('teacher_id', $profile->teacher_id)->where('date', '>=', $from)->where('date', '<', $until)->get(),
            TeacherSessionAttendance::where('teacher_id', $profile->teacher_id)->where('date', '>=', $from)->where('date', '<', $until)->get(),
            EmployeeSalaryAttendance::where('teacher_id', $profile->teacher_id)->where('date', '>=', $from)->where('date', '<', $until)->get(),
            $month, $this->assessmentDate($month), isset($this->settledTransitionAttendance($month, [$profile->teacher_id])[$profile->teacher_id]),
            $coverageCents ?? app(CombinedClassPay::class)->totals([$profile->teacher_id], $month)->get($profile->teacher_id, 0),
        );
        $service = app(EmployeeSalaryAdvances::class);

        return $service->apply($salary, $advances ?? $service->outstanding([$profile->teacher_id], $this->assessmentDate($month)->min(today()), $month)->get($profile->teacher_id, collect()));
    }

    public function index(Request $request, EmployeeSalaryCalculator $calculator, TeacherManagementService $teaching)
    {
        $month = $this->month($request);
        $asOf = $this->assessmentDate($month);
        $payday = today()->isSameDay($month) && $month->gte(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH);
        $withdrawal = $request->boolean('withdrawal');
        abort_if($withdrawal && !$payday, 403);
        $request->validate(['search' => 'nullable|string|max:255', 'export' => 'nullable|in:csv']);
        $search = mb_strtolower(trim((string) $request->input('search')));
        $exporting = $request->input('export') === 'csv';
        $earlyPayments = app(EmployeeSalaryAdvances::class)->earlyPaymentsForPayroll($month);
        $teacherPopulation = User::where('role', 'teacher');
        $teacherQuery = (clone $teacherPopulation)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                ->orWhereRaw('LOWER(profile_number) LIKE ?', ['%'.$search.'%'])));

        if (!$exporting) {
            $recordedPayment = EmployeeSalaryPayment::selectRaw('1')
                ->whereColumn('teacher_id', 'users.id')->whereDate('salary_month', $month);
            $earlyIds = $earlyPayments->keys()->all();
            $earlyMatch = $earlyIds ? ' OR users.id IN ('.implode(', ', array_fill(0, count($earlyIds), '?')).')' : '';
            $teacherQuery->orderByRaw(
                'CASE WHEN EXISTS ('.$recordedPayment->toSql().')'.$earlyMatch.' THEN 1 ELSE 0 END',
                [...$recordedPayment->getBindings(), ...$earlyIds],
            );
        }

        $teacherQuery->orderBy('name')->orderBy('id');
        $teachers = $exporting ? $teacherQuery->get() : $teacherQuery
            ->paginate($withdrawal ? max(1, $teacherPopulation->count()) : 20, page: $withdrawal ? 1 : null)->withQueryString();
        $rows = $this->payrollRows($exporting ? $teachers : $teachers->getCollection(), $month, $calculator, $teaching, $earlyPayments);

        if ($exporting) {
            return response()->streamDownload(function () use ($rows) {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['Employee', 'Employee ID', 'Weekly hours', 'Present', 'Late', 'Absent', 'Excused', 'Base salary (USD)', 'Increase (USD)', 'Combined-class pay (USD)', 'Deductions (USD)', 'Net salary (USD)', 'Status'], escape: '');
                $safeText = fn ($value) => preg_match('/^[\s]*[=+@-]|^[\t\r\n]/', $value) ? "'".$value : $value;
                foreach ($rows as $row) {
                    $salary = $row['salary'];
                    fputcsv($output, [
                        $safeText($row['teacher']->name), $safeText($row['teacher']->profile_number ?? ''),
                        $row['weekly_hours'], ...collect(['present', 'late', 'absent', 'excused'])->map(fn ($status) => $row['attendance']->get($status, 0))->all(),
                        $salary ? Money::decimal($salary['base_cents']) : '',
                        $salary ? Money::decimal($salary['raise_cents']) : '',
                        $salary ? Money::decimal($salary['combined_class_cents']) : '',
                        $salary ? Money::decimal($salary['deduction_cents']) : '',
                        $salary ? Money::decimal($salary['total_cents']) : '',
                        $row['payment'] ? 'Paid' : ($row['paid_early'] ? 'Paid early' : ($row['profile'] ? 'Not recorded' : 'Setup needed')),
                    ], escape: '');
                }
                fclose($output);
            }, 'teacher-payroll-'.$month->format('Y-m').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        [$missingSalaryMonths, $salaryHistory] = $this->salaryMonthHistory($teachers->getCollection()->modelKeys(), $month);
        $statusTeachers = (clone $teacherPopulation)->orderBy('name')->orderBy('id')->get();
        $teacherCount = $statusTeachers->count();
        $payments = EmployeeSalaryPayment::whereIn('teacher_id', $statusTeachers->modelKeys())
            ->whereDate('salary_month', $month)->get(['teacher_id', 'total_cents'])->keyBy('teacher_id');
        [$paidTeachers, $unrecordedTeachers] = $statusTeachers->partition(
            fn (User $teacher) => $payments->has($teacher->id) || $earlyPayments->has($teacher->id),
        );
        $recorded = (object) [
            'paid_count' => $paidTeachers->count(),
            'paid_cents' => $payments->sum('total_cents') + $earlyPayments->sum(),
        ];
        $statusProfiles = EmployeeSalaryProfile::whereIn('teacher_id', $statusTeachers->modelKeys())
            ->get(['teacher_id', 'day_sessions', 'evening_sessions'])->keyBy('teacher_id');

        $unrecordedRows = $this->payrollRows($unrecordedTeachers, $month, $calculator, $teaching, $earlyPayments);
        $unrecordedAmounts = $unrecordedRows->pluck('salary.total_cents', 'teacher.id');
        $payableTeachers = $month->lte(today())
            ? $unrecordedRows->filter(fn ($row) => ($row['weekly_hours'] > 0 || $row['weekend_work_hours'] > 0)
                && ($row['salary']['gross_cents'] ?? 0) > 0 && ($row['salary']['total_cents'] ?? 0) > 0)
                ->pluck('teacher.id')->flip()
            : collect();
        $earningMonth = app(EmployeeSalaryDeductions::class)->attendanceMonth($month);

        return view('school.salaries.index', compact('month', 'teachers', 'rows', 'asOf', 'teacherCount', 'recorded',
            'payday', 'paidTeachers', 'unrecordedTeachers', 'statusProfiles', 'missingSalaryMonths', 'salaryHistory', 'payableTeachers', 'unrecordedAmounts', 'earningMonth') + [
            'weekendOptions' => $this->weekendCalculatorOptions($calculator),
            'weekdayOptions' => $this->weekdayCalculatorOptions($calculator, $month, (clone $teacherPopulation)->orderBy('name')->pluck('name', 'id')),
            'salaryRates' => collect([5, 10, 20, 40, 50])->mapWithKeys(
                fn ($hours) => [$hours => $calculator->estimatedWeekdayBaseCents($hours * 60, $month)],
            ),
        ]);
    }

    private function salaryMonthHistory(array $teacherIds, Carbon $selectedMonth): array
    {
        $end = $selectedMonth->copy()->min(today()->startOfMonth());
        $profiles = EmployeeSalaryProfile::whereIn('teacher_id', $teacherIds)->get()->keyBy('teacher_id');
        $firstWorked = collect();
        foreach ([TeacherAttendance::class, TeacherSessionAttendance::class, EmployeeSalaryAttendance::class] as $model) {
            $dates = $model::whereIn('teacher_id', $teacherIds)->whereIn('status', ['present', 'late'])
                ->groupBy('teacher_id')->selectRaw('teacher_id, MIN(date) AS first_worked')->pluck('first_worked', 'teacher_id');
            foreach ($dates as $id => $date) {
                $firstWorked[$id] = min($firstWorked->get($id, $date), $date);
            }
        }

        $recorded = EmployeeSalaryPayment::whereIn('teacher_id', $teacherIds)->where('salary_month', '<=', $end)
            ->get(['teacher_id', 'salary_month', 'total_cents'])->groupBy('teacher_id');
        $early = \App\Models\SchoolExpense::whereIn('employee_id', $teacherIds)->where('recover_from_month', '<', $end)
            ->get(['employee_id', 'recover_from_month', 'amount'])->groupBy('employee_id');

        $deductions = app(EmployeeSalaryDeductions::class);
        $missing = [];
        foreach ($profiles as $id => $profile) {
            $start = $profile->service_started_on->copy()->startOfMonth();
            if ($firstWorked->has($id)) {
                $start = $start->min(Carbon::parse($firstWorked[$id])->startOfMonth());
            }

            $paymentMonths = $recorded->get($id, collect())->pluck('salary_month');
            $paidMonths = $paymentMonths->concat($paymentMonths->map(fn ($month) => $deductions->attendanceMonth($month)))
                ->concat($early->get($id, collect())->pluck('recover_from_month'))
                ->map(fn ($date) => Carbon::parse($date)->format('Y-m'))->flip();
            for ($month = $start; $month->lt($end); $month->addMonthNoOverflow()) {
                if (! $paidMonths->has($month->format('Y-m'))) {
                    $missing[$id][] = $month->copy();
                }
            }
        }

        $history = [];
        foreach ($teacherIds as $id) {
            $monthlyPayments = $recorded->get($id, collect())
                ->filter(fn ($payment) => $payment->salary_month->lt($end))
                ->keyBy(fn ($payment) => $payment->salary_month->format('Y-m'));
            $monthlyEarly = $early->get($id, collect())->groupBy(fn ($payment) => Carbon::parse($payment->recover_from_month)->format('Y-m'));
            $history[$id] = $monthlyPayments->keys()->merge($monthlyEarly->keys())->unique()->sortDesc()
                ->mapWithKeys(fn ($month) => [$month => [
                    'recorded' => $monthlyPayments->get($month)?->total_cents,
                    'early' => $monthlyEarly->get($month, collect())->sum(fn ($payment) => Money::cents($payment->amount)),
                ]])->all();
        }

        return [$missing, $history];
    }

    private function weekendCalculatorOptions(EmployeeSalaryCalculator $calculator): Collection
    {
        $weekendPeriods = $calculator->weekendWorkPeriods();
        $weekendTeachers = User::where('role', 'teacher')->whereIn('id', $weekendPeriods->keys())->orderBy('name')->get(['id', 'name']);
        $weekendSettings = app(\App\Services\TeacherWeekendSalary::class)->settingsFor($weekendTeachers->modelKeys(), today());
        return $weekendTeachers->map(function (User $teacher) use ($weekendPeriods, $weekendSettings) {
            $setting = $weekendSettings->get($teacher->id);
            $dailyMinutes = $weekendPeriods[$teacher->id]->groupBy('weekday')
                ->map(fn ($periods) => TeacherManagementService::workingMinutes($periods))->max();

            return [
                'id' => $teacher->id,
                'name' => $teacher->name,
                'rate' => Money::decimal($setting->hourly_cents ?? app(EmployeeSalaryRates::class)->amounts()['weekend_hourly']),
                'hours' => round(($setting->daily_minutes ?? $dailyMinutes) / 60, 2),
            ];
        });

    }

    private function weekdayCalculatorOptions(EmployeeSalaryCalculator $calculator, Carbon $month, Collection $names): Collection
    {
        $rate = app(EmployeeSalaryRates::class)->weekdayHourly($month);
        if ($rate === null) {
            return collect();
        }

        $attendanceMonth = app(EmployeeSalaryDeductions::class)->attendanceMonth($month);
        $custom = DB::table('teacher_weekday_salary_settings')->whereDate('effective_month', '<=', $attendanceMonth)->pluck('teacher_id');
        $names = $names->except($custom->all());
        $ids = $names->keys()->all();
        $minutes = $calculator->assignedMinutes($ids);
        $profiles = EmployeeSalaryProfile::whereIn('teacher_id', $ids)->get()->keyBy('teacher_id');
        $payments = EmployeeSalaryPayment::whereIn('teacher_id', $ids)->whereDate('salary_month', $month)->get()->keyBy('teacher_id');
        $stops = app(TeacherSessionStops::class);
        $history = $stops->history($ids);

        return $names->map(function ($name, $id) use ($calculator, $month, $rate, $minutes, $profiles, $payments, $stops, $history) {
            [$profile, $weeklyMinutes] = $stops->payrollAt($history->get($id, collect()), $month, $profiles->get($id), $minutes->get($id, 0));
            $settings = $payments->get($id) ?? $profile;
            if (!$settings || !$weeklyMinutes) {
                return null;
            }

            $monthMinutes = $calculator->scheduledWeekdayMinutes($settings, $month, $weeklyMinutes);

            return ['name' => $name, 'weeklyMinutes' => $weeklyMinutes, 'monthMinutes' => $monthMinutes,
                'cents' => (int) round($monthMinutes * $rate / 60)];
        })->filter();
    }

    public function paydaySalaryTotals(): ?array
    {
        $month = today();
        if ($month->day !== 1 || $month->lt(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH)) {
            return null;
        }

        $earlyPayments = app(EmployeeSalaryAdvances::class)->earlyPaymentsForPayroll($month);
        $rows = $this->payrollRows(
            User::where('role', 'teacher')->get(), $month, app(EmployeeSalaryCalculator::class),
            app(TeacherManagementService::class), $earlyPayments,
        );

        $remaining = $rows->reject('paid_early')->whereNull('payment')->sum('salary.total_cents');
        $paid = $rows->sum('payment.total_cents') + $earlyPayments->sum();

        return ['total' => $remaining + $paid, 'paid' => $paid, 'remaining' => $remaining];
    }

    private function payrollRows(\Illuminate\Database\Eloquent\Collection $teachers, Carbon $month, EmployeeSalaryCalculator $calculator, TeacherManagementService $teaching, \Illuminate\Support\Collection $earlyPayments): \Illuminate\Support\Collection
    {
        $asOf = $this->assessmentDate($month);
        $profiles = EmployeeSalaryProfile::whereIn('teacher_id', $teachers->modelKeys())->get()->keyBy('teacher_id');
        $payments = EmployeeSalaryPayment::whereIn('teacher_id', $teachers->modelKeys())->whereDate('salary_month', $month)->get()->keyBy('teacher_id');
        $deductions = app(EmployeeSalaryDeductions::class);
        $legacy = $this->settledTransitionAttendance($month, $teachers->modelKeys());
        $range = [$deductions->attendanceMonth($month)->toDateString(), $month->copy()->endOfMonth()->toDateString()];
        $attendance = TeacherAttendance::whereIn('teacher_id', $teachers->modelKeys())->whereBetween('date', $range)->get()->groupBy('teacher_id');
        $scans = TeacherSessionAttendance::whereIn('teacher_id', $teachers->modelKeys())->whereBetween('date', $range)->get()->groupBy('teacher_id');
        $overrides = EmployeeSalaryAttendance::whereIn('teacher_id', $teachers->modelKeys())->whereBetween('date', $range)->get()->groupBy('teacher_id');
        $teachingMinutes = $calculator->assignedMinutes($teachers->modelKeys());
        $stops = app(TeacherSessionStops::class);
        $stopHistory = $stops->history($teachers->modelKeys());
        $weeklyLimits = DB::table('teacher_profiles')->whereIn('teacher_id', $teachers->modelKeys())->pluck('weekly_minutes', 'teacher_id');
        $weekdayPeriods = DB::table('teacher_working_periods')->whereIn('teacher_id', $teachers->modelKeys())
            ->whereNotIn('weekday', EmployeeSalaryCalculator::WEEKEND_DAYS)->get()->groupBy('teacher_id');
        $weekendPeriods = $calculator->weekendWorkPeriods($teachers->modelKeys());
        $workPeriods = $weekdayPeriods->keys()->merge($weekendPeriods->keys())->unique()->mapWithKeys(fn ($id) =>
            [$id => $weekdayPeriods->get($id, collect())->concat($weekendPeriods->get($id, collect()))]);
        $weekendMonth = $deductions->attendanceMonth($month);
        $settledWeekend = $calculator->settledTransitionWeekend($month, $teachers->modelKeys());
        $weekendSettings = app(\App\Services\TeacherWeekendSalary::class)->settingsFor($teachers->modelKeys(), $weekendMonth);
        $advanceService = app(EmployeeSalaryAdvances::class);
        $advances = $advanceService->outstanding($teachers->modelKeys(), $asOf->min(today()), $month);
        $coverage = app(CombinedClassPay::class)->totals($teachers->modelKeys(), $month);
        return $teachers->map(function ($teacher) use ($profiles, $payments, $attendance, $calculator, $asOf, $scans, $overrides, $teaching, $teachingMinutes, $weeklyLimits, $workPeriods, $weekendSettings, $weekendMonth, $settledWeekend, $stops, $stopHistory, $month, $advanceService, $advances, $deductions, $legacy, $earlyPayments, $coverage) {
            $currentWorkProfile = $profiles->get($teacher->id);
            $profile = $currentWorkProfile;
            $payment = $payments->get($teacher->id);
            [$attendanceProfile] = $stops->payrollAt($stopHistory->get($teacher->id, collect()), $deductions->attendanceMonth($month), $profile, 0);
            [$profile, $assignedMinutes] = $stops->payrollAt($stopHistory->get($teacher->id, collect()), $month, $profile, $teachingMinutes->get($teacher->id, 0));
            $workSessions = $payment ?? $profile;
            $weeklyHours = $workSessions
                ? $calculator->weeklyWorkHours($workSessions->day_sessions, $workSessions->evening_sessions)
                : null;
            $periods = $workPeriods->get($teacher->id, collect());
            $weekendHours = $payment ? 0 : $teaching::workingMinutes($periods->whereIn('weekday', ['Saturday', 'Sunday'])) / 60;
            if ($weekendHours > 0) $weeklyHours = $teaching::workingMinutes($periods) / 60;
            $calculation = ! $payment && $profile ? $calculator->calculate($profile, $asOf, $assignedMinutes, $settledWeekend->has($teacher->id) ? collect() : $periods, $weekendSettings, $weekendMonth) : null;

            $salary = $payment ? $payment->only(['base_cents', 'raise_cents', 'total_cents', 'deduction_cents', 'combined_class_cents', 'weekend_cents', 'homeroom_cents']) : ($profile ? $advanceService->apply($deductions->payroll(
                $calculation, $attendanceProfile, $attendance->get($teacher->id, collect()),
                $scans->get($teacher->id, collect()), $overrides->get($teacher->id, collect()), $month, $asOf, isset($legacy[$teacher->id]),
                $coverage->get($teacher->id, 0),
            ), $advances->get($teacher->id, collect())) : null);

            return ['teacher' => $teacher, 'profile' => $profile, 'payment' => $payment, 'current_work_profile' => $currentWorkProfile,
                'paid_early' => $earlyPayments->has($teacher->id) && !isset($salary['weekday_earnings_cents']),
                'weekly_hours' => $assignedMinutes / 60,
                'weekly_work_hours' => $weeklyHours,
                'weekend_work_hours' => $weekendHours,
                'full_salary_cents' => $payment ? $calculator->fullSalaryCents($payment) : ($salary['full_salary_cents'] ?? null),
                'weekly_limit' => $weeklyHours ?? ($weeklyLimits->get($teacher->id) ?? $teaching->defaultLimit($teacher->program)) / 60,
                'salary' => $salary,
                'attendance' => $deductions->counts(...array_map(
                    fn ($records) => $records->get($teacher->id, collect())->filter(fn ($record) => $record->date->isSameMonth($month)),
                    [$attendance, $scans, $overrides],
                ))];
        });
    }

    public function teacherReports(Request $request, EmployeeSalaryCalculator $calculator, \App\Services\EmployeeSalaryDeductions $deductions)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:255',
            'weekly_hours' => 'nullable|numeric|decimal:0,2|min:0',
            'report' => 'nullable|in:all,salary,leave,weekend,attendance',
            'year' => 'nullable|integer|between:1900,9999',
            'teacher' => 'nullable|integer',
            'program' => ['nullable', Rule::in(\App\Models\Program::names())],
        ]);
        $filters['session'] = AttendanceSession::selected($request);
        $filters['report'] ??= 'all';
        $month = $this->month($request);
        if ($filters['report'] === 'leave' && isset($filters['year'])) {
            $selectedYear = (int) $filters['year'];
            $month = today()->setDate($selectedYear, $selectedYear === today()->year ? today()->month : 12, 1);
        }
        if ($request->ajax() && $request->header('X-Salary-Calculator') === '1') {
            $names = User::where('role', 'teacher')->orderBy('name')->pluck('name', 'id');

            return response()->view('school.salaries._calculator', [
                'month' => $month,
                'weekdayOptions' => $this->weekdayCalculatorOptions($calculator, $month, $names),
                'weekendOptions' => $this->weekendCalculatorOptions($calculator),
            ])->header('Cache-Control', 'private, no-store');
        }
        $asOf = $this->assessmentDate($month);
        $year = [$month->copy()->startOfYear()->toDateString(), $month->copy()->endOfYear()->toDateString()];
        $teacherOptions = User::where('role', 'teacher')->orderBy('name')->orderBy('id')->get(['id', 'name', 'profile_number']);
        $search = mb_strtolower(trim($filters['search'] ?? ''));
        $latestPayment = EmployeeSalaryPayment::select('id')->whereColumn('teacher_id', 'users.id')
            ->whereDate('salary_month', $month)->orderByDesc('id')->limit(1);
        $attendanceRecord = $filters['report'] === 'attendance';
        $monthStart = $month->toDateString();
        $nextMonth = $month->copy()->addMonth()->toDateString();
        $calendarDays = collect(range(1, $month->daysInMonth))->map(fn ($day) => $month->copy()->day($day));
        $weekdays = $calendarDays->filter(fn (Carbon $date) => $date->isWeekday());
        $recordedScans = TeacherSessionAttendance::query()
            ->whereIn('date', $weekdays->map->toDateString())
            ->when($filters['session'], fn ($query, $session) => $query->whereIn('session', AttendanceSession::scanNames($session)))
            ->where(fn ($query) => $query->whereNotNull('scanned_at')->orWhere('admin_confirmed', true));
        $teacherHasScan = (clone $recordedScans)->whereColumn('teacher_id', 'users.id')->selectRaw('1')->toBase();
        $adminPresent = TeacherAttendance::query()
            ->where('date', '>=', $monthStart)->where('date', '<', $nextMonth)
            ->where('status', 'present')
            ->whereIn('recorded_by', User::where('role', 'administrator')->select('id'));
        $teacherQuery = AttendanceSession::teachers(User::where('role', 'teacher'), $attendanceRecord ? null : $filters['session'])
            ->when($attendanceRecord && $filters['session'], function ($query) use ($filters, $recordedScans) {
                $session = $filters['session'];
                $query->where(function ($teachers) use ($session, $recordedScans) {
                    AttendanceSession::teachers($teachers, $session)
                        ->orWhereIn('users.id', (clone $recordedScans)->select('teacher_id'));
                });
            })
            ->when($filters['report'] === 'weekend', function ($query) use ($month, $calculator) {
                $query->where(function ($teachers) use ($month, $calculator) {
                    $teachers->whereIn('users.id', DB::table('teacher_working_periods')
                        ->whereIn('weekday', EmployeeSalaryCalculator::WEEKEND_DAYS)->where('unavailable', false)->select('teacher_id'))
                        ->orWhereIn('users.id', $calculator->weekendLessons()->select('teacher_id'))
                        ->orWhereIn('users.id', EmployeeSalaryPayment::whereDate('salary_month', $month)->where('weekend_cents', '>', 0)->select('teacher_id'));
                });
            })
            ->when($filters['report'] === 'leave' && $month->year !== today()->year, function ($query) use ($year, $month) {
                $query->where(function ($teachers) use ($year, $month) {
                    $teachers->whereIn('users.id', TeacherAttendance::whereBetween('date', $year)->select('teacher_id'))
                        ->orWhereIn('users.id', TeacherSessionAttendance::whereBetween('date', $year)->select('teacher_id'))
                        ->orWhereIn('users.id', EmployeeSalaryAttendance::whereBetween('date', $year)->select('teacher_id'))
                        ->orWhereIn('users.id', EmployeeSalaryPayment::whereBetween('salary_month', $year)->select('teacher_id'))
                        ->orWhereIn('users.id', \App\Models\TeacherSessionStop::whereNotNull('applied_at')
                            ->whereNotNull('snapshot')
                            ->whereDate('effective_on', '>=', $month->copy()->startOfYear()->addMonth())
                            ->whereDate('effective_on', '<=', $month->copy()->startOfYear()->addYear())
                            ->select('teacher_id'));
                });
            })
            ->when($filters['teacher'] ?? null, fn ($query, $teacherId) => $query->whereKey($teacherId))
            ->when($filters['program'] ?? null, fn ($query, $program) => $query->withTeachingProgram($program, $filters['session']))
            ->when($search !== '', fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%']))
            ->when(!$attendanceRecord && $filters['report'] !== 'leave', fn ($query) => $query->orderByRaw(
                'COALESCE(('.$latestPayment->toSql().'), 0) DESC',
                $latestPayment->getBindings(),
            ))
            ->when($attendanceRecord, fn ($query) => $query->orderByRaw(
                'CASE WHEN EXISTS ('.$teacherHasScan->toSql().') THEN 0 ELSE 1 END',
                $teacherHasScan->getBindings(),
            ))
            ->orderBy('name')->orderBy('id');
        $stops = app(TeacherSessionStops::class);
        if (isset($filters['weekly_hours'])) {
            $candidateIds = (clone $teacherQuery)->reorder()->pluck('users.id');
            $candidateMinutes = $calculator->assignedMinutes($candidateIds->all());
            $candidateHistory = $stops->history($candidateIds->all());
            $matchingIds = $candidateIds->filter(function ($id) use ($stops, $candidateHistory, $candidateMinutes, $month, $filters) {
                [, $minutes] = $stops->payrollAt($candidateHistory->get($id, collect()), $month, null, $candidateMinutes->get($id, 0));

                return round($minutes / 60, 2) === (float) $filters['weekly_hours'];
            });
            $teacherQuery->whereIn('users.id', $matchingIds);
        }
        $teachers = $teacherQuery->paginate($attendanceRecord ? 30 : 25)->withQueryString();
        $ids = $teachers->modelKeys();
        if ($attendanceRecord) {
            $scans = $recordedScans->whereIn('teacher_id', $ids)
                ->orderBy('scanned_at')->get();
            $teachersById = $teachers->getCollection()->keyBy('id');
            $scanAttendance = app(\App\Services\TeacherScanAttendance::class);
            $scansBySession = $scans->keyBy(fn ($scan) => $scan->teacher_id.'|'.$scan->date->toDateString().'|'.$scan->session);
            foreach ($adminPresent->whereIn('teacher_id', $ids)->get() as $mark) {
                if ($mark->date->isWeekend()) continue;
                $date = $mark->date->toDateString();
                foreach ($scanAttendance->sessions($teachersById->get($mark->teacher_id), $date) as $session => $times) {
                    if ($filters['session'] && !in_array($session, AttendanceSession::scanNames($filters['session']), true)) continue;
                    $key = $mark->teacher_id.'|'.$date.'|'.$session;
                    if ($scansBySession->has($key)) continue;
                    $scansBySession->put($key, new TeacherSessionAttendance([
                        'teacher_id' => $mark->teacher_id, 'date' => $date, 'session' => $session,
                        'scheduled_start' => $times['start'], 'scheduled_end' => $times['end'],
                        'admin_confirmed' => true, 'from_present_mark' => true,
                    ]));
                }
            }
            $scans = $scansBySession->groupBy(['teacher_id', fn (TeacherSessionAttendance $scan) => $scan->date->day]);
            $excusedDays = TeacherAttendance::whereIn('teacher_id', $ids)
                ->where('date', '>=', $monthStart)->where('date', '<', $nextMonth)
                ->where('status', 'excused')
                ->get(['teacher_id', 'date'])
                ->groupBy('teacher_id')
                ->map(fn ($marks) => $marks->keyBy(fn (TeacherAttendance $mark) => $mark->date->day));
            $calendar = app(SchoolHolidayClosure::class);
            $holidayNames = $calendarDays->mapWithKeys(fn (Carbon $date) => [$date->day => $calendar->calendarHoliday($date)]);
            $daysOff = $calendar->daysOff();
            $view = view('school.salaries.teacher-reports', compact('month', 'teachers', 'scans', 'excusedDays', 'filters', 'teacherOptions', 'calendarDays', 'holidayNames', 'daysOff'));

            return $this->teacherReportResponse($request, $view);
        }
        $profiles = EmployeeSalaryProfile::whereIn('teacher_id', $ids)->get()->keyBy('teacher_id');
        $payments = EmployeeSalaryPayment::whereIn('teacher_id', $ids)->whereDate('salary_month', $month)->get()->keyBy('teacher_id');
        $attendanceFrom = min($year[0], $deductions->attendanceMonth($month)->toDateString());
        $attendanceUntil = $month->copy()->startOfYear()->addYear()->toDateString();
        $daily = TeacherAttendance::whereIn('teacher_id', $ids)->where('date', '>=', $attendanceFrom)->where('date', '<', $attendanceUntil)->get()->groupBy('teacher_id');
        $sessions = TeacherSessionAttendance::whereIn('teacher_id', $ids)->where('date', '>=', $attendanceFrom)->where('date', '<', $attendanceUntil)->get()->groupBy('teacher_id');
        $overrides = EmployeeSalaryAttendance::whereIn('teacher_id', $ids)->where('date', '>=', $attendanceFrom)->where('date', '<', $attendanceUntil)->get()->groupBy('teacher_id');
        $minutes = $calculator->assignedMinutes($ids);
        $bonus = app(EmployeeAttendanceBonus::class);
        $requiredMonths = $bonus->requiredServiceMonths();
        $showLeave = in_array($filters['report'], ['all', 'leave'], true);
        $bonusTimetables = $showLeave ? $bonus->timetables($ids, $month->year) : collect();
        $bonusPayments = $showLeave ? EmployeeSalaryPayment::whereIn('teacher_id', $ids)->whereBetween('salary_month', $year)
            ->get()->groupBy('teacher_id')->map(fn ($entries) => $entries->keyBy(fn ($entry) => $entry->salary_month->month)) : collect();
        $closedDates = $showLeave ? $bonus->closedDates(app(SchoolHolidayClosure::class)) : [];
        $stopHistory = $stops->history($ids);
        $leave = app(TeacherLeaveReport::class);
        $advanceService = app(EmployeeSalaryAdvances::class);
        $advances = $advanceService->outstanding($ids, $asOf->min(today()), $month);
        $legacy = $this->settledTransitionAttendance($month, $ids);
        $earlyPayouts = $advanceService->earlyPayoutsInMonth($ids, $month);
        $approvedEarlyRequests = $advanceService->approvedEarlyRequestsInMonth($ids, $month);
        $coverage = app(CombinedClassPay::class)->totals($ids, $month);
        $weekendPeriods = $calculator->weekendWorkPeriods($ids);
        $showWeekend = $filters['report'] === 'weekend';
        $showWeekday = !$showWeekend && $filters['report'] !== 'leave';
        $settledWeekend = $calculator->settledTransitionWeekend($month, $ids);
        $reports = $teachers->getCollection()->map(function (User $teacher) use ($month, $asOf, $profiles, $payments, $daily, $sessions, $overrides, $minutes, $calculator, $deductions, $bonus, $showLeave, $bonusTimetables, $bonusPayments, $closedDates, $stops, $stopHistory, $leave, $requiredMonths, $advanceService, $advances, $legacy, $earlyPayouts, $approvedEarlyRequests, $coverage, $weekendPeriods, $showWeekend, $showWeekday, $settledWeekend) {
            $id = $teacher->id;
            $profile = $profiles->get($id);
            $payment = $payments->get($id);
            $configuredSessions = $this->reportConfiguredSessions($teacher, $month);
            $daySessions = $configuredSessions['day'] ?? $profile?->day_sessions;
            $eveningSessions = $configuredSessions['evening'] ?? $profile?->evening_sessions;
            $currentWeeklyHours = $daySessions === null ? null : $calculator->weeklyWorkHours($daySessions, $eveningSessions);
            $referenceMinutes = $teacher->teacher_session_programs
                ? app(\App\Services\TeachingAttendance::class)->additionalWeekdayTimetableMinutes($teacher, \App\Support\AcademicYear::current())
                : 0;
            $currentTimetableMinutes = $minutes->get($id, 0) + $referenceMinutes;
            $history = $stopHistory->get($id, collect());
            [$salaryProfile, $salaryMinutes] = $stops->payrollAt($history, $month, $profile, $minutes->get($id, 0));
            $byMonth = fn ($record) => $record->date->month;
            $inYear = fn ($record) => $record->date->year === $month->year;
            $dailyMonths = $daily->get($id, collect())->filter($inYear)->groupBy($byMonth);
            $sessionMonths = $sessions->get($id, collect())->filter($inYear)->groupBy($byMonth);
            $overrideMonths = $overrides->get($id, collect())->filter($inYear)->groupBy($byMonth);
            $attendanceMonth = $deductions->attendanceMonth($month);
            [$attendanceProfile] = $stops->payrollAt($history, $attendanceMonth, $profile, 0);
            $marks = array_map(fn ($records) => $records->get($id, collect())
                ->filter(fn ($record) => $record->date->isSameMonth($attendanceMonth)), [$daily, $sessions, $overrides]);
            $weekendWork = $weekendPeriods->get($id, collect());
            $weekendSummary = $this->reportWeekendWork($weekendWork);
            $weekendAttendanceFrom = $attendanceProfile?->service_started_on->copy()->max($attendanceMonth);
            $weekendCounts = $showWeekend
                ? $deductions->weekendSlipCounts(
                    $teacher, $weekendWork, $marks[0], $marks[1], $marks[2],
                    $attendanceMonth->copy()->endOfMonth()->min($asOf), $weekendAttendanceFrom,
                )
                : collect();
            $weekendDaysWorked = $weekendCounts->get('worked', 0);
            $weekdayMarks = array_map(fn ($records) => $records->reject(fn ($record) => $record->date->isWeekend()), $marks);
            $hasWeekdayWork = $showWeekday && ($salaryMinutes > 0 || $referenceMinutes > 0
                || app(TeacherWeekdaySalary::class)->settings($id, $month) !== null);
            $workedDays = 0;
            $earnedThisMonth = null;
            $forgotScanThisMonth = 0;
            if ($showWeekday) {
                $through = today();
                $salaryMonthMarks = array_map(fn ($records) => $records->get($id, collect())->filter(
                    fn ($record) => $record->date->isSameMonth($month) && $record->date->isWeekday() && $record->date->lte($through),
                ), [$daily, $sessions, $overrides]);
                if ($hasWeekdayWork) {
                    $workedDays = $deductions->slipCounts(...[...$salaryMonthMarks, $payment ?? $salaryProfile])->get('worked');
                }
                if ($salaryProfile) {
                    $forgotScanThisMonth = $deductions->forgotScanDeductions(
                        $salaryProfile, $month, $through, $salaryMonthMarks[1], $salaryMonthMarks[2], $salaryMonthMarks[0],
                    )->sum('forgot_scan_cents');
                    $earnedThisMonth = app(TeacherWeekdaySalary::class)->completedSessionPay(
                        $teacher, $salaryProfile, $month, ...$salaryMonthMarks,
                    );
                }
            }
            $salary = $salaryProfile && !$payment ? $advanceService->apply($deductions->payroll(
                $calculator->calculate($salaryProfile, $asOf, $salaryMinutes, $settledWeekend->has($id) ? collect() : $weekendPeriods->get($id), weekendMonth: $attendanceMonth), $attendanceProfile,
                $daily->get($id, collect()), $sessions->get($id, collect()), $overrides->get($id, collect()), $month, $asOf, isset($legacy[$id]),
                $coverage->get($id, 0),
            ), $advances->get($id, collect())) : null;

            $report = compact('teacher', 'payment', 'salary', 'workedDays', 'hasWeekdayWork') + [
                'paidExcuseDays' => $hasWeekdayWork ? $daily->get($id, collect())->filter(
                    fn (TeacherAttendance $record) => $record->date->isSameMonth($month)
                        && $record->date->isWeekday() && $record->isPaidExcuse(),
                )->count() : 0,
                'earlyPayout' => $earlyPayouts->get($id),
                'earlyPayoutAwaiting' => $approvedEarlyRequests->has($id),
                'counts' => $showWeekend
                    ? $weekendCounts
                    : ($hasWeekdayWork ? $deductions->slipCounts($weekdayMarks[0], $weekdayMarks[1], $weekdayMarks[2], $attendanceMonth->isSameMonth($month) ? ($payment ?? $salaryProfile) : $attendanceProfile) : collect()),
                'work' => $this->reportWork($payment ?? $salaryProfile, $salaryMinutes, $calculator, $asOf, $requiredMonths),
                'currentSessionCount' => $currentWeeklyHours === null ? null : $daySessions + $eveningSessions,
                'currentWeeklyHours' => $currentWeeklyHours,
                'hasConfiguredSessions' => $configuredSessions !== null,
                'currentFullSalaryEstimate' => $payment && $profile
                    && $currentWeeklyHours !== $calculator->weeklyWorkHours($payment->day_sessions, $payment->evening_sessions)
                        ? $calculator->estimatedWeekdayBaseCents($currentWeeklyHours * 60, $month) : null,
                'currentScheduledHours' => round($currentTimetableMinutes / 60, 2),
                'currentTimetableMinutes' => $currentTimetableMinutes,
                'timetableSalaryEstimate' => $showWeekday && $profile && $referenceMinutes > 0
                    && app(EmployeeSalaryRates::class)->weekdayHourly($month) !== null
                        ? $calculator->estimatedWeekdayBaseCents($currentTimetableMinutes, $month) : null,
                'hasClassTimetableHours' => $referenceMinutes > 0,
                'completedSessionPay' => $earnedThisMonth,
                'pendingForgotScanCents' => $payment
                    ? max(0, $forgotScanThisMonth - collect($payment->deduction_details)->sum('forgot_scan_cents')) : 0,
                'weekendWork' => $weekendSummary,
                'weekendDays' => $showWeekend ? $this->reportWeekendDays(
                    $weekendSummary, $attendanceMonth, $weekendAttendanceFrom,
                ) : null,
                'weekendDaysWorked' => $weekendDaysWorked,
                'weekendCents' => $payment ? $payment->weekend_cents : ($salary['weekend_cents'] ?? null),
                'leaveMonths' => $showLeave ? $leave->countLeaveMonths($dailyMonths, $sessionMonths, $overrideMonths, $deductions) : collect(),
                'attendanceBonus' => $showLeave ? $bonus->forYear(
                    $id, $month, $profile, $bonusPayments->get($id, collect()), $bonusTimetables->get($id, collect()),
                    $daily->get($id, collect()), $sessions->get($id, collect()), $overrides->get($id, collect()), $closedDates,
                ) : null,
            ];
            if ($showLeave && $history->isNotEmpty()) {
                $report['leaveSegments'] = $leave->segments($this->currentLeaveRow($report, $profile, $history, $month, $minutes->get($id, 0), $calculator), $history, $month);
            }

            return $report;
        });
        $view = view('school.salaries.teacher-reports', compact('month', 'teachers', 'reports', 'filters', 'teacherOptions'));

        return $this->teacherReportResponse($request, $view);
    }

    private function teacherReportResponse(Request $request, \Illuminate\View\View $view)
    {
        $fragments = ['teacher-payroll-reports'];
        if (!$request->ajax() || $request->header('X-Include-Outstanding-Advances') === '1') {
            $view->with('outstandingAdvances', app(EmployeeSalaryAdvances::class)->outstandingForReport(today()));
            $fragments[] = 'teacher-outstanding-advances';
        }

        return $request->ajax()
            ? response($view->fragments($fragments))->header('Cache-Control', 'private, no-store')
            : response($view)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, User $teacher, EmployeeSalaryCalculator $calculator)
    {
        $this->teacher($teacher);
        $month = $this->month($request);
        $asOf = $this->assessmentDate($month);
        $profile = EmployeeSalaryProfile::where('teacher_id', $teacher->id)->first();
        $payment = EmployeeSalaryPayment::where('teacher_id', $teacher->id)->whereDate('salary_month', $month)->first();
        $stops = app(TeacherSessionStops::class);
        $history = $stops->history([$teacher->id])->get($teacher->id, collect());
        $minutes = $calculator->assignedMinutes([$teacher->id])->get($teacher->id, 0);
        [$salaryProfile, $salaryMinutes] = $stops->payrollAt($history, $month, $profile, $minutes);
        $source = app(EmployeeSalaryDeductions::class)->attendanceMonth($month);
        [$attendanceProfile] = $stops->payrollAt($history, $source, $profile, 0);
        $salary = $salaryProfile ? $this->salary($salaryProfile, $attendanceProfile, $month, $calculator, $salaryMinutes) : null;
        $slip = $request->validate(['slip' => 'nullable|in:salary,leave'])['slip'] ?? null;
        $attendance = TeacherAttendance::where('teacher_id', $teacher->id)
            ->whereBetween('date', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])->get()->keyBy(fn ($record) => $record->date->toDateString());
        $scans = TeacherSessionAttendance::where('teacher_id', $teacher->id)
            ->whereBetween('date', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])->orderBy('scanned_at')->get()->groupBy(fn ($record) => $record->date->toDateString());
        $overrides = EmployeeSalaryAttendance::where('teacher_id', $teacher->id)->whereBetween('date', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()])->get()->groupBy(fn ($record) => $record->date->toDateString());
        $counts = app(\App\Services\EmployeeSalaryDeductions::class)->counts($attendance->values(), $scans->flatten(1), $overrides->flatten(1));

        if ($slip) {
            $workedDays = 0;
            $hasWeekdayWork = false;
            $referenceMinutes = 0;
            $paidExcuseDays = $attendance->filter->isPaidExcuse()->count();
            if ($slip === 'salary') {
                $referenceMinutes = $teacher->teacher_session_programs
                    ? app(\App\Services\TeachingAttendance::class)->additionalWeekdayTimetableMinutes($teacher, \App\Support\AcademicYear::current())
                    : 0;
                $hasWeekdayWork = $salaryMinutes > 0 || $referenceMinutes > 0
                    || app(TeacherWeekdaySalary::class)->settings($teacher->id, $month) !== null;
                $deductions = app(EmployeeSalaryDeductions::class);
                $marks = [$attendance->values(), $scans->flatten(1), $overrides->flatten(1)];
                $through = today();
                $salaryMonthMarks = array_map(fn ($records) => $records->filter(
                    fn ($record) => $record->date->isWeekday() && $record->date->lte($through),
                ), $marks);
                $workedDays = $deductions->slipCounts(...[...$salaryMonthMarks, $payment ?? $salaryProfile])->get('worked');
                if (!$source->isSameMonth($month)) {
                    $until = $source->copy()->addMonth()->toDateString();
                    $marks = array_map(fn ($model) => $model::where('teacher_id', $teacher->id)
                        ->where('date', '>=', $source->toDateString())->where('date', '<', $until)->get(),
                        [TeacherAttendance::class, TeacherSessionAttendance::class, EmployeeSalaryAttendance::class]);
                }
                $counts = $deductions->slipCounts(...[...$marks, $source->isSameMonth($month) ? ($payment ?? $salaryProfile) : $attendanceProfile]);
                if (! $hasWeekdayWork) {
                    $workedDays = $paidExcuseDays = 0;
                    $counts = collect();
                }
            }
            $requiredMonths = app(EmployeeAttendanceBonus::class)->requiredServiceMonths();
            $work = $this->reportWork($payment ?? $salaryProfile, $salaryMinutes, $calculator, $asOf, $requiredMonths);
            if ($slip === 'salary' && ! $payment && ($configuredSessions = $this->reportConfiguredSessions($teacher, $month))) {
                $work['sessions'] = $configuredSessions['day'] + $configuredSessions['evening'];
                $work['weeklyHours'] = $calculator->weeklyWorkHours($configuredSessions['day'], $configuredSessions['evening']);
                $work['scheduledHours'] = round(($salaryMinutes + $referenceMinutes) / 60, 2);
            }
            $data = compact('slip', 'teacher', 'month', 'profile', 'salary', 'payment', 'counts', 'work', 'workedDays', 'paidExcuseDays', 'hasWeekdayWork');
            if ($slip === 'salary') {
                $advances = app(EmployeeSalaryAdvances::class);
                $data['weekendWork'] = $this->reportWeekendWork($calculator->weekendWorkPeriods([$teacher->id])->get($teacher->id, collect()));
                $data['earlyPayout'] = $advances->earlyPayoutsInMonth([$teacher->id], $month)->get($teacher->id);
                $data['earlyPayoutAwaiting'] = $advances->approvedEarlyRequestsInMonth([$teacher->id], $month)->has($teacher->id);
            }
            if ($slip === 'leave') {
                $leave = app(TeacherLeaveReport::class);
                $data += $leave->forTeacher($teacher, $month, $profile);
                $data['leaveSegments'] = $leave->segments($this->currentLeaveRow($data, $profile, $history, $month, $minutes, $calculator), $history, $month);
                unset($data['attendanceBonus']['monthly']);
            }

            return view('school.salaries.slip', $data);
        }

        $history = EmployeeSalaryPayment::where('teacher_id', $teacher->id)->latest('salary_month')->limit(12)->get();

        $coverageStudies = ($payment
            ? \App\Models\TemporaryClassStudy::where('salary_payment_id', $payment->id)
            : app(CombinedClassPay::class)->unpaid([$teacher->id], $month))
            ->orderBy('date')->orderBy('starts_at')->get();

        $weekdaySalary = app(TeacherWeekdaySalary::class);
        $weekdaySettings = $weekdaySalary->settings($teacher->id, today());
        $accrued = $salaryProfile ? $weekdaySalary->earnings($salaryProfile, $month, today()) : null;
        $scheduledWork = null;
        if ($teacher->teacher_session_programs) {
            $weekdayLessons = \App\Models\Schedule::forTeachingTimetable($teacher)->forAcademicYear(\App\Support\AcademicYear::current())
                ->whereIn('day', TeacherWeekdaySalary::DAYS)->whereNotNull('subject_id')->with('schoolClass')->get()
                ->map(fn ($lesson) => (object) [
                    'weekday' => $lesson->day, 'start_time' => $lesson->starts_at, 'end_time' => $lesson->ends_at,
                    'unavailable' => false, 'session' => $lesson->schoolClass?->session,
                ]);
            $scheduledWork = app(\App\Services\EmployeeSalarySetup::class)->sessions($weekdayLessons);
            $eveningMinutes = $weekdayLessons->where('session', 'Evening')->groupBy('weekday')
                ->map(fn ($periods) => \App\Services\TeacherManagementService::workingMinutes($periods))->max();
            $scheduledWork['evening'] = (int) ceil($eveningMinutes / 60);
        }

        return view('school.salaries.show', compact('teacher', 'month', 'profile', 'salary', 'payment', 'history', 'attendance', 'scans', 'asOf', 'overrides', 'counts', 'coverageStudies', 'weekdaySettings', 'accrued', 'scheduledWork'));
    }

    private function reportWeekendWork(Collection $periods): Collection
    {
        return $periods->groupBy('weekday')->map(fn (Collection $day) => [
            'sessions' => $day->where('unavailable', false)->count(),
            'hours' => round(TeacherManagementService::workingMinutes($day) / 60, 2),
        ]);
    }

    private function reportWeekendDays(Collection $weekendWork, Carbon $month, ?Carbon $serviceStart): int
    {
        $scheduledDays = $weekendWork->filter(fn ($day) => $day['hours'] > 0);
        $end = $month->copy()->endOfMonth();
        $total = 0;

        for ($date = $month->copy()->startOfMonth(); $date->lte($end); $date->addDay()) {
            if (!$scheduledDays->has($date->format('l')) || ($serviceStart && $date->lt($serviceStart))) {
                continue;
            }
            $total++;
        }

        return $total;
    }

    private function reportConfiguredSessions(User $teacher, Carbon $month): ?array
    {
        $end = $month->copy()->endOfMonth()->toDateString();
        $slots = collect($teacher->teacher_session_programs ?? [])
            ->filter(fn (array $assignment) => $month->isCurrentMonth() || ($assignment['attendance_starts_on'] ?? $end) <= $end)
            ->keys();

        return $slots->isEmpty() ? null : [
            'day' => $slots->intersect(['Morning', 'Afternoon'])->count(),
            'evening' => $slots->intersect(['evening_1', 'evening_2'])->count(),
        ];
    }

    private function reportWork(EmployeeSalaryPayment|EmployeeSalaryProfile|null $settings, int $assignedMinutes, EmployeeSalaryCalculator $calculator, Carbon $asOf, int $requiredMonths): array
    {
        $weeklyHours = $settings ? $calculator->weeklyWorkHours($settings->day_sessions, $settings->evening_sessions) : null;
        $hourlyRate = app(EmployeeSalaryRates::class)->weekdayHourly($asOf);

        return [
            'sessions' => $settings ? $settings->day_sessions + $settings->evening_sessions : null,
            'homeroomSessions' => intdiv(
                app(\App\Services\KhmerHomerooms::class)->allowance($settings?->teacher_id, $asOf),
                \App\Services\KhmerHomerooms::CENTS_PER_SESSION,
            ),
            'scheduledHours' => round($assignedMinutes / 60, 2),
            'weekdayHourlyRate' => $hourlyRate,
            'scheduledMonthHours' => $settings && $hourlyRate !== null
                ? round($calculator->scheduledWeekdayMinutes($settings, $asOf->copy()->startOfMonth(), $assignedMinutes) / 60, 2) : null,
            'weeklyHours' => $weeklyHours,
            'fullSalaryCents' => $settings ? $calculator->fullSalaryCents($settings) : null,
            'weekdayEstimate' => $settings instanceof EmployeeSalaryPayment
                ? $calculator->recordedWeekdayEstimate($settings, $assignedMinutes) : null,
            'serviceStartedOn' => $settings?->service_started_on,
            'requiredBonusMonths' => $requiredMonths,
            'belowBonusServiceMinimum' => $settings?->service_started_on?->copy()->addMonthsNoOverflow($requiredMonths)->gt($asOf->min(today())) ?? false,
        ];
    }

    private function currentLeaveRow(array $report, ?EmployeeSalaryProfile $profile, \Illuminate\Support\Collection $history, Carbon $month, int $minutes, EmployeeSalaryCalculator $calculator): array
    {
        $effective = $history->last()?->effective_on;
        if (!$effective || $effective->year !== $month->year || !$effective->gt($month)) {
            return $report;
        }

        return array_replace($report, [
            'payment' => null,
            'salary' => $profile ? $calculator->calculate($profile, $effective, $minutes) : null,
            'work' => $this->reportWork($profile, $minutes, $calculator, $effective, $report['work']['requiredBonusMonths']),
        ]);
    }

    public function updateLeaveBonusEligibility(Request $request)
    {
        $data = $request->validate(['bonus_service_months' => 'required|integer|min:1|max:1200']);
        DB::table('teacher_management_settings')->where('id', 1)->update($data);

        return back()->with('success', __('Leave bonus eligibility updated.'));
    }

    public function updateSalaryRates(Request $request, EmployeeSalaryRates $rates)
    {
        $rules = collect(EmployeeSalaryRates::DEFAULTS)->mapWithKeys(
            fn ($amount, $key) => ["rates.$key" => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100000']]
        )->all();
        $rules['rates.weekday_hourly'] = ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0', 'max:100000'];
        foreach (['morning', 'afternoon', 'evening'] as $session) {
            $rules["rates.$session"][0] = 'required_without:rates.weekday_hourly';
        }
        $rules['rates.weekend_hourly'][0] = 'sometimes';
        array_unshift($rules['rates.forgot_scan'], 'sometimes');
        $data = $request->validateWithBag('salaryRates', $rules + [
            'rates' => 'required|array:'.implode(',', array_keys(EmployeeSalaryRates::DEFAULTS)).',weekday_hourly',
        ]);
        $rates->save(array_map(Money::cents(...), $data['rates']) + $rates->amounts());

        return back()->with('success', __('Salary rates saved.'));
    }

    public function updateWeekendSalary(Request $request, \App\Services\TeacherWeekendSalary $settings)
    {
        $data = $request->validateWithBag('weekendSalary', [
            'teacher_id' => ['required', 'integer', 'exists:users,id'],
            'hourly_rate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100000'],
            'daily_hours' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:24'],
        ]);
        $teacher = User::findOrFail($data['teacher_id']);
        $this->teacher($teacher);
        $settings->approve($teacher->id, $request->user()->id, Money::cents($data['hourly_rate']), (int) round($data['daily_hours'] * 60));

        return back()->with('success', __('Weekend salary settings saved.'))->with('weekend_salary_teacher', $teacher->id);
    }

    public function update(Request $request, User $teacher)
    {
        $this->teacher($teacher);
        $data = $request->validate(['day_sessions' => 'required|integer|between:0,2', 'evening_sessions' => 'required|integer|between:0,2',
            'service_started_on' => 'required|date_format:Y-m-d']);
        if ((int) $data['day_sessions'] + (int) $data['evening_sessions'] === 0) {
            throw ValidationException::withMessages(['day_sessions' => 'Choose at least one work session.']);
        }
        EmployeeSalaryProfile::updateOrCreate(['teacher_id' => $teacher->id], $data + ['updated_by' => $request->user()->id]);

        return back()->with('success', 'Salary settings saved. Previously recorded salary payments are unchanged.');
    }

    public function updateWeekdaySalary(Request $request, User $teacher)
    {
        $this->teacher($teacher);
        $data = $request->validate([
            'type' => ['required', Rule::in(['monthly', 'daily', 'hourly', 'scheduled_daily'])],
            'monthly_rate' => ['required_if:type,monthly', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000'],
            'daily_rate' => ['required_if:type,daily,scheduled_daily', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000'],
            'hourly_rate' => ['required_if:type,hourly', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100000'],
            'daily_hours' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:24'],
            'days' => ['required', 'array', 'min:1', 'max:5'],
            'days.*' => ['required', 'distinct', Rule::in(TeacherWeekdaySalary::DAYS)],
            'paid_leave' => ['required', 'boolean'],
            'paid_holidays' => ['required', 'boolean'],
        ]);
        DB::transaction(function () use ($teacher, $data) {
            User::whereKey($teacher->id)->lockForUpdate()->firstOrFail();
            $profile = EmployeeSalaryProfile::where('teacher_id', $teacher->id)->lockForUpdate()->first();
            if (!$profile) {
                throw ValidationException::withMessages(['type' => __('Save the work sessions and service start date first.')]);
            }
            DB::table('teacher_weekday_salary_settings')->upsert([[
                'teacher_id' => $teacher->id,
                'effective_month' => today()->startOfMonth()->toDateString(),
                'type' => $data['type'],
                'monthly_cents' => isset($data['monthly_rate']) ? Money::cents($data['monthly_rate']) : null,
                'daily_cents' => isset($data['daily_rate']) ? Money::cents($data['daily_rate']) : null,
                'hourly_cents' => isset($data['hourly_rate']) ? Money::cents($data['hourly_rate']) : null,
                'daily_minutes' => max(1, (int) round($data['daily_hours'] * 60)),
                'day_sessions' => $profile->day_sessions,
                'evening_sessions' => $profile->evening_sessions,
                'single_day_session' => app(EmployeeSalaryCalculator::class)->singleDaySession($teacher->id),
                'service_started_on' => $profile->service_started_on->toDateString(),
                'days' => json_encode($data['days'], JSON_THROW_ON_ERROR),
                'paid_leave' => $data['paid_leave'],
                'paid_holidays' => $data['paid_holidays'],
            ]], ['teacher_id', 'effective_month']);
        });

        return back()->with('success', __('Weekday salary settings saved for this earning month.'));
    }

    public function pay(Request $request, User $teacher, EmployeeSalaryCalculator $calculator)
    {
        $this->teacher($teacher);
        $data = $request->validate(['month' => 'required|date_format:Y-m|before_or_equal:'.today()->format('Y-m'),
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'reference' => 'nullable|string|max:255', 'confirm' => 'required|accepted',
            'expected_total_cents' => 'required|integer|min:0',
            'expected_advance_cents' => 'nullable|integer|min:0']);
        $month = Carbon::createFromFormat('!Y-m', $data['month']);
        $payday = $request->routeIs('employee-salaries.payday');
        abort_if($payday && (!today()->isSameDay($month) || $month->lt(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH)
            || $data['paid_on'] !== today()->toDateString()), 403);
        DB::transaction(function () use ($teacher, $calculator, $request, $data, $month) {
            User::whereKey($teacher->id)->lockForUpdate()->firstOrFail();
            if ($request->routeIs('employee-salaries.payday')
                && !app(TeacherWeekdaySalary::class)->settings($teacher->id, app(EmployeeSalaryDeductions::class)->attendanceMonth($month))
                && app(EmployeeSalaryAdvances::class)->earlyPaymentsForPayroll($month)->has($teacher->id)) {
                throw ValidationException::withMessages(['salary' => __('Early salary has already been paid for this month.')]);
            }
            $profile = EmployeeSalaryProfile::where('teacher_id', $teacher->id)->lockForUpdate()->first();
            if (! $profile) {
                throw ValidationException::withMessages(['salary' => 'Save the work sessions and service start date first.']);
            }
            if (EmployeeSalaryPayment::where('teacher_id', $teacher->id)->whereDate('salary_month', $month)->exists()) {
                throw ValidationException::withMessages(['salary' => 'Salary payment has already been recorded for this month.']);
            }
            $stops = app(TeacherSessionStops::class);
            $history = $stops->history([$teacher->id])->get($teacher->id, collect());
            [$attendanceProfile] = $stops->payrollAt($history, app(EmployeeSalaryDeductions::class)->attendanceMonth($month), $profile, 0);
            [$profile, $minutes] = $stops->payrollAt(
                $history, $month, $profile,
                $calculator->assignedMinutes([$teacher->id])->get($teacher->id, 0),
            );
            if (!$profile) {
                throw ValidationException::withMessages(['salary' => 'No salary settings exist for this month.']);
            }
            $paidOn = Carbon::parse($data['paid_on']);
            $advanceService = app(EmployeeSalaryAdvances::class);
            $advances = $advanceService->outstanding([$teacher->id], $this->assessmentDate($month)->min($paidOn), $month)->get($teacher->id, collect());
            $coverage = app(CombinedClassPay::class)->unpaid([$teacher->id], $month)->lockForUpdate()->get(['id', 'coverage_cents']);
            $salary = $this->salary($profile, $attendanceProfile, $month, $calculator, $minutes, $advances, $coverage->sum('coverage_cents'));
            if ($salary['gross_cents'] === 0 || $paidOn->lt($month) || $paidOn->lt($profile->service_started_on)
                || $salary['total_cents'] !== (int) $data['expected_total_cents']
                || (isset($data['expected_advance_cents']) && $salary['advance_cents'] !== (int) $data['expected_advance_cents'])) {
                throw ValidationException::withMessages(['salary' => 'Check the salary amount and payment date, then refresh before recording payment.']);
            }
            $payment = EmployeeSalaryPayment::create(['teacher_id' => $teacher->id, 'salary_month' => $month,
                'day_sessions' => $profile->day_sessions, 'evening_sessions' => $profile->evening_sessions,
                'service_started_on' => $profile->service_started_on,
                'base_cents' => $salary['base_cents'], 'full_salary_cents' => $salary['full_salary_cents'],
                'verified_evening_cents' => $salary['verified_evening_cents'] ?? 0,
                'weekend_cents' => $salary['weekend_cents'],
                'homeroom_cents' => $salary['homeroom_cents'],
                'raise_cents' => $salary['raise_cents'], 'total_cents' => $salary['total_cents'],
                'combined_class_cents' => $salary['combined_class_cents'],
                'deduction_cents' => $salary['deduction_cents'], 'deduction_details' => $salary['deduction_details'], 'advance_cents' => $salary['advance_cents'],
                'paid_on' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'recorded_by' => $request->user()->id]);
            \App\Models\TemporaryClassStudy::whereKey($coverage->modelKeys())->update(['salary_payment_id' => $payment->id]);
            $advanceService->recover($advances, $salary['advance_cents']);
            SendTelegramSchoolBalance::dispatchFor('USD');
        });

        if ($request->expectsJson()) {
            return response()->json(['status' => __('Paid'), 'message' => __('Salary payment recorded.')]);
        }

        return back()->with('success', 'Salary payment recorded.');
    }

    public function attendance(Request $request)
    {
        $data = $request->validate(['date' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'search' => 'nullable|string|max:255']);
        $date = $data['date'] ?? today()->toDateString();
        $reportDay = Carbon::parse($date);
        $teachers = \App\Support\AttendanceSession::teachersForDate(User::where('role', 'teacher'), $reportDay, null)
            ->when($request->filled('search'), fn ($q) => $q->where(fn ($q) =>
            $q->where('name', 'like', '%'.$request->search.'%')->orWhere('profile_number', 'like', '%'.$request->search.'%')))
            ->orderBy('name')->paginate(20)->withQueryString();
        if ($reportDay->isToday()) {
            app(\App\Services\TeacherScanAttendance::class)->refreshDate($date, $teachers->modelKeys());
        }
        $daily = TeacherAttendance::whereIn('teacher_id', $teachers->modelKeys())->whereDate('date', $date)->get()->keyBy('teacher_id');
        $scans = TeacherSessionAttendance::whereIn('teacher_id', $teachers->modelKeys())->whereDate('date', $date)->get()->groupBy('teacher_id');
        $overrides = EmployeeSalaryAttendance::whereIn('teacher_id', $teachers->modelKeys())->whereDate('date', $date)->get()->groupBy('teacher_id');

        return view('school.salaries.attendance', compact('teachers', 'date', 'daily', 'scans', 'overrides'));
    }

    public function saveAttendance(Request $request, User $teacher)
    {
        $this->teacher($teacher);
        $data = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'session' => 'required|in:All,Morning,Afternoon,Evening', 'status' => 'required|in:present,absent,late,excused',
            'notes' => 'nullable|string|max:1000']);
        app(SchoolHolidayClosure::class)->ensureOpen($data['date']);
        DB::transaction(function () use ($teacher, $data, $request) {
            User::whereKey($teacher->id)->lockForUpdate()->firstOrFail();
            $month = Carbon::parse($data['date'])->startOfMonth();
            $following = $month->copy()->addMonth();
            $lockedMonths = array_filter([
                $month->lt(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH) ? $month->toDateString() : null,
                $following->gte(EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH) ? $following->toDateString() : null,
            ]);
            if (EmployeeSalaryPayment::where('teacher_id', $teacher->id)
                ->where(fn ($query) => collect($lockedMonths)->each(fn ($date) => $query->orWhereDate('salary_month', $date)))->exists()) {
                throw ValidationException::withMessages(['attendance' => 'Salary is already recorded for this month. Its attendance deductions are locked.']);
            }
            EmployeeSalaryAttendance::updateOrCreate(['teacher_id' => $teacher->id, 'date' => $data['date'], 'session' => $data['session']],
                ['status' => $data['status'], 'notes' => $data['notes'] ?? null, 'recorded_by' => $request->user()->id]);
            if ($data['session'] === 'All') {
                EmployeeSalaryAttendance::where('teacher_id', $teacher->id)->whereDate('date', $data['date'])->where('session', '!=', 'All')->delete();
            }
        });

        return back()->with('success', 'Teacher attendance saved. Salary deductions updated.');
    }
}
