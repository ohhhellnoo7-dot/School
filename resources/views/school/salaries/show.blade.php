@extends('school.layout')
@section('title', 'Salary · '.$teacher->name)
@section('content')
<div class="page-heading"><div><div class="eyebrow">EMPLOYEE SALARY</div><h1 class="payroll-person">@include('school.partials.avatar', ['person' => $teacher, 'avatarClass' => 'payroll-avatar', 'teacherIcon' => true]){{ $teacher->name }}</h1><p>{{ $teacher->profile_number ?: $teacher->email }} · {{ $teacher->program ?: 'Teacher' }}</p></div><a class="btn btn-outline-primary" href="{{ route('employee-salaries.index', ['month' => $month->format('Y-m')]) }}">Back to payroll</a></div>
<div class="d-flex flex-wrap gap-2 mb-3" aria-label="Teacher payroll reports">
    @include('school.salaries._slip-link', ['reportTeacher' => $teacher, 'reportType' => 'salary'])
    @include('school.salaries._slip-link', ['reportTeacher' => $teacher, 'reportType' => 'leave'])
</div>
<form class="panel salary-month-select" method="get"><label for="detail-month" class="form-label">Salary month</label><input id="detail-month" class="form-control" type="month" name="month" value="{{ $month->format('Y-m') }}"><button class="btn btn-primary">View month</button></form>
@php($displaySalary = $payment ? $payment->only(['base_cents', 'raise_cents', 'total_cents', 'deduction_cents', 'combined_class_cents', 'homeroom_cents']) : $salary)
@if($month->gte(\App\Services\EmployeeSalaryDeductions::FIRST_CARRY_FORWARD_MONTH))
    <p class="small text-secondary mt-3">{{ __('Scheduled payday is :date. Attendance charges are from :previous and approved early salary already paid is credited against this payment.', [
        'date' => $month->translatedFormat('j F Y'), 'previous' => $month->copy()->subMonthNoOverflow()->translatedFormat('F Y'),
    ]) }}</p>
@endif
<div class="salary-summary-grid">
    <div class="panel salary-metric"><span>Base monthly salary</span><strong>{{ $displaySalary ? '$'.\App\Support\Money::decimal($displaySalary['base_cents']) : 'Not set' }}</strong></div>
    @if($accrued !== null)
        <div class="panel salary-metric"><span>{{ __('Weekday earnings for :month', ['month' => $month->translatedFormat('F Y')]) }}</span><strong>${{ \App\Support\Money::decimal($accrued['cents']) }}</strong><small>{{ __('Before payroll adjustments · Payday :date', ['date' => $month->copy()->addMonth()->translatedFormat('j F Y')]) }}</small></div>
    @endif
    <div class="panel salary-metric"><span>Salary increase</span><strong>{{ $displaySalary ? '+$'.\App\Support\Money::decimal($displaySalary['raise_cents']) : '—' }}</strong><small>$5 every 3 completed months</small></div>
    <div class="panel salary-metric"><span>{{ __('Combined-class pay') }}</span><strong>{{ $displaySalary ? '+$'.\App\Support\Money::decimal($displaySalary['combined_class_cents']) : '—' }}</strong></div>
    @if($displaySalary['homeroom_cents'] ?? 0)
        <div class="panel salary-metric"><span>Homeroom allowance</span><strong>+${{ \App\Support\Money::decimal($displaySalary['homeroom_cents']) }}</strong></div>
    @endif
    <div class="panel salary-metric"><span>Total deductions</span><strong>{{ $displaySalary ? '-$'.\App\Support\Money::decimal($displaySalary['deduction_cents'] ?? 0) : '—' }}</strong><small>Employee advance: ${{ \App\Support\Money::decimal($payment?->advance_cents ?? $salary['advance_cents'] ?? 0) }}</small></div>
    <div class="panel salary-metric salary-metric-total"><span>{{ $month->format('F Y') }} net salary</span><strong>{{ $displaySalary ? '$'.\App\Support\Money::decimal($displaySalary['total_cents']) : 'Not set' }}</strong><small>{{ $payment ? 'Paid on '.$payment->paid_on->format('d M Y') : 'Payment not recorded' }}</small></div>
