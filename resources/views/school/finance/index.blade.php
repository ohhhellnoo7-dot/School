@extends('school.layout')
@section('title', 'School Fees & Payments')
@section('finance-title', request()->attributes->get('finance_archive') ? 'Archived invoices' : 'School Fees & Payments')
@section('content')
@php
    $isParent = auth()->user()->role === 'parent';
    $exportInvoicesUrl = route('finance.export', request()->query() + ['archived' => request()->attributes->get('finance_archive') ? 1 : null]);
@endphp
@if($isParent)
    <div class="parent-fees-page">
        @include('school.finance._parent-header')
@else
    @include('school.finance._nav')
@endif
@if(request()->attributes->get('finance_archive'))
<div class="alert alert-info"><p>Archived invoices are preserved history only. Newly paid invoices appear in Invoices &amp; payments.</p><a class="btn btn-primary" href="{{ route('finance.index') }}#invoice-list">View current invoices &amp; payments</a></div>

@endif

@if(!$isParent && $studentSummaries->isNotEmpty())<div class="finance-summary-grid mb-4">@foreach($studentSummaries as $studentSummary)<section class="panel p-4"><h2 class="h5">{{ $studentSummary['student']->name }}</h2><p class="form-text">{{ $studentSummary['student']->student_number }}</p>@foreach($studentSummary['currencies'] as $currency => $balance)<p>Remaining balance: <strong>{{ \App\Support\Money::display($balance['balance']) }} {{ $currency }}</strong></p><p>Next unpaid due date: <strong>{{ $balance['next_due'] ?: 'No unpaid invoices' }}</strong></p>@endforeach</section>@endforeach</div>@endif
<div data-invoice-summary>
@if(!request()->attributes->get('finance_archive') || $fees->isNotEmpty())
@if($feeReport)
    @include('school.finance._period-report')
@endif
@include('school.finance._summary')
@endif
</div>
@if($isParent)
    @include('school.finance._parent-progress')
@elseif(!request()->attributes->get('finance_archive'))
    @include('school.finance._program-tuition')
@endif
<section class="panel mb-4" id="invoice-list">
@if($isParent)
    <header class="panel-header parent-fees-invoice-header">
        <h2><span class="parent-fees-section-icon"><i class="bi bi-receipt" aria-hidden="true"></i></span> {{ __('Invoices & Balances') }} ({{ $fees->total() }})</h2>
        @include('school.finance._parent-invoice-filters')
        <a class="btn btn-outline-primary" href="{{ $exportInvoicesUrl }}"><i class="bi bi-download" aria-hidden="true"></i> {{ __('Export Filtered Invoices (CSV)') }}</a>
    </header>
@else
<header class="panel-header invoice-list-header">
    <h2>{{ request()->attributes->get('finance_archive') ? __('Archived invoices') : __('Invoices & balances') }} <span class="invoice-list-count">{{ number_format($fees->total()) }}</span></h2>
    <a class="btn btn-outline-primary invoice-list-export" href="{{ $exportInvoicesUrl }}">
        <i class="bi bi-download" aria-hidden="true"></i> {{ __('Export CSV') }}
    </a>
</header>
<div class="panel-body invoice-list-toolbar">
<form method="get" action="{{ url()->current() }}#invoice-list" class="finance-filters invoice-filters" data-invoice-filters>
@foreach(request()->only(['report_scope', 'report_month', 'report_year']) as $key => $value)
    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
@endforeach
<div class="invoice-filter-search"><label class="form-label" for="search">{{ auth()->user()->role === 'administrator' ? __('Parent or student') : __('Student') }}</label><input class="form-control" type="search" id="search" name="search" value="{{ request('search') }}" placeholder="{{ __('Name or student ID') }}" maxlength="100" enterkeyhint="search"></div>
<div><label class="form-label" for="program">Program</label><select class="form-select" id="program" name="program"><option value="">All programs</option>@foreach(['Khmer', 'English', 'Chinese', 'Japan'] as $program)<option value="{{ $program }}" @selected(request('program') === $program)>{{ $program === 'Japan' ? 'Japanese' : $program }}</option>@endforeach</select></div>
<div><label class="form-label" for="grade">Grade</label><select class="form-select" id="grade" name="grade"><option value="">All grades</option>@foreach(range(1,12) as $grade)<option @selected((string) request('grade') === (string) $grade)>{{ $grade }}</option>@endforeach</select></div>
<div><label class="form-label" for="academic_year">Academic year</label><input class="form-control" id="academic_year" name="academic_year" value="{{ request('academic_year') }}" placeholder="2026-2027" pattern="[0-9]{4}-[0-9]{4}"></div>
<div><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option>@foreach(['unpaid', 'partially_paid', 'paid', 'overdue', 'waived', 'refunded'] as $status)<option value="{{ $status }}" @selected(request('status') === $status)>{{ ucwords(str_replace('_', ' ', $status)) }}</option>@endforeach</select></div>
<div>
    <label class="form-label" for="invoice-duration">{{ __('Paid period') }}</label>
    <select class="form-select" id="invoice-duration" name="duration">
        <option value="">{{ __('All periods') }}</option>
        @foreach([1, 6, 12] as $duration)
            <option value="{{ $duration }}" @selected((string) request('duration') === (string) $duration)>{{ trans_choice('Paid :count month|Paid :count months', $duration) }}</option>
        @endforeach
        @if(auth()->user()->role === 'administrator')
            <option value="not_paid" @selected(request('duration') === 'not_paid')>{{ __('No payment recorded') }}</option>
        @endif
    </select>
