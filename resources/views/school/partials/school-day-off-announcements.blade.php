@php
    $announcedDaysOff = \App\Models\SchoolDayOff::active()
        ->where('ends_on', '>=', today()->toDateString())->orderBy('starts_on')->orderBy('id')->get();
@endphp
@if($showEmpty || $announcedDaysOff->isNotEmpty())
    <section class="panel mt-3 p-3 p-md-4" aria-labelledby="school-announcement-heading">
        <header class="d-flex align-items-center gap-3">
            <img src="{{ asset('images/excuse-calendar.webp') }}" alt="" width="72" height="72" decoding="async">
            <div>
                <h2 class="h4 mb-1" id="school-announcement-heading">{{ __('Announcements') }}</h2>
                @if($announcedDaysOff->isEmpty())
                    <p class="text-secondary mb-0">{{ __('No school day-off announcements right now.') }}</p>
                @endif
            </div>
        </header>
        @foreach($announcedDaysOff as $closure)
            <article class="alert alert-info mt-3 mb-0" aria-labelledby="school-day-off-announcement-{{ $closure->id }}">
            <h2 class="h6 mb-1" id="school-day-off-announcement-{{ $closure->id }}">{{ __('School day off') }}</h2>
            <div>
                <time datetime="{{ $closure->starts_on->toDateString() }}">{{ $closure->starts_on->translatedFormat('d M Y') }}</time>
                @unless($closure->starts_on->isSameDay($closure->ends_on))
                    &ndash; <time datetime="{{ $closure->ends_on->toDateString() }}">{{ $closure->ends_on->translatedFormat('d M Y') }}</time>
                @endunless
            </div>
            <p class="mb-0 text-break">{{ $closure->reason }}</p>
            </article>
        @endforeach
    </section>
@endif
