@foreach($sessionOptions as $session)
    @php($sessionIcon = match ($session->session) { 'Morning' => 'sun', 'Afternoon' => 'cloud-sun', 'Evening' => 'moon-stars', default => 'clock' })
    <a data-homeroom-switch href="{{ route('classrooms.homeroom', ['session' => $session->id]) }}#homeroom-roster"
        @class(['homeroom-session', 'is-selected' => $selectedSession?->is($session)])
        @if($selectedSession?->is($session)) aria-current="true" @endif>
        <i class="bi bi-{{ $sessionIcon }}" aria-hidden="true"></i>
        <span><strong>{{ __($session->session) }}</strong><small>{{ substr($session->starts_at, 0, 5) }} &ndash; {{ substr($session->ends_at, 0, 5) }}</small></span>
    </a>
@endforeach
@foreach($englishClasses as $englishClass)
    <a data-homeroom-switch href="{{ route('classrooms.homeroom', ['teaching_class' => $englishClass->id]) }}#homeroom-roster"
        @class(['homeroom-session', 'is-selected' => $selectedTeachingClass?->is($englishClass)])
        @if($selectedTeachingClass?->is($englishClass)) aria-current="true" @endif>
        <i class="bi bi-book" aria-hidden="true"></i>
        <span><strong>{{ __('English') }}</strong><small>{{ $englishClass->grade_section }}@if($englishClass->session) &middot; {{ __($englishClass->session) }}@endif</small></span>
    </a>
@endforeach
