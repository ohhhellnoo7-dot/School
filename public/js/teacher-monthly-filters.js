(() => {
    const form = document.getElementById('teacher-monthly-filters');
    if (!form) return;

    const search = form.elements.search;
    const sections = ['teacher-attendance-summary', 'teacher-attendance-day-actions', 'teacher-attendance-results'];
    let timer;
    let pending;

    form.addEventListener('change', (event) => {
        if (!['month', 'program', 'session', 'date'].includes(event.target.name)) return;
        // A selected day takes priority on the server, so clear it when changing months.
        if (event.target.name === 'month') form.elements.date.value = '';
        if (!form.reportValidity()) return;

        form.requestSubmit();
    });

    search.addEventListener('input', (event) => {
        clearTimeout(timer);
        pending?.abort();
        if (!event.isComposing) timer = setTimeout(updateSearch, 250);
    });
    search.addEventListener('compositionend', () => {
        clearTimeout(timer);
        timer = setTimeout(updateSearch, 250);
    });

    async function updateSearch() {
        const request = new AbortController();
        pending = request;
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form));
        try {
            const response = await fetch(url, {
                signal: request.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok || response.redirected) return;
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updates = sections.map(id => html.getElementById(id));
            if (request.signal.aborted || updates.some(section => !section)) return;

            sections.forEach((id, index) => document.getElementById(id).replaceWith(updates[index]));
            window.history.replaceState(null, '', url);
        } catch (error) {
            if (error.name !== 'AbortError') console.error('Could not update teacher attendance search.', error);
        }
    }
})();
