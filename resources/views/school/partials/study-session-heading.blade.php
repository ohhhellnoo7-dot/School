<h3 class="study-session-heading">
    <span aria-hidden="true">{{ match (str_starts_with($session, 'Evening ') ? 'Evening' : $session) { 'Morning' => '🌅', 'Afternoon' => '☀️', 'Evening' => '🌙' } }}</span>{{ __($session) }} {{ __('Session') }}
</h3>
