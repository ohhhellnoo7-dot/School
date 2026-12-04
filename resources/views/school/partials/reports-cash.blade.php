@php
$cash = $cashReport['totals'][$currency] ?? ['receipts' => 0, 'refunds' => 0, 'expenses' => 0, 'remaining' => 0];
$salaryOutflow = $currency === 'USD' ? $salaryPaid['total'] : 0;
$weekendOutflow = $currency === 'USD' ? $salaryPaid['weekend'] : 0;
$totalSalaryPaid = $salaryOutflow + $salaryPaid['early'];
$moneyTakenOut = $cash['expenses'] + $salaryOutflow;
$formatMoney = fn (int $cents) => ($cents < 0 ? '-' : '').($currency === 'USD' ? '$' : '').\App\Support\Money::display(abs($cents));
@endphp
<div class="reports-section-title flex-wrap gap-2" data-expense-live="cash-title-{{ $currency }}">
    <h2 id="cash-activity-{{ $currency }}"><i class="bi bi-wallet2"></i> {{ $currency === 'USD' ? __('Cash activity') : __('Money remaining') }} &middot; {{ $cashReport['month']->format('F Y') }}</h2>
    <span>All academic years &middot; {{ $currency }}</span>
    @if($currency === 'USD')
        @php($monthFilters = request()->only(['academic_year', 'date', 'withdrawal']))
        <form method="get" action="{{ route('reports') }}#cash-activity-USD" class="d-flex flex-wrap align-items-center gap-2 d-print-none" data-report-month-form>
            @foreach($monthFilters as $filter => $value)
                <input type="hidden" name="{{ $filter }}" value="{{ $value }}">
            @endforeach
            <label for="cash-report-month">{{ __('Report month') }}</label>
            <a class="btn btn-sm btn-outline-primary" data-report-month-step="previous"
                href="{{ route('reports', $monthFilters + ['month' => $cashReport['month']->copy()->subMonth()->format('Y-m')]) }}#cash-activity-USD"
                aria-label="{{ __('Previous month') }}" title="{{ __('Previous month') }}"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
            <input type="month" class="form-control form-control-sm w-auto" id="cash-report-month" name="month"
                value="{{ $cashReport['month']->format('Y-m') }}" required onchange="this.form.requestSubmit()">
            <a class="btn btn-sm btn-outline-primary" data-report-month-step="next"
                href="{{ route('reports', $monthFilters + ['month' => $cashReport['month']->copy()->addMonth()->format('Y-m')]) }}#cash-activity-USD"
                aria-label="{{ __('Next month') }}" title="{{ __('Next month') }}"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
            <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('View') }}</button>
        </form>
    @endif
</div>
<div data-expense-live="cash-{{ $currency }}">
<div class="reports-metrics reports-cash-metrics">
    <section class="reports-metric rose" id="reports-cash-{{ $currency }}">
        <span class="reports-metric-icon"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></span>
        <div class="flex-grow-1">
            <div class="d-flex flex-wrap gap-4 align-items-start">
                <div>
                    <h3>Money taken out</h3><strong>{{ $formatMoney($moneyTakenOut) }}</strong>
                    <small>{{ $currency === 'USD' ? __('Recorded expenses and salary payments this month') : __('Recorded expenses this month') }}</small>
                </div>
                @if($currency === 'USD' && $paydaySalaryTotals !== null)
                    <div>
                        <h3>{{ __('Salary still to pay') }}</h3>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <strong>{{ $formatMoney($paydaySalaryTotals['remaining']) }}</strong>
                            <a class="btn btn-sm btn-outline-primary" data-expense-live-hide-withdrawal
                                href="{{ route('reports', request()->only(['date', 'academic_year', 'month'])) }}#reports-cash-USD"
                                aria-label="{{ __('Hide salary still to pay') }}">{{ __('Hide') }}</a>
                        </div>
                        <small>{{ __(':total payroll minus :paid paid', [
                            'total' => $formatMoney($paydaySalaryTotals['total']),
                            'paid' => $formatMoney($paydaySalaryTotals['paid']),
                        ]) }}</small>
                    </div>
                @endif
            </div>
            <div class="d-flex flex-wrap gap-2 mt-2 pe-4">
                <a class="btn btn-sm btn-outline-primary" href="{{ route('reports.expenses.create', ['currency' => $currency]) }}">Add expense &amp; reason</a>
                @if($currency === 'USD' && auth()->user()->role === 'administrator')
                    @if($paydaySalaryTotals === null)
                        @include('school.salaries._withdrawal-button', [
                            'withdrawalUrl' => route('reports', request()->only(['date', 'academic_year', 'month']) + ['withdrawal' => 1]).'#reports-cash-USD',
                        ])
                    @else
                        <a class="btn btn-sm btn-primary" data-expense-live-open-payroll href="{{ route('employee-salaries.index', ['withdrawal' => 1]) }}#payday-withdrawal">{{ __('Open payroll') }}</a>
                    @endif
                @endif
            </div>
        </div>
        <a class="reports-expense-view" href="{{ route('reports.expenses.index', ['currency' => $currency, 'month' => $cashReport['month']->format('Y-m')]) }}" aria-label="View expense details in {{ $currency }}" title="View expense details"><i class="bi bi-eye" aria-hidden="true"></i>@if($currency === 'USD')
            <span class="badge rounded-pill text-bg-danger reports-expense-count" data-expense-live-count="reports"
                aria-label="{{ trans_choice(':count pending request|:count pending requests', $pendingAdvanceCount) }}"
                @if(!$pendingAdvanceCount) hidden @endif>{{ $pendingAdvanceCount }}</span>
        @endif</a>
    </section>
    <section class="reports-metric mint">
        <span class="reports-metric-icon"><i class="bi bi-wallet2" aria-hidden="true"></i></span>
        <div class="d-flex flex-wrap gap-4 align-items-start">
            <div>
                @if($currency === 'USD')
                    <h3>{{ __('Salary paid to employees') }}</h3>
                    <strong>{{ $formatMoney($totalSalaryPaid - $weekendOutflow) }}</strong>
                    <small>{{ __('Excludes weekend salary') }}</small>
                @else
                    <h3>{{ __('Money remaining') }}</h3>
                    <strong>{{ $formatMoney($cash['remaining']) }}</strong>
                    <small>{{ __('Net receipts minus money taken out') }}</small>
                @endif
            </div>
            @if($currency === 'USD')
                <div>
                    <h3>{{ __('Weekend salary paid') }}</h3>
                    <strong>{{ $formatMoney($weekendOutflow) }}</strong>
                    <small>{{ __('Included in total salary paid') }}</small>
                </div>
                <div>
                    <h3>{{ __('Total salary paid') }}</h3>
                    <strong>{{ $formatMoney($totalSalaryPaid) }}</strong>
                    <small>{{ $cashReport['month']->format('F Y') }}</small>
                </div>
            @endif
        </div>
    </section>
</div>
</div>
