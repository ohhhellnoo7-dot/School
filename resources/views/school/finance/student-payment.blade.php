@extends('school.layout')
@section('title', __('Student payment'))
@section('finance-title', __('School Fees'))
@section('content')
@if($isParentCheckout)
<section class="panel student-payment-search-panel">
    <h2><i class="bi bi-person-vcard" aria-hidden="true"></i> {{ __('Student payment') }}</h2>
    @if($children->count() > 1)
        <form action="{{ route($checkoutRoute) }}" method="get">
            <label class="form-label" for="payment-child">{{ __('Choose a child') }}</label>
            <select class="form-select w-auto" id="payment-child" name="student" data-payment-child-picker required>
                <option value="" disabled @selected(!$student)>{{ __('Select a student') }}</option>
                @foreach($children as $child)
                    <option value="{{ $child->id }}" @selected($student?->is($child))>{{ $child->name }}</option>
                @endforeach
            </select>
            <noscript><button class="btn btn-primary mt-2">{{ __('Select for payment') }}</button></noscript>
        </form>
        <p class="small text-secondary mt-2 mb-0" data-payment-child-status role="status"></p>
    @elseif($children->isEmpty())
        <p class="mb-0">{{ __('No active students are linked to your account.') }}</p>
    @endif
</section>
@else
@include('school.finance._nav', ['compactStudentPayment' => true])

<section id="fee-search" aria-labelledby="fee-search-title">

    <h2 id="fee-search-title">
        <i class="bi bi-mortarboard" aria-hidden="true"></i>
        {{ __('Student Search') }}
        <svg class="fee-campus" viewBox="0 0 320 72" fill="none" aria-hidden="true">
            <circle cx="246" cy="36" r="27" fill="#f8d898"/>
            <path d="M0 72Q60 26 138 57T320 36V72" fill="#cbe9e6"/>
            <path d="M52 72Q95 41 165 64T320 45V72" fill="#a9d9d6"/>
            <g stroke="#568895" stroke-width="1.5" stroke-linejoin="round">
                <path fill="#edf8f9" d="M103 72V40H263V72"/>
                <path fill="#81b8bf" d="M98 42L109 31H257L268 42Z"/>
                <path fill="#fff" d="M148 72V35L183 14L218 35V72"/>
                <path fill="#d3e8ed" d="M141 37L183 11L225 37H216L183 17L150 37Z"/>
                <circle cx="183" cy="29" r="5"/>
                <path d="M183 26V29L186 30M148 40H218M145 68H221M140 71H226"/>
                <path stroke-width="4" d="M156 43V66M169 43V66M197 43V66M210 43V66"/>
                <path fill="#568895" d="M177 68V54A6 6 0 0 1 189 54V68"/>
                <path stroke-width="5" stroke-dasharray="5 7" d="M111 51H143M111 61H143M226 51H258M226 61H258"/>
                <path d="M62 28q5 0 8 5q3-5 8-5M85 16q4 0 6 4q2-4 6-4"/>
            </g>
        </svg>
    </h2>
    <form action="{{ route('finance.student-payment') }}" method="get" class="student-payment-search-form" data-student-payment-search>
        <label>
            <span><i class="bi bi-person-badge" aria-hidden="true"></i>{{ __('Student name or ID') }}</span>
            <input class="form-control" type="search" name="search" value="{{ $search }}" maxlength="100" placeholder="{{ __('Enter a name or student ID') }}" autocomplete="off">
        </label>
        <label>
            <span><i class="bi bi-journal-bookmark" aria-hidden="true"></i>{{ __('Program') }}</span>
            <select name="program" class="form-select">
                <option value="">{{ __('All programs') }}</option>
                @foreach($searchPrograms as $program)
                    <option value="{{ $program }}" @selected(request('program') === $program)>{{ $program }}</option>
                @endforeach
            </select>
        </label>
        <label>
            <span><i class="bi bi-layers" aria-hidden="true"></i>{{ __('Grade') }}</span>
            <select name="grade" class="form-select">
                <option value="">{{ __('All grades') }}</option>
                @foreach($searchGrades as $grade)
                    <option value="{{ $grade }}" @selected(request('grade') === (string) $grade)>{{ __('Grade') }} {{ $grade }}</option>
                @endforeach
            </select>
        </label>
        <label>
            <span><i class="bi bi-clock" aria-hidden="true"></i>{{ __('Session') }}</span>
            <select name="session" class="form-select">
                <option value="">{{ __('All sessions') }}</option>
                @foreach(['Morning', 'Afternoon', 'Evening'] as $session)
                    <option value="{{ $session }}" @selected(request('session') === $session)>{{ __($session) }}</option>
                @endforeach
            </select>
        </label>
        <button class="btn btn-primary"><i class="bi bi-search me-1" aria-hidden="true"></i>{{ __('Search') }}</button>
    </form>
    <p class="small text-secondary mb-2" data-student-payment-status role="status"></p>
    @include('school.finance._student-payment-results')
