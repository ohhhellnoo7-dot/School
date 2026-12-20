(() => {
function initializeCalendar(picker) {
    const scoreMonth = picker.querySelector('.ex-year');
    const calendar = picker.querySelector('#ex-calendar');
    const year = calendar.querySelector('select');
    const months = [...calendar.querySelectorAll('.ex-months button')];
    const steps = [...calendar.querySelectorAll('[data-step]')];
    function paintCalendar() {
        for (const step of steps) {
            const index = year.selectedIndex + Number(step.dataset.step);
            step.disabled = index < 0 || index >= year.options.length;
        }
        for (const button of months) {
            button.setAttribute('aria-pressed', scoreMonth.value === year.value + '-' + button.value);
        }
        picker.dispatchEvent(new Event('calendar-painted'));
    }
    function toggleCalendar(open) {
        calendar.hidden = !open;
        scoreMonth.setAttribute('aria-expanded', open);
        if (open) {
            year.value = scoreMonth.value.slice(0, 4) || year.dataset.initialYear;
            paintCalendar();
            year.focus();
        }
    }
    scoreMonth.onclick = () => toggleCalendar(calendar.hidden);
    year.onchange = paintCalendar;
    picker.addEventListener('calendar-years-updated', paintCalendar);
    for (const step of steps) step.onclick = () => {
        year.selectedIndex += Number(step.dataset.step);
        paintCalendar();
    };
    picker.addEventListener('close-calendar', () => toggleCalendar(false));
    picker.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !calendar.hidden) {
            event.preventDefault();
            toggleCalendar(false);
            scoreMonth.focus();
        }
    });
    picker.addEventListener('focusout', event => {
        if (event.relatedTarget && !picker.contains(event.relatedTarget)) toggleCalendar(false);
    });
    const input = picker.querySelector('[name="score_month"]');
    function choose(value, label) {
        scoreMonth.value = value;
        scoreMonth.querySelector('span').textContent = label;
        if (input) input.value = value;
        scoreMonth.dispatchEvent(new Event('change'));
        toggleCalendar(false);
        scoreMonth.focus();
    }
    for (const button of months) button.onclick = () => {
        choose(year.value + '-' + button.value, button.getAttribute('aria-label') + ' ' + year.value);
    };
    const clear = calendar.querySelector('[data-clear-period]');
    picker.addEventListener('choose-period', event => {
        const [selectedYear, number] = event.detail.split('-');
        choose(event.detail, months[Number(number)-1].getAttribute('aria-label') + ' ' + selectedYear);
    });
    if (clear) clear.onclick = () => choose('', clear.textContent);
    picker.closest('dialog')?.addEventListener('close', () => toggleCalendar(false));
}
document.querySelectorAll('.ex-period').forEach(initializeCalendar);
document.addEventListener('score-sheet-loaded', event => initializeCalendar(event.target.querySelector('.ex-period')));
document.addEventListener('click', event => {
    for (const picker of document.querySelectorAll('.ex-period')) {
        if (!picker.contains(event.target)) picker.dispatchEvent(new Event('close-calendar'));
    }
});
})();
