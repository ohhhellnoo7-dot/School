<section class="weekend-lessons" aria-labelledby="weekend-lessons-heading">
    <header class="weekend-lessons-heading">
        <span class="weekend-heading-icon" aria-hidden="true"><i class="bi bi-calendar-week-fill"></i></span>
        <div>
            <h2 id="weekend-lessons-heading">{{ __('Weekend lessons') }}</h2>
            <p>{{ __('Class schedule for Saturday and Sunday') }}</p>
        </div>
    </header>
    <div class="weekend-days">
        @foreach(['Saturday' => 'SAT', 'Sunday' => 'SUN'] as $day => $shortDay)
            <section @class(['weekend-day', 'weekend-day-sunday' => $day === 'Sunday'])>
                <header class="weekend-day-heading">
                    <span class="weekend-date-badge" aria-hidden="true">{{ __($shortDay) }}</span>
                    <h3>{{ __($day) }}</h3>
                    <span class="weekend-day-art" aria-hidden="true">{{ $day === 'Saturday' ? '🎓📚' : '🎧🌳' }}</span>
                </header>
                <div class="weekend-day-lessons">
                    @forelse($weekendLessons->where('day', $day)->sortBy('starts_at') as $entry)
                        @php
                            $class = $entry->schoolClass;
                            $subject = $entry->subject?->name ?? __('Missing subject');
                            $room = $entry->classroom?->room_number ?: $entry->room;
                        @endphp
                        <article class="weekend-lesson" data-lesson-id="{{ $entry->id }}">
                            <div class="weekend-lesson-title">
                                <i class="bi bi-{{ $entry->isRelaxation() ? 'cup-hot' : (str_contains(strtolower($subject), 'listening') ? 'headphones' : 'book') }}" aria-hidden="true"></i>
                                <h4>
                                    @if($entry->isRelaxation())
                                        {{ __('Relaxation Period') }}
                                    @else
                                        <span>{{ __('Subject:') }}</span> {{ $subject }}
                                    @endif
                                </h4>
                                @if($class)
                                    <span class="weekend-pill"><i class="bi bi-mortarboard" aria-hidden="true"></i> {{ $class->name }}</span>
                                @endif
                            </div>
                            <dl class="weekend-lesson-details">
                                <div><dt><i class="bi bi-clock" aria-hidden="true"></i>{{ __('Time') }}</dt><dd>{{ substr($entry->starts_at, 0, 5) }} &ndash; {{ substr($entry->ends_at, 0, 5) }}</dd></div>
                                <div><dt><i class="bi bi-layers" aria-hidden="true"></i>{{ __('Program') }}</dt><dd>{{ implode(' – ', array_filter([$class?->program, $class?->session])) ?: '—' }}</dd></div>
                                <div><dt><i class="bi bi-person" aria-hidden="true"></i>{{ __('Teacher') }}</dt><dd>{{ $entry->isRelaxation() ? __('No teacher-led lesson') : ($entry->teacher?->name ?? __('Missing teacher')) }}</dd></div>
                                <div><dt><i class="bi bi-geo-alt" aria-hidden="true"></i>{{ __('Room') }}</dt><dd><span class="weekend-pill">{{ $room ?: '—' }}</span></dd></div>
                            </dl>
                        </article>
                    @empty
                        <p class="weekend-no-lessons">{{ __('No lessons scheduled') }}</p>
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>
</section>
