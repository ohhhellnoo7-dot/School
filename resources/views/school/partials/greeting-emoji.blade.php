@php($hour = now('Asia/Phnom_Penh')->hour)
<span aria-hidden="true" data-greeting data-morning="🌅" data-afternoon="☀️" data-evening="🌙">{{ $hour < 12 ? '🌅' : ($hour < 18 ? '☀️' : '🌙') }}</span>
