@extends('school.layout')
@section('title', __('Student payment'))
@section('finance-title', __('School Fees'))
@section('content')
@if($isParentCheckout)
<section class="panel student-payment-search-panel">
    <h2><i class="bi bi-person-vcard" aria-hidden="true"></i> {{ __('Student payment') }}</h2>
    @if($children->count() > 1)
        <p class="mb-2">{{ __('Choose a child') }}</p>
        <nav class="d-flex flex-wrap gap-2" aria-label="{{ __('Choose a child') }}">
            @foreach($children as $child)
                <div class="border rounded-3 p-3">
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span aria-hidden="true">@include('school.partials.avatar', ['person' => $child, 'size' => 48])</span>
                        <div>
                            <strong class="d-block">{{ $child->name }}</strong>
                            @if($child->schoolClass)
                                <small class="d-block text-secondary">{{ $child->schoolClass->label }}</small>
                            @endif
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-sm {{ $student?->is($child) ? 'btn-primary' : 'btn-outline-primary' }}"
                            href="{{ route($checkoutRoute, ['student' => $child->id]) }}"
                            aria-label="{{ __('Select :name for payment', ['name' => $child->name]) }}"
                            @if($student?->is($child)) aria-current="page" @endif>{{ __('Select for payment') }}</a>
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('students.family.show', $child) }}"
                            aria-label="{{ __('View profile for :name', ['name' => $child->name]) }}">{{ __('View profile') }}</a>
                    </div>
                </div>
            @endforeach
        </nav>
    @elseif($children->isEmpty())
        <p class="mb-0">{{ __('No active students are linked to your account.') }}</p>
    @endif
</section>
@else
@include('school.finance._nav', ['compactStudentPayment' => true])

<section class="panel student-payment-search-panel">
    <h2><i class="bi bi-people" aria-hidden="true"></i> {{ __('Find a Student') }}</h2>
    <form action="{{ route('finance.student-payment') }}" method="get" class="student-payment-search-form" data-student-payment-search>
        <div><i class="bi bi-search" aria-hidden="true"></i><input class="form-control" type="search" name="search" value="{{ $search }}" maxlength="100" aria-label="{{ __('Student name or ID') }}" placeholder="{{ __('Start typing a student name or ID…') }}" autocomplete="off"></div>
        <button class="btn btn-primary"><i class="bi bi-search me-1" aria-hidden="true"></i>{{ __('Search') }}</button>
    </form>
    <p class="small text-secondary mb-2" data-student-payment-status role="status"></p>
    @include('school.finance._student-payment-results')
</section>
@endif

