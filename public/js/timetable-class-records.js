(() => {
    const dialog = document.getElementById('class-records-dialog');
    if (!dialog) return;
    const workspace = dialog.closest('.timetable-workspace');
    const content = dialog.querySelector('[data-record-content]');
    const status = dialog.querySelector('[data-record-status]');
    let pending;
    let activeDay;

    function showDay(day) {
        activeDay = day;
        content.querySelectorAll('[data-record-day]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.recordDay === day));
        });
        content.querySelectorAll('[data-record-panel]').forEach(panel => {
            panel.hidden = panel.dataset.recordPanel !== day;
        });
    }

    async function load(params, changedField) {
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const url = new URL(dialog.dataset.url);
        url.search = params.toString();
        status.textContent = dialog.dataset.loading;
        content.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { signal: request.signal });
            if (!response.ok || response.redirected) throw new Error('Schedule records unavailable');
            const html = await response.text();
            if (request.signal.aborted) return;
            const restoreFocus = document.activeElement === changedField;
            content.innerHTML = html;
            const days = [...content.querySelectorAll('[data-record-day]')];
            const day = days.find(button => button.dataset.recordDay === activeDay)
                ?? days.find(button => content.querySelector(`#class-record-${button.dataset.recordDay} .class-record-lesson`))
                ?? days[0];
            if (day) showDay(day.dataset.recordDay);
            if (restoreFocus) content.querySelector('form').elements.namedItem(changedField.name)?.focus();
            status.textContent = '';
        } catch (error) {
            if (!request.signal.aborted) status.textContent = dialog.dataset.error;
        } finally {
            if (pending === request) content.removeAttribute('aria-busy');
        }
    }

    workspace.addEventListener('click', event => {
        const opener = event.target.closest('[data-class-records-open]');
        if (!opener) return;
        activeDay = null;
        content.replaceChildren();
        dialog.showModal();
        load(new URLSearchParams({ academic_year: opener.dataset.year, class: opener.dataset.class, classroom: opener.dataset.room }));
    });

    content.addEventListener('change', event => {
        if (!event.target.matches('select')) return;
        load(new URLSearchParams(new FormData(event.target.form)), event.target);
    });
    content.addEventListener('submit', event => event.preventDefault());
    content.addEventListener('click', event => {
        const day = event.target.closest('[data-record-day]');
        if (day) showDay(day.dataset.recordDay);
    });
    const actions = dialog.querySelector('.timetable-calendar-actions');
    actions.addEventListener('click', event => {
        if (event.target.closest('[data-bs-toggle="modal"]')) dialog.close();
    });
    dialog.addEventListener('close', () => {
        pending?.abort();
        actions.open = false;
    });
})();
