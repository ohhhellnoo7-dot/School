<div class="teacher-weekend">
    <img src="{{ asset($sunday ? 'images/teacher-weekend-sunday.png' : 'images/teacher-weekend.png') }}" alt="" decoding="async">
    <h3>{{ __("It's the Weekend!") }}</h3>
    @unless($isSchedulePreview)
        <p>{{ __('You have no teaching periods scheduled today.') }}</p>
    @endunless
    <span class="teacher-weekend-label"><i class="bi bi-calendar2-check" aria-hidden="true"></i> {{ __('Weekend Day') }}</span>
</div>
