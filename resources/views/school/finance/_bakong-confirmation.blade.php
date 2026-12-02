<dialog class="bakong-confirmation" data-bakong-confirmation aria-labelledby="bakong-confirmation-title">
    <header class="bakong-confirmation-bar">
        <span class="bakong-confirmation-brand"><i class="bi bi-shield-fill-check" aria-hidden="true"></i> {{ __('Scholar School') }}</span>
        <div class="bakong-confirmation-bar-actions">
            <button type="button" class="bakong-confirmation-motion" data-bakong-motion
                data-play-label="{{ __('Play animation') }}" data-pause-label="{{ __('Pause animation') }}">{{ __('Pause animation') }}</button>
            <button type="button" class="bakong-confirmation-close" data-bakong-close aria-label="{{ __('Close payment confirmation') }}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
    </header>
    <div class="bakong-confirmation-hero">
        <div class="bakong-confirmation-leaves" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>
        <span class="bakong-confirmation-check" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
        <h2 id="bakong-confirmation-title" tabindex="-1">{{ __('Payment Confirmed') }}</h2>
        <p>{{ __('Your payment has been successfully received via Bakong KHQR.') }}</p>
    </div>
    <section class="bakong-confirmation-paper" aria-label="{{ __('Payment details') }}">
        <div class="bakong-confirmation-details">
            <div class="bakong-confirmation-paid">
                @include('school.partials.avatar', ['person' => $student, 'size' => 48])
                <div>
                    <h3>{{ $student->name }}</h3>
                    <p>{{ $student->student_number }}@if($student->schoolClass) · {{ $student->schoolClass->name }} {{ $student->schoolClass->section }}@endif</p>
                </div>
            </div>
            <dl>
                <div><dt>{{ __('Transaction ID') }}</dt><dd><code data-bakong-confirmation-reference></code></dd></div>
                <div><dt>{{ __('Paid on') }}</dt><dd data-bakong-confirmation-date></dd></div>
                <div><dt>{{ __('Payment method') }}</dt><dd>{{ __('Bakong KHQR') }}</dd></div>
                <div><dt>{{ __('Amount paid') }}</dt><dd class="bakong-confirmation-amount" data-bakong-confirmation-amount></dd></div>
            </dl>
        </div>
        <nav class="bakong-confirmation-actions" aria-label="{{ __('Receipt actions') }}">
            <a class="btn bakong-confirmation-primary" data-bakong-confirmation-receipt><i class="bi bi-receipt" aria-hidden="true"></i> {{ __('View Receipt') }}</a>
            <a class="btn" data-bakong-confirmation-download target="_blank" rel="noopener"><i class="bi bi-download" aria-hidden="true"></i> {{ __('Download Receipt') }}</a>
            <a class="btn" href="{{ route($checkoutRoute) }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> {{ __('Back to Fees') }}</a>
        </nav>
    </section>
</dialog>