</div>
<div class="invoice-filter-actions">
    <button class="btn btn-primary" type="submit">{{ __('Apply') }}</button>
    <a class="btn btn-outline-secondary" href="{{ url()->current() }}#invoice-list">{{ __('Reset') }}</a>
</div>
</form>
<p class="form-text invoice-filter-note mb-0">{{ __('Status and paid period apply only to the invoice list.') }}</p>
<p class="form-text mb-0" data-invoice-search-status role="status"></p>
</div>
@endif
<div data-invoice-rows><div class="table-responsive"><table class="table"><thead><tr><th>{{ __("Invoice") }}</th><th>{{ __("Student") }}</th><th>{{ __("Transaction ID") }}</th><th>Program / year</th><th>Net billed</th><th>Paid</th><th>Balance</th><th class="text-nowrap">{{ __("Paid date & time") }}</th><th>Due date</th><th>Status</th><th>View</th></tr></thead><tbody>@forelse($fees as $fee)
@php
    $receipt = $fee->payments->sortBy([['paid_on', 'desc'], ['id', 'desc']])->first();
    $datePaid = $receipt?->paid_on ?? $fee->paid_at;
    $recordedAt = $receipt?->created_at;
    $showPaidTime = $datePaid && $recordedAt?->isSameDay($datePaid);
@endphp
<tr><td><a href="{{ route('finance.invoice', $fee) }}">{{ $fee->display_number }}</a></td><td><strong>{{ $fee->student->name }}</strong><small class="d-block text-secondary">{{ $fee->student->student_number }}</small>
@if(auth()->user()->role === 'administrator' && $fee->student->parent?->role === 'parent')
    <small class="d-block text-secondary">{{ __('Parent: :name', ['name' => $fee->student->parent->name]) }}</small>
@endif
</td><td><code class="invoice-transaction-reference">{{ $receipt?->reference ?: "—" }}</code></td><td>{{ $fee->program === 'Japan' ? 'Japanese' : ($fee->program ?: 'Legacy / unclassified') }} {{ $fee->grade ? 'Grade '.$fee->grade : '' }}<br><small>{{ $fee->academic_year ?: 'Historical record' }}</small></td><td>{{ \App\Support\Money::display($fee->netCents()) }} {{ $fee->currency }}</td><td>{{ $fee->paid }} {{ $fee->currency }}</td><td><strong>{{ $fee->balance }} {{ $fee->currency }}</strong></td><td class="text-nowrap">
    @if($datePaid)
        <time datetime="{{ $showPaidTime ? $recordedAt->toIso8601String() : $datePaid->toDateString() }}">{{ ($showPaidTime ? $recordedAt : $datePaid)->translatedFormat($showPaidTime ? 'd M Y, g:i A' : 'd M Y') }}</time>
        @if($recordedAt && ! $showPaidTime)
            <small class="d-block text-secondary">{{ __('Recorded :date', ['date' => $recordedAt->translatedFormat('d M Y, g:i A')]) }}</small>
        @endif
    @else
        &mdash;
    @endif
</td><td>{{ $fee->due_date->format('d M Y') }}</td><td><span class="status-badge {{ $fee->payment_status }}">{{ ucwords(str_replace('_',' ', $fee->payment_status)) }}</span></td><td>
    @if($receipt)
        <a class="btn btn-sm btn-outline-primary" href="{{ route('finance.receipt', $receipt) }}" aria-label="{{ __('View receipt for :invoice', ['invoice' => $fee->display_number]) }}" title="{{ __('View payment receipt') }}"><i class="bi bi-eye" aria-hidden="true"></i></a>
    @else
        <span class="text-secondary" title="{{ __('No payment receipt') }}"><span aria-hidden="true">&mdash;</span><span class="visually-hidden">{{ __('No payment receipt') }}</span></span>
    @endif
</td></tr>@empty<tr><td colspan="11" class="p-4 text-center">@if(request()->attributes->get('finance_archive'))
No archived invoices match these filters. Newly paid invoices are in the current invoice list.
<a class="d-block mt-2" href="{{ route('finance.index') }}#invoice-list">View current invoices &amp; payments</a>
@else
No invoices match these filters. <a href="{{ route('finance.index') }}#invoice-list">Clear filters</a>
@endif
</td></tr>@endforelse</tbody></table></div><div class="p-3">{{ $fees->links() }}</div></div></section>
@if($isParent)</div>@endif
@endsection

@push('scripts')
    @if(auth()->user()->role !== 'parent')
        <script src="{{ asset('vendor/chart/chart.umd.min.js') }}" defer></script>
    @endif
    <script src="{{ asset('js/finance-overview.js') }}?v={{ filemtime(public_path('js/finance-overview.js')) }}" defer></script>
@endpush