</section>
@endif

@if($student || $isParentCheckout)
<section class="panel student-payment-workspace" id="student-payment-quote" @unless($student) hidden @endunless>
    @if($student)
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
            <span aria-hidden="true"><i class="bi bi-receipt"></i></span>
            <div>{{ $isParentCheckout ? __('Amount due') : __('Total to Collect') }}<strong>{{ collect($quote['totals'])->map(fn ($amount, $currency) => \App\Support\Money::display($amount).' '.$currency)->join(' + ') }}</strong></div>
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
                <option value="{{ $value }}" @selected(($resumeAttempt ? 'qr' : old('method')) === $value)>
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
            <div class="student-payment-khqr">
                @if(count(array_filter($quote['totals'])) > 1)
                    <p class="mb-0">{{ __('Collect one currency at a time when using KHQR.') }}</p>
                @elseif($hasBakong && count(array_filter($quote['totals'])) === 1)
                    <div data-bakong-url="{{ route($checkoutRoute.'.bakong', $student) }}" @if($resumeAttempt) data-bakong-resume="{{ $resumeAttempt }}" @endif>
                        <div class="student-payment-khqr-header">
                            <div class="d-flex align-items-center gap-2">
                                <img src="{{ asset('images/bakong-mark.svg') }}" alt="" width="24" height="24">
                                <h3>{{ __('Bakong KHQR') }}</h3>
                            </div>
                            <span>{{ __('QR payment') }}</span>
                        </div>
                        @if(config('services.bakong.sandbox'))
                            <p>{{ __('Bakong test mode') }}</p>
                        @endif
                        <button type="button" class="btn btn-primary" data-bakong-start @if($bakongLimited) hidden @endif><i class="bi bi-qr-code me-1" aria-hidden="true"></i>{{ __('Generate payment QR') }}</button>
                        <div class="student-payment-scan">
                            <div class="student-payment-qr-frame">
                                <img width="260" class="img-fluid" alt="{{ __('Scan to pay with KHQR') }}" data-bakong-qr hidden>
                            </div>
                            <div class="student-payment-scan-copy">
                                <div class="student-payment-scan-heading">
                                    <span aria-hidden="true"><i class="bi bi-phone"></i></span>
                                    <h3>{{ __('Waiting for payment') }}</h3>
                                </div>
                                <div class="student-payment-scan-timer" data-bakong-timer hidden>
                                    <i class="bi bi-clock" aria-hidden="true"></i> {{ __('QR expires in') }} <strong data-bakong-time role="timer"></strong>
                                    <span class="student-payment-qr-progress" aria-hidden="true"></span>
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
    @endif
</section>
@unless($isParentCheckout)
    @include('school.finance._student-payment-dialog')
@endunless
@endif
@endsection

@push('scripts')
<script src="{{ asset('js/student-payment-search.js') }}?v={{ filemtime(public_path('js/student-payment-search.js')) }}" defer></script>
@endpush