</div>
<div class="salary-two-columns">
    <section class="panel p-4"><div class="salary-section-title"><i class="bi bi-sliders" aria-hidden="true"></i><h2>Work sessions &amp; salary</h2></div>
        @if($profile)
            <p class="small text-secondary">{{ __('Current setup: :day daytime, :evening evening', ['day' => $profile->day_sessions, 'evening' => $profile->evening_sessions]) }}</p>
        @endif
        @if($scheduledWork && ($scheduledWork['day'] > ($profile?->day_sessions ?? 0) || $scheduledWork['evening'] > ($profile?->evening_sessions ?? 0)))
            <div class="alert alert-light border small" role="status">{{ __('The current timetable includes :day daytime and :evening evening sessions. Review the salary settings below for the added sessions.', $scheduledWork) }}</div>
        @endif
        <form method="post" action="{{ route('employee-salaries.update', $teacher) }}">@csrf @method('put')
            <label class="form-label" for="day-sessions">Daytime work hours per day</label><select id="day-sessions" class="form-select mb-3" name="day_sessions">@foreach([0 => 'None', 1 => '4 hours per day', 2 => '8 hours per day'] as $value => $label)<option value="{{ $value }}" @selected((int) old('day_sessions', $profile?->day_sessions ?? 0) === $value)>{{ $label }}</option>@endforeach</select>
            <label class="form-label" for="evening-sessions">Evening work per day</label><select id="evening-sessions" class="form-select mb-3" name="evening_sessions">@foreach([0 => 'None', 1 => '1 evening session per day', 2 => '2 evening sessions per day'] as $value => $label)<option value="{{ $value }}" @selected((int) old('evening_sessions', $profile?->evening_sessions ?? 0) === $value)>{{ $label }}</option>@endforeach</select>
            <label class="form-label" for="service-start">Salary cycle start date</label><input class="form-control mb-3" id="service-start" name="service_started_on" type="date" value="{{ old('service_started_on', ($profile?->service_started_on ?? today()->startOfMonth())->toDateString()) }}" required>
            <p class="form-text">Monthly base salary uses assigned weekly teaching hours ÷ configured weekly work hours × full session pay. Each completed 3-month period adds $5, assessed on {{ $asOf->format('d M Y') }}.</p>
            @if($salary)<p class="small text-secondary">Next salary increase: <strong>{{ $salary['next_raise_on']->format('d M Y') }}</strong></p>@endif
            <button class="btn btn-primary">Save salary settings</button>
        </form>
        @if($profile)
            @include('school.salaries._weekday-settings')
        @endif
    </section>
    <section class="panel p-4"><div class="salary-section-title"><i class="bi bi-wallet2" aria-hidden="true"></i><h2>Salary payment</h2></div>
        @if($payment)<div class="salary-paid"><i class="bi bi-check-circle" aria-hidden="true"></i><h3>Salary recorded as paid</h3><p>${{ \App\Support\Money::decimal($payment->total_cents) }} · {{ $payment->paid_on->format('d F Y') }}</p><p>{{ $payment->reference ?: 'No payment reference' }}</p></div>
        @elseif(($salary['gross_cents'] ?? 0) > 0 && $month->lte(today()))
        <form id="salary-payment" method="post" action="{{ route('employee-salaries.pay', $teacher) }}">@csrf<input type="hidden" name="month" value="{{ $month->format('Y-m') }}"><input type="hidden" name="expected_total_cents" value="{{ $salary['total_cents'] }}"><input type="hidden" name="expected_advance_cents" value="{{ $salary['advance_cents'] }}">
            <p class="salary-payment-amount">${{ \App\Support\Money::decimal($salary['total_cents']) }} <small>USD · {{ $month->format('F Y') }}</small></p>
            <label class="form-label" for="salary-paid-on">Payment date</label><input id="salary-paid-on" class="form-control mb-3" type="date" name="paid_on" min="{{ $month->toDateString() }}" max="{{ today()->toDateString() }}" value="{{ old('paid_on', today()->toDateString()) }}" required>
            <label class="form-label" for="salary-reference">Payment reference / note</label><input id="salary-reference" class="form-control mb-3" name="reference" maxlength="255" value="{{ old('reference') }}" placeholder="Cash, bank transfer, or receipt reference">
            <label class="d-flex gap-2 mb-3"><input type="checkbox" name="confirm" value="1" required><span>{{ $salary['total_cents'] ? 'I confirm this salary has been paid.' : 'I confirm this salary is fully applied to the advance.' }}</span></label>
            <p class="form-text">Records the payment already made. The amount and work sessions are saved permanently for this month.</p><button class="btn btn-primary">Record salary payment</button>
        </form>
        @else<p class="text-secondary">Save salary settings to record a payment for an eligible current or past month.</p>@endif
    </section>
