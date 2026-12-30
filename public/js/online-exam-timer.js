(() => {
    const clock = document.querySelector('[data-exam-clock]');
    const form = document.querySelector('[data-exam-answer-form]');
    if (!clock || !form) return;
    const deadline = Number(clock.dataset.ends) * 1000;
    let submitted = false;
    const tick = () => {
        const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
        const minutes = Math.floor(seconds / 60);
        clock.textContent = `${String(minutes).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`;
        if (seconds === 0 && !submitted) {
            submitted = true;
            form.requestSubmit();
        }
    };
    form.addEventListener('submit', () => { submitted = true; });
    tick();
    window.setInterval(tick, 1000);
})();
