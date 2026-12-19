<h3 class="study-session-heading">
    <span aria-hidden="true">{{ match ($session) { 'Morning' => '🌅', 'Afternoon' => '☀️', 'Evening' => '🌙' } }}</span>{{ __($session) }} {{ __('Session') }}
</h3>