@if($student)
<section class="panel student-payment-workspace" id="student-payment-quote">
    @if($invoices->isNotEmpty())
        @include('school.finance._student-payment-invoices')
    @endif
    <p class="small text-secondary mb-2" data-payment-preview-status role="status"></p>
    @fragment('student-payment-preview')
    <div data-payment-preview>
    <div class="student-payment-workspace-head">
      <div class="student-payment-profile">
        @include('school.partials.avatar', ['person' => $student, 'size' => 68])
        <div><h2>{{ $student->name }} <small>{{ $student->student_number }}</small></h2>
        @if($student->schoolClass)<span class="student-payment-level"><i class="bi bi-mortarboard-fill" aria-hidden="true"></i> {{ $student->schoolClass->name }} {{ $student->schoolClass->section }} @if($level = \App\Services\StudentTuitionPayment::level($student->schoolClass)) · {{ __('Level') }} {{ $level }} @endif</span>@endif
        @if($isParentCheckout && $children->count() === 1)
            <a class="text-link d-block" href="{{ route('students.family.show', $student) }}">{{ __('View profile') }}</a>
        @endif
        </div>
      </div>
      <div class="student-payment-periods">
    <nav class="d-flex flex-wrap gap-2" aria-label="{{ __('Additional tuition months') }}">
        @foreach([1, 6, 12] as $duration)
            <a href="{{ route($checkoutRoute, ['student' => $student->id, 'months' => $duration, 'select_programs' => 1, 'enrollments' => $selection]) }}#student-payment-quote" data-payment-duration="{{ $duration }}" class="btn {{ $months === $duration ? 'btn-primary' : 'btn-outline-primary' }}" @if($months === $duration) aria-current="true" @endif><i class="bi bi-calendar-event me-1" aria-hidden="true"></i> {{ trans_choice(':count month|:count months', $duration) }}</a>
        @endforeach
    </nav>
    <p><i class="bi bi-info-circle me-1" aria-hidden="true"></i> {{ __('Tick the programs to include in this payment. Paid months are skipped.') }}</p>
      </div>
    </div>
    @if($choices->isNotEmpty())
        @php
            $quotedRows = collect($quote['rows'] ?? [])->keyBy('enrollment');
            $tasksByClass = collect($quote['tasks'] ?? [])->groupBy('class.id');
            $existingByEnrollment = collect($quote['existing'] ?? [])->groupBy('enrollment_key');
        @endphp
        <form method="get" action="{{ route($checkoutRoute) }}#student-payment-quote" data-payment-selection>
        <input type="hidden" name="student" value="{{ $student->id }}">
        <input type="hidden" name="months" value="{{ $months }}">
        <input type="hidden" name="select_programs" value="1">
        <div class="table-responsive student-payment-program-table">
            <table class="table mb-0">
                <thead><tr><th scope="col"><input type="checkbox" class="form-check-input" data-payment-select-all aria-label="{{ __('Select all programs') }}" @checked(count($selection) === $choices->count())></th><th scope="col">{{ __('Program') }}</th><th scope="col">{{ __('Class / level') }}</th><th scope="col">{{ __('Session') }}</th><th scope="col">{{ __('Months covered') }}</th><th scope="col" class="text-end">{{ __('Amount') }}</th></tr></thead>
                <tbody>
                    @foreach($choices as $key => $class)
                        @php
                            $amounts = [];
                            foreach ($tasksByClass->get($class->id, []) as $task) {
                                $currency = $task['rate']->currency;
                                $amounts[$currency] = ($amounts[$currency] ?? 0) + $task['amount'];
                            }
                            foreach ($existingByEnrollment->get($key, []) as $invoice) {
                                $amounts[$invoice->currency] = ($amounts[$invoice->currency] ?? 0) + $invoice->balanceCents();
                            }
                        @endphp
                        <tr>
                            <td><input type="checkbox" class="form-check-input" name="enrollments[]" value="{{ $key }}" aria-label="{{ __('Include :program :class :session', ['program' => $class->program, 'class' => $class->name, 'session' => $class->session]) }}" @checked(in_array($key, $selection, true))></td>
                            <td><i class="bi bi-book me-2" aria-hidden="true"></i><strong>{{ $class->program }}</strong></td>
                            <td>{{ $class->name }} {{ $class->section }} · {{ __('Level') }} {{ \App\Services\StudentTuitionPayment::level($class) }}</td>
                            <td><span class="student-payment-session" data-session="{{ strtolower($class->session ?? '') }}"><i class="bi bi-{{ $class->session === 'Evening' ? 'moon-stars' : 'sun' }}" aria-hidden="true"></i> {{ $class->session }}</span></td>
                            <td><i class="bi bi-calendar-event me-1" aria-hidden="true"></i> {{ collect($quotedRows->get($key)['dates'] ?? [])->map(fn ($date) => \Illuminate\Support\Carbon::createFromFormat('!Y-m', $date)->translatedFormat('M Y'))->join(', ') ?: '—' }}</td>
                            <td class="text-end student-payment-row-amount">{{ collect($amounts)->map(fn ($amount, $currency) => \App\Support\Money::display($amount).' '.$currency)->join(' + ') ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <noscript><button class="btn btn-outline-primary mb-3">{{ __('Update payment preview') }}</button></noscript>
        </form>
    @endif
    @if($rateIssue && $isParentCheckout)
        <div class="alert alert-warning mb-0">{{ __('This tuition period is unavailable. Choose another period or contact the school.') }}</div>
    @elseif($rateIssue)
        @include('school.finance._student-tuition-warning')
    @elseif($problem)
        <div class="alert alert-warning mb-0">{{ $problem }}</div>
    @elseif($quote)
        @if($existingByEnrollment->has(''))
        <ul class="list-unstyled small mb-2" aria-label="{{ __('Combined invoices') }}">
            @foreach($existingByEnrollment->get('') as $invoice)
                <li><a href="{{ route('finance.invoice', $invoice) }}">{{ $invoice->display_number }}</a> · {{ __('Existing balance') }} · {{ \App\Support\Money::display($invoice->balanceCents()) }} {{ $invoice->currency }}</li>
            @endforeach
        </ul>
        @endif
        <div class="student-payment-collection-total">
            <span><i class="bi bi-database-fill" aria-hidden="true"></i></span>
            <div>{{ __('Total to Collect') }}<strong>{{ collect($quote['totals'])->map(fn ($amount, $currency) => \App\Support\Money::display($amount).' '.$currency)->join(' + ') }}</strong></div>
            <img src="{{ asset('images/student-fees-banner.png') }}" alt="">
        </div>
        <form method="post" action="{{ route($isParentCheckout ? 'finance.family-payment.bakong' : 'finance.student-payment.store', $student) }}" class="student-payment-record-form" data-payment-record>
            @csrf
            <input type="hidden" name="months" value="{{ $months }}">
            <input type="hidden" name="request_key" value="{{ old('request_key', (string) \Illuminate\Support\Str::uuid()) }}">
            <input type="hidden" name="fingerprint" value="{{ $quote['fingerprint'] }}">
            @foreach($selection as $key)
                <input type="hidden" name="enrollments[]" value="{{ $key }}">
            @endforeach
            @if($isParentCheckout)
                <input type="hidden" name="method" value="qr">
            @else
            <div class="tuition-method-field"><label class="form-label" for="tuition-method"><i class="bi bi-credit-card me-1" aria-hidden="true"></i>{{ __('Payment Method') }}</label><select required class="form-select tuition-method-select" id="tuition-method" name="method">
            <button type="button"><selectedcontent></selectedcontent></button>
            @foreach([
                'cash' => ['💵', 'Cash'],
                'qr' => ['▦', 'Bakong KHQR'],
                'bank_transfer' => ['🏦', 'Bank transfer'],
                'other' => ['⋯', 'Other'],
            ] as $value => [$icon, $label])
                <option value="{{ $value }}" @selected(old('method') === $value)>
                    @if($value === 'qr')
                        <img class="tuition-method-mark" src="{{ asset('images/bakong-mark.svg') }}" width="19" height="19" alt="">
                        <span class="tuition-method-mark-fallback" aria-hidden="true">{{ $icon }}</span>
                    @else
                        <span aria-hidden="true">{{ $icon }}</span>
                    @endif
                    {{ __($label) }}
                </option>
            @endforeach</select></div>
            <div><label class="form-label" for="tuition-reference"><i class="bi bi-tag me-1" aria-hidden="true"></i>{{ __('Reference') }}</label><input class="form-control" id="tuition-reference" name="reference" maxlength="120" value="{{ old('reference') }}" placeholder="{{ __('Bank transaction reference for KHQR') }}"></div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>{{ __('Collect Payment') }}</button>
            @endif
            <div class="student-payment-khqr border rounded p-3">
                @if(count(array_filter($quote['totals'])) > 1)
                    <p class="mb-0">{{ __('Collect one currency at a time when using KHQR.') }}</p>
                @elseif($hasBakong && count(array_filter($quote['totals'])) === 1)
                    <div data-bakong-url="{{ route($checkoutRoute.'.bakong', $student) }}">
                        @if(config('services.bakong.sandbox'))
                            <p>{{ __('Bakong test mode') }}</p>
                        @endif
                        <button type="button" class="btn btn-primary" data-bakong-start @if($bakongLimited) hidden @endif><i class="bi bi-qr-code me-1" aria-hidden="true"></i>{{ __('Generate payment QR') }}</button>
                        <div class="student-payment-scan">
                            <img width="260" class="img-fluid" alt="{{ __('Scan to pay with KHQR') }}" data-bakong-qr hidden>
                            <div class="student-payment-scan-copy">
                                <div class="student-payment-scan-heading">
                                    <span aria-hidden="true"><i class="bi bi-phone"></i></span>
                                    <h3>{{ __('Waiting for payment') }}</h3>
                                </div>
                                <div class="student-payment-scan-timer" data-bakong-timer hidden>
                                    <i class="bi bi-clock" aria-hidden="true"></i> {{ __('QR expires in') }} <strong data-bakong-time role="timer"></strong>
                                </div>
                                <p class="mt-2 mb-0" data-bakong-status role="status"></p>
                                <button type="button" class="btn btn-outline-primary mt-2" data-bakong-check hidden>{{ __('Check payment again') }}</button>
                                <div class="alert alert-warning mb-0 mt-2" data-bakong-limit @unless($bakongLimited) hidden @endunless role="status">
                                    <strong>{{ __('Bakong verification is temporarily unavailable') }}</strong>
                                    <p class="mb-2">{{ __('QR generation will resume when Bakong resets its daily limit. If you already paid, keep your bank receipt and check the original payment before paying again.') }}</p>
                                    <button type="button" class="btn btn-outline-primary" data-bakong-availability>{{ __('Check availability') }}</button>
                                    <p class="mb-0 mt-2" data-bakong-availability-status role="status"></p>
                                </div>
                            </div>
                        </div>
                    </div>
                @elseif($hasBakong)
                    <p class="mb-0">{{ __('No amount is due for this selection.') }}</p>
                @else
                    <p class="mb-0">{{ $isParentCheckout ? __('Bakong checkout is currently unavailable. Contact the school for payment options.') : __('Automatic Bakong checkout is unavailable until the receiving account and API token are configured.') }}</p>
                @endif
            </div>
            @unless($isParentCheckout)
                <div class="form-check student-payment-record-confirm"><input type="checkbox" class="form-check-input" name="confirmed" value="1" id="tuition-confirmed" required><label class="form-check-label" for="tuition-confirmed">{{ __('I confirm the school received the amount shown.') }}</label></div>
            @endunless
            <p class="text-danger mt-2 mb-0" data-payment-record-error role="alert" hidden></p>
        </form>
        <section class="student-payment-success" data-bakong-success aria-labelledby="bakong-payment-confirmed" hidden>
            <div class="student-payment-success-mark" aria-hidden="true"><i class="bi bi-check-lg"></i></div>
            <div class="student-payment-success-copy">
                <h3 id="bakong-payment-confirmed" tabindex="-1">{{ __('Payment confirmed') }}</h3>
                <p>{{ $student->name }} <span aria-hidden="true">·</span> {{ __('Bakong KHQR') }}</p>
            </div>
            <div class="student-payment-success-total">
                <span>{{ __('Amount paid') }}</span>
                <strong data-bakong-paid-amount></strong>
            </div>
            <a class="btn btn-primary student-payment-success-receipt" data-bakong-receipt>
                <i class="bi bi-receipt" aria-hidden="true"></i> {{ __('View receipt') }}
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>
        </section>
        @include('school.finance._bakong-confirmation')
    @endif
    </div>
    @endfragment
</section>
@unless($isParentCheckout)
    @include('school.finance._student-payment-dialog')
@endunless
@endif
@endsection

@push('scripts')
<script src="{{ asset('js/student-payment-search.js') }}?v={{ filemtime(public_path('js/student-payment-search.js')) }}" defer></script>
@endpush
