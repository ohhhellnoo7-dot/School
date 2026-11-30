(() => {
    const dialog = document.getElementById('teacher-slot-dialog');
    const grid = document.getElementById('timetable-schedule');
    if (!dialog || !grid) return;

    const subjects = dialog.querySelector('select');
    const heading = dialog.querySelector('[data-slot-heading]');
    const status = dialog.querySelector('[data-slot-status]');
    const results = dialog.querySelector('[data-slot-results]');
    let slot;
    let pending;

    async function load(subject = '') {
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const url = new URL(dialog.dataset.optionsUrl);
        url.search = new URLSearchParams({
            teacher: slot.teacherSlot, academic_year: slot.year, day: slot.day, start: slot.start, end: slot.end,
        });
        if (subject) url.searchParams.set('subject', subject);
        results.replaceChildren();
        status.textContent = 'Loading…';

        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' }, signal: request.signal, cache: 'no-store',
            });
            const data = await response.json();
            if (request.signal.aborted) return;
            if (!response.ok) {
                status.textContent = response.status === 422 ? data.message : 'Could not load matching classes.';
                return;
            }

            if (!subject) {
                heading.textContent = `${data.teacher} · ${slot.day}, ${slot.start}–${slot.end}`;
                subjects.replaceChildren(new Option('Choose a subject', ''),
                    ...data.subjects.map(name => new Option(name, name)));
                subjects.disabled = data.subjects.length === 0;
                status.textContent = subjects.disabled ? 'This teacher has no subject assignments or qualifications on file.' : '';
                return;
            }

            status.textContent = data.classes.length ? '' : 'No classes match this subject and time.';
            for (const match of data.classes) {
                const item = document.createElement('li');
                item.className = 'list-group-item';
                const name = document.createElement('strong');
                name.textContent = match.class;
                const time = document.createElement('div');
                time.textContent = `${match.start}–${match.end} · ${match.scheduled ? 'Lesson scheduled' : 'Open class slot'}`;
                const assignment = document.createElement('div');
                assignment.textContent = match.teachers.length ? `Assigned teacher: ${match.teachers.join(', ')}` : 'No teacher assigned';
                item.append(name, time, assignment);
                results.append(item);
            }
        } catch {
            if (!request.signal.aborted) status.textContent = 'Could not load matching classes.';
        }
    }

    function open(button) {
        if (!button || dialog.open) return;
        slot = button.dataset;
        heading.textContent = `${slot.day}, ${slot.start}–${slot.end}`;
        subjects.replaceChildren();
        subjects.disabled = true;
        dialog.showModal();
        load();
    }

    grid.addEventListener('dblclick', event => open(event.target.closest('td')?.querySelector('[data-teacher-slot]')));
    grid.addEventListener('click', event => open(event.target.closest('[data-teacher-slot]')));
    subjects.addEventListener('change', () => load(subjects.value));
    dialog.addEventListener('close', () => pending?.abort());
})();
