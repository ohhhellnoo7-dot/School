<div class="d-print-none" data-tuition-announcements="{{ route('school.tuition.announcements') }}" aria-live="polite">
    @include('school.partials.tuition-payment-notices', [
        'tuitionNotices' => app(\App\Services\TuitionPaymentNotices::class)->forUser(auth()->user()),
    ])
</div>
