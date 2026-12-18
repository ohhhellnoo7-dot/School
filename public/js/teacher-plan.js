(() => {
    const plan = document.querySelector('#teacher-plan');
    if (!plan) return;
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            const search = document.querySelector('[data-portal-search] input[type="search"]');
            if (search?.offsetWidth) {
                event.preventDefault();
                search.focus();
            }
        }
    });
    const week = plan.querySelector('#plan-week');
    const details = plan.querySelector(':scope > details');
    const date = new Date(week.querySelector('[data-monday]').dataset.monday + 'T12:00:00');
    const format = (day, year = false) => day.toLocaleDateString(document.documentElement.lang, {
        month: 'short', day: 'numeric', year: year ? 'numeric' : undefined
    });
    let day = Math.min(4, (new Date().getDay() + 6) % 7);
    let mode = 'Week';
    const move = days => date.setDate(date.getDate() + days);
    function render() {
        const single = mode === 'Day';
        const list = mode === 'List';
        const dates = Array.from({length: 5}, (_, i) => new Date(date.getFullYear(), date.getMonth(), date.getDate() + i));
        week.querySelector('[data-range]').textContent = single ? format(dates[day], true) : format(date) + ' – ' + format(dates[4], true);
        week.querySelectorAll('[data-weekday]').forEach(cell => {
            const i = Number(cell.dataset.weekday);
            cell.hidden = single && i !== day;
            if (cell.tagName === 'TH') cell.querySelector('small').textContent = format(dates[i]);
        });
        week.querySelectorAll('[colspan]').forEach(cell => cell.colSpan = single ? 2 : 6);
        week.classList.toggle('single-day', single);
        week.querySelector('.table-responsive').hidden = list;
        week.querySelector('.plan-key').hidden = list;
        details.open = list;
        details.querySelector('summary').hidden = list;
        week.querySelectorAll('[data-mode]').forEach(button => {
            const active = mode === button.dataset.mode;
            button.classList.toggle('btn-primary', active);
            button.classList.toggle('btn-outline-secondary', !active);
            button.setAttribute('aria-pressed', String(active));
        });
    }
    week.querySelectorAll('[data-mode]').forEach(button => button.onclick = () => {
        mode = button.dataset.mode;
        render();
    });
    week.querySelectorAll('[data-step]').forEach(button => button.onclick = () => {
        const step = Number(button.dataset.step);
        if (mode === 'Day') {
            day += step;
            if (day < 0 || day > 4) move(step * 7);
            day = (day + 5) % 5;
        } else move(step * 7);
        render();
    });

})();
