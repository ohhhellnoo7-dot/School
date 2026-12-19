<aside class="study-side">
    @include('school.partials.khmer-calendar', ['calendarLocale' => $plannerLocale, 'calendarClass' => 'sd-card khmer-calendar-stacked', 'compactCalendar' => true])
    <section class="study-notice">
        <header class="study-head">
            <h2><i class="bi bi-megaphone"></i>{{ __('Today’s Notice') }}</h2>
            <a href="{{ $noticeUrl }}">{{ __('View All') }}</a>
        </header>
        <a href="{{ $noticeUrl }}">
            <i class="bi bi-calendar-event"></i>
            <span>@if($announcement)<strong>{{ $announcement->title }}</strong> {{ $announcement->body }}@else{{ __('No announcements yet.') }}@endif</span>
            <i class="bi bi-chevron-right"></i>
        </a>
    </section>
</aside>
