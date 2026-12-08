@if($tuitionNotices->isNotEmpty())
    <section aria-label="{{ __('Tuition announcements') }}">
        @foreach($tuitionNotices as $notice)
            <article class="alert {{ $notice['payment'] ? 'alert-success' : 'alert-warning' }} mb-3">
                <h2 class="h6 mb-1">
                    <i class="bi {{ $notice['payment'] ? 'bi-check-circle' : 'bi-calendar-exclamation' }} me-1" aria-hidden="true"></i>
                    {{ $notice['payment'] ? __('School fee paid') : ($notice['due']->isToday() ? __('School fee due today') : __('School fee overdue')) }}
                </h2>
                <div>{{ $notice['child']->name }} &middot; {{ __($notice['program']) }}</div>
                @if($notice['payment'])
                    <div>{{ __('Thank you for paying your school fee!') }}</div>
                    <div>{{ __('Paid on :date', ['date' => $notice['payment']->paid_on->format('d M Y')]) }}</div>
                    <div>{{ __('Next payment due :date', ['date' => $notice['due']->format('d M Y')]) }}</div>
                @else
                    <div>{{ __('Payment due :date', ['date' => $notice['due']->format('d M Y')]) }}</div>
                    @if($showCountdown ?? false)
                        <div>{{ trans_choice(':count day|:count days', 0) }}</div>
                    @endif
                @endif
            </article>
        @endforeach
    </section>
@endif