</div>
@include('school.salaries._deduction-details')
<section class="panel mt-4" id="salary-attendance"><div class="panel-header"><h2>Teacher attendance · {{ $month->format('F Y') }}</h2><a class="btn btn-sm btn-outline-primary" href="{{ route('teacher-attendance.monthly', ['month' => $month->format('Y-m')]) }}">All teacher attendance</a></div>
    <div class="salary-attendance-summary">@foreach(['present', 'late', 'absent', 'excused'] as $status)<span class="status-badge {{ $status }}">{{ $counts->get($status, 0) }} {{ ucfirst($status) }}</span>@endforeach<span class="small text-secondary">Daily records · session marks and scans shown below</span></div>
    <details class="salary-attendance-editor"><summary>Record daily attendance / session</summary><form action="{{ route('employee-salaries.attendance.store', $teacher) }}" method="post" class="salary-filters">@csrf<input type="hidden" name="records[0][teacher_id]" value="{{ $teacher->id }}"><div><label class="form-label" for="attendance-date">Date</label><input id="attendance-date" class="form-control" name="date" type="date" value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}" required></div><div><label class="form-label" for="attendance-session">Session</label><select id="attendance-session" class="form-select" name="session"><option value="All">All sessions</option><option>Morning</option><option>Afternoon</option><option>Evening</option></select></div><div><label class="form-label" for="attendance-status">Status</label><select id="attendance-status" class="form-select" name="status">@foreach(['present', 'late', 'absent', 'excused'] as $status)<option value="{{ $status }}">{{ ucfirst($status) }}</option>@endforeach</select></div><button class="btn btn-primary">Save attendance</button></form></details>
    <div class="table-responsive salary-attendance-scroll"><table class="table salary-table"><thead><tr><th>Date</th><th>Daily status</th><th>Session attendance / scans</th><th>Notes</th></tr></thead><tbody>
    @foreach(\Carbon\CarbonPeriod::create($month, $month->copy()->endOfMonth()) as $date)
        @php($record = $attendance->get($date->toDateString()))
        <tr><td>{{ $date->format('d M Y') }}<small>{{ $date->format('l') }}</small></td><td>@if($record)<span class="status-badge {{ $record->status }}">{{ ucfirst($record->status) }}</span>@else<span class="text-secondary">{{ $date->isFuture() ? 'Upcoming' : 'Not recorded' }}</span>@endif</td><td>@foreach($overrides->get($date->toDateString(), collect()) as $mark)<div class="salary-scan"><strong>{{ $mark->session === 'All' ? 'All sessions' : $mark->session }}</strong>: {{ ucfirst($mark->status) }}<small>{{ $mark->notes }}</small></div>@endforeach @forelse($scans->get($date->toDateString(), collect()) as $scan)<div class="salary-scan"><strong>{{ $scan->session }}</strong> · {{ ucfirst($scan->status) }}<small>In {{ $scan->scanned_at?->format('H:i') ?? '—' }} / Out {{ $scan->checked_out_at?->format('H:i') ?? '—' }}</small></div>@empty<span class="text-secondary">—</span>@endforelse</td><td>{{ $record?->notes ?: '—' }}</td></tr>
    @endforeach
    </tbody></table></div>
</section>
@if($coverageStudies->isNotEmpty())
    <section class="panel mt-4">
        <div class="panel-header"><h2>{{ __('Combined-class lessons') }}</h2></div>
        <div class="table-responsive">
            <table class="table salary-table">
                <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Joined class') }}</th><th>{{ __('Receiving class') }}</th><th>{{ __('Subject') }}</th><th>{{ __('Time') }}</th><th>{{ __('Extra pay (USD)') }}</th></tr></thead>
                <tbody>
                    @foreach($coverageStudies as $study)
                        <tr><td>{{ $study->date }}</td><td>{{ $study->source_class }}</td><td>{{ $study->target_class }}</td><td>{{ $study->subject }}</td><td>{{ substr($study->starts_at, 0, 5) }}–{{ substr($study->ends_at, 0, 5) }}</td><td>${{ \App\Support\Money::decimal($study->coverage_cents) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif
<section class="panel mt-4"><div class="panel-header"><h2>Salary payment history</h2><span class="text-secondary small">Latest 12 payments</span></div><div class="table-responsive"><table class="table salary-table"><thead><tr><th>Salary month</th><th>Paid on</th><th>Base salary</th><th>Salary increase</th><th>{{ __('Combined-class pay') }}</th><th>Deductions</th><th>Total paid (USD)</th><th>Reference</th></tr></thead><tbody>@forelse($history as $paid)<tr><td>{{ $paid->salary_month->format('F Y') }}</td><td>{{ $paid->paid_on->format('d M Y') }}</td><td>${{ \App\Support\Money::decimal($paid->base_cents) }}</td><td>${{ \App\Support\Money::decimal($paid->raise_cents) }}</td><td>${{ \App\Support\Money::decimal($paid->combined_class_cents) }}</td><td>-${{ \App\Support\Money::decimal($paid->deduction_cents ?? 0) }}</td><td><strong>${{ \App\Support\Money::decimal($paid->total_cents) }}</strong></td><td>{{ $paid->reference ?: '—' }}</td></tr>@empty<tr><td colspan="8" class="p-4 text-center text-secondary">No salary payments recorded yet.</td></tr>@endforelse</tbody></table></div></section>
@endsection
