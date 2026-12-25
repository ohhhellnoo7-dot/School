@php
    $calendarLocale = $calendarLocale ?? app()->getLocale();
@endphp
<section id="dashboard-khmer-calendar" class="khmer-calendar {{ $calendarClass ?? 'border-top p-3' }}" aria-labelledby="khmer-calendar-title" lang="{{ $calendarLocale }}" data-holiday-labels="{{ json_encode(__('khmer-calendar.holidays', [], $calendarLocale)) }}" data-holiday-schedules="{{ json_encode(config('khmer-holidays')) }}">
    <div class="khmer-calendar-header">
        <div class="khmer-calendar-heading">
            <span class="khmer-calendar-icon"><i class="bi bi-calendar3" aria-hidden="true"></i></span>
            <div>
                <h3 id="khmer-calendar-title">{{ __('khmer-calendar.title', [], $calendarLocale) }}</h3>
                <p>{{ __('khmer-calendar.subtitle', [], $calendarLocale) }}</p>
            </div>
        </div>
        <div class="khmer-calendar-controls" data-calendar-controls hidden>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-calendar-action="previous" aria-label="{{ __('khmer-calendar.previous', [], $calendarLocale) }}"><i class="bi bi-chevron-left" aria-hidden="true"></i></button>
            @if($compactCalendar ?? false)
                <span class="sd-calendar-month-label" data-calendar-month-label aria-hidden="true"></span>
                <span class="sd-calendar-live" aria-label="{{ __('Current Cambodia time') }}">
                    <i aria-hidden="true"></i><span class="sd-calendar-live-label">{{ __('Live') }}</span><time data-calendar-live-time></time>
                </span>
            @else
                <button type="button" class="btn btn-outline-secondary btn-sm" data-calendar-action="today"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>{{ __('khmer-calendar.today', [], $calendarLocale) }}</button>
            @endif
            <button type="button" class="btn btn-outline-secondary btn-sm" data-calendar-action="next" aria-label="{{ __('khmer-calendar.next', [], $calendarLocale) }}"><i class="bi bi-chevron-right" aria-hidden="true"></i></button>
        </div>
    </div>
    <div class="khmer-calendar-layout" data-calendar-layout hidden>
        <div class="khmer-calendar-month">
            <table class="khmer-calendar-grid">
                <caption data-calendar-month @class(['visually-hidden' => $compactCalendar ?? false])></caption>
                <thead><tr>
                    @php
                        $weekdays = __('khmer-calendar.weekdays', [], $calendarLocale);
                        if ($compactCalendar ?? false) {
                            $weekdays[] = array_shift($weekdays);
                        }
                    @endphp
                    @foreach($weekdays as $weekday)
                        <th scope="col">{{ $weekday }}</th>
                    @endforeach
                </tr></thead>
                <tbody></tbody>
            </table>
            <div class="khmer-calendar-legend">
                    @if($compactCalendar ?? false)
                        <button type="button" data-calendar-action="today"><i class="bi bi-calendar-event" aria-hidden="true"></i> {{ __('khmer-calendar.today', [], $calendarLocale) }}</button>
                    @else
                        <span><i class="bi bi-calendar-event" aria-hidden="true"></i> {{ __('khmer-calendar.today', [], $calendarLocale) }}</span>
                    @endif
                    <span class="khmer-calendar-holiday-key"><i class="bi bi-flag-fill" aria-hidden="true"></i> {{ __('khmer-calendar.holiday', [], $calendarLocale) }}</span>
                    <span class="khmer-calendar-weekend-key"><i class="bi bi-calendar2-week" aria-hidden="true"></i> {{ __('khmer-calendar.weekend', [], $calendarLocale) }}</span>
                    @if($isTeacher ?? false)
                        <span class="text-success" data-teaching-key @if(empty($weekendLessons)) hidden @endif><i class="bi bi-circle-fill" aria-hidden="true"></i> {{ __('Teaching scheduled') }}</span>
                    @endif
            </div>
        </div>
        @if($compactCalendar ?? false)
            <div class="sd-calendar-details">
        @endif
        <div class="khmer-calendar-sidebar">
            <div class="khmer-calendar-selection" aria-live="polite" aria-atomic="true">
                    <h4><i class="bi bi-calendar-check" aria-hidden="true"></i> {{ __('khmer-calendar.selected', [], $calendarLocale) }}</h4>
                    <p class="khmer-calendar-solar" data-calendar-solar></p>
                    <div class="khmer-calendar-detail">
                        <i class="bi bi-moon-stars" aria-hidden="true"></i>
                        <p><span>{{ __('khmer-calendar.lunar', [], $calendarLocale) }}</span> <span data-calendar-date lang="km"></span></p>
                    </div>
                    <div class="khmer-calendar-detail khmer-calendar-holiday-key" data-selected-holiday hidden>
                        <i class="bi bi-flag-fill" aria-hidden="true"></i>
                        <p></p>
                    </div>
                    <div class="khmer-calendar-detail khmer-calendar-weekend-key" data-selected-weekend hidden>
                        <i class="bi bi-calendar2-week" aria-hidden="true"></i>
                        <p>{{ __('khmer-calendar.weekend', [], $calendarLocale) }}</p>
                    </div>
            </div>
            <div class="khmer-calendar-holidays" data-calendar-holidays hidden>
                    <h4><i class="bi bi-flag" aria-hidden="true"></i> {{ __('khmer-calendar.public_holidays', [], $calendarLocale) }}</h4>
                    <ul></ul>
                    <p class="mb-0" data-holiday-coverage hidden>{{ __('khmer-calendar.coverage', [], $calendarLocale) }}</p>
            </div>
        </div>
        @if($compactCalendar ?? false)</div>@endif
    </div>
    <p class="small mb-0" data-calendar-fallback>{{ __('khmer-calendar.fallback', [], $calendarLocale) }}</p>
</section>
