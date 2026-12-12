@php($hour = now('Asia/Phnom_Penh')->hour)
@php($morning = __('Good morning') . ' 🌅,')
@php($afternoon = __('Good afternoon') . ' ☀️,')
@php($evening = __('Good evening') . ' 🌙,')
<span data-greeting data-morning="{{ $morning }}" data-afternoon="{{ $afternoon }}" data-evening="{{ $evening }}">{{ $hour < 12 ? $morning : ($hour < 18 ? $afternoon : $evening) }}</span>
@pushOnce('scripts', 'school-greeting')
<script>
    (() => {
        function updateGreeting() {
            const hour = new Date().getHours();
            const period = hour < 12 ? 'morning' : hour < 18 ? 'afternoon' : 'evening';
            document.querySelectorAll('[data-greeting]').forEach(element => {
                element.textContent = element.dataset[period];
            });
        }
        updateGreeting();
        setInterval(updateGreeting, 30000);
        document.addEventListener('visibilitychange', updateGreeting);
    })();
</script>
@endPushOnce
