@php
    $announcedDaysOff = \App\Models\SchoolDayOff::announced()
        ->with('creator:id,name,role,gender,profile_photo_path')->orderBy('starts_on')->orderBy('id')->get();
    $insideStudentCard = ($showTuitionDue ?? false) && auth()->user()?->role === 'student';
    $tuitionNotices = $insideStudentCard
        ? app(\App\Services\TuitionPaymentNotices::class)->forUser(auth()->user(), includeRecentPayments: false)
        : collect();
@endphp
@if($showEmpty || $announcedDaysOff->isNotEmpty())
    @unless($insideStudentCard)
    <section class="school-announcement-panel" aria-labelledby="school-announcement-heading">
        <header class="school-announcement-header">
            <div class="school-announcement-calendar" aria-hidden="true">
                <i class="bi bi-calendar3"></i>
                <i class="bi bi-mortarboard-fill"></i>
            </div>
            <h2 id="school-announcement-heading">{{ __('School Announcement') }}</h2>
        </header>
    @endunless
        @include('school.partials.tuition-payment-notices', ['showCountdown' => true])
        @if(!$insideStudentCard && $announcedDaysOff->isEmpty())
            <p class="school-announcement-empty">{{ __('No school day-off announcements right now.') }}</p>
        @endif
        @foreach($announcedDaysOff as $closure)
            <article class="school-announcement-item" aria-labelledby="school-day-off-announcement-{{ $closure->id }}">
                <div class="school-announcement-symbol" aria-hidden="true"><i class="bi bi-megaphone-fill"></i></div>
                <div class="school-announcement-content">
                    <div class="school-announcement-line">
                        <h3 id="school-day-off-announcement-{{ $closure->id }}">{{ __('School day off') }}</h3>
                        <div class="school-announcement-detail">
                            <i class="bi bi-calendar-event" aria-hidden="true"></i>
                            <span>
                                <time datetime="{{ $closure->starts_on->toDateString() }}">{{ $closure->starts_on->translatedFormat('d M Y') }}</time>
                                @unless($closure->starts_on->isSameDay($closure->ends_on))
                                    &ndash; <time datetime="{{ $closure->ends_on->toDateString() }}">{{ $closure->ends_on->translatedFormat('d M Y') }}</time>
                                @endunless
                            </span>
                        </div>
                    </div>
                    <div class="school-announcement-line school-announcement-byline">
                        @if($closure->creator)
                            <div class="school-announcement-author">
                                <img src="{{ $closure->creator->profile_photo_url }}" alt="" width="24" height="24" loading="lazy" decoding="async">
                                <span>{{ $closure->creator->name }}</span>
                            </div>
                        @endif
                        <p class="school-announcement-reason">{{ $closure->reason }}</p>
                    </div>
                </div>
            </article>
        @endforeach
    @unless($insideStudentCard)
        </section>
    @endunless
@endif
