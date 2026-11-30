(() => {
    const dialog = document.getElementById('teacher-slot-dialog');
    const confirmation = document.getElementById('teacher-replacement-dialog');
    const grid = document.getElementById('timetable-schedule');
    if (!dialog || !confirmation || !grid) return;

    const subjects = dialog.querySelector('select');
    const heading = dialog.querySelector('[data-slot-heading]');
    const status = dialog.querySelector('[data-slot-status]');
    const results = dialog.querySelector('[data-slot-results]');
    const progress = confirmation.querySelector('[data-replacement-progress]');
    const progressTitle = confirmation.querySelector('[data-replacement-progress-title]');
    const progressMessage = confirmation.querySelector('[data-replacement-progress-message]');
    const replacementError = confirmation.querySelector('[data-replacement-error]');
    const confirmationDetails = confirmation.querySelector('.teacher-replacement-details');
    const confirmationActions = confirmation.querySelector('.teacher-replacement-actions');
    let slot;
    let pending;
    let replacing = false;
    let proposedReplacement;
    let teacherName;
    let teacherProfileUrl;
    let teacherPhotoUrl;

    function appendProfile(container, name, url, photoUrl) {
        const profile = document.createElement(url ? 'a' : 'span');
        profile.className = 'teacher-replacement-profile';
        if (url) {
            profile.href = url;
            profile.target = '_blank';
            profile.rel = 'noopener';
        }
        const avatar = document.createElement('span');
        avatar.className = 'teacher-replacement-avatar bi bi-person-fill';
        avatar.setAttribute('aria-hidden', 'true');
        if (photoUrl) {
            const photo = document.createElement('img');
            photo.alt = '';
            photo.addEventListener('error', () => photo.remove(), { once: true });
            photo.src = photoUrl;
            avatar.append(photo);
        }
        profile.append(avatar, name);
        container.append(profile);
    }

    function detail(parent, value, className = '') {
        const line = document.createElement('div');
        line.className = className;
        line.textContent = value;
        parent.append(line);
    }

    function confirmReplacement(match, subject, button) {
        if (replacing) return;
        replacementError.hidden = true;
        proposedReplacement = { match, button };
        const currentTeacher = confirmation.querySelector('[data-replacement-current]');
        currentTeacher.replaceChildren();
        const profiles = new Map(match.lessons.map(lesson => [
            lesson.teacher_profile_url || lesson.teacher,
            lesson,
        ]));
        for (const lesson of profiles.values()) {
            appendProfile(currentTeacher, lesson.teacher || currentTeacher.dataset.unassigned, lesson.teacher_profile_url, lesson.teacher_photo_url);
        }
        const newTeacher = confirmation.querySelector('[data-replacement-teacher]');
        newTeacher.replaceChildren();
        appendProfile(newTeacher, teacherName, teacherProfileUrl, teacherPhotoUrl);
        const details = {
            class: match.class, subject, year: slot.year, count: match.lessons.length,
        };
        for (const [field, value] of Object.entries(details)) {
            confirmation.querySelector(`[data-replacement-${field}]`).textContent = value;
        }
        confirmation.showModal();
    }

    async function replace({ match, button }) {
        const request = new AbortController();
        const timeout = window.setTimeout(() => request.abort(), 5 * 60 * 1000);
        replacing = true;
        button.disabled = true;
        replacementError.hidden = true;
        confirmationDetails.hidden = true;
        confirmationActions.hidden = true;
        progress.hidden = false;
        progressTitle.focus();
        try {
            const response = await fetch(match.replacement.url, {
                method: 'PUT',
                signal: request.signal,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': dialog.dataset.csrf,
                },
                body: JSON.stringify({
                    teacher: slot.teacherSlot, academic_year: slot.year, version: match.replacement.version,
                }),
            });
            const data = await response.json();
            if (response.ok) {
                progress.classList.add('is-saved');
                progressTitle.textContent = 'Replacement saved';
                progressMessage.textContent = 'Refreshing the timetable…';
                window.setTimeout(() => window.location.reload(), 850);
                return;
            }
            replacementError.textContent = Object.values(data.errors ?? {}).flat()[0] || data.message || 'Could not replace the teacher.';
        } catch {
            replacementError.textContent = request.signal.aborted
                ? 'The server took more than five minutes to respond. Reload the timetable to check whether the change was saved.'
                : 'Could not confirm the replacement. Reload the timetable to check the assignment.';
        } finally {
            window.clearTimeout(timeout);
        }
        replacing = false;
        button.disabled = false;
        progress.hidden = true;
        confirmationDetails.hidden = false;
        confirmationActions.hidden = false;
        replacementError.hidden = false;
        confirmationActions.querySelector('[value="cancel"]').focus();
    }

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
                teacherName = data.teacher;
                teacherProfileUrl = data.teacher_profile_url;
                teacherPhotoUrl = data.teacher_photo_url;
                heading.textContent = `${data.teacher} · ${slot.day}, ${slot.start}–${slot.end}`;
                subjects.replaceChildren(new Option('Choose a subject', ''),
                    ...data.subjects.map(name => new Option(name, name)));
                subjects.disabled = data.subjects.length === 0;
                status.textContent = subjects.disabled ? 'This teacher has no subject assignments or qualifications on file.' : '';
                return;
            }

            status.textContent = data.classes.length ? '' : 'No scheduled lessons or open class slots found for this subject.';
            for (const match of data.classes) {
                const item = document.createElement('li');
                item.className = 'list-group-item';
                const name = document.createElement('strong');
                name.textContent = match.class;
                item.append(name);
                if (match.scheduled) {
                    for (const lesson of match.lessons) {
                        const block = document.createElement('div');
                        block.className = 'mt-2';
                        detail(block, `${lesson.day}, ${lesson.start}–${lesson.end} · ${lesson.matches_slot ? 'Overlaps selected slot' : 'Outside selected slot'}`);
                        detail(block, lesson.teacher ? `Assigned teacher: ${lesson.teacher}` : 'No teacher assigned');
                        detail(block, lesson.availability, lesson.availability === 'Available' ? 'text-success' : 'text-danger');
                        item.append(block);
                    }
                    if (match.blocker) detail(item, match.blocker, 'small text-secondary mt-2');
                    if (match.replacement) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'btn btn-sm btn-outline-primary mt-2';
                        button.textContent = 'Replace teacher';
                        button.addEventListener('click', () => confirmReplacement(match, subject, button));
                        item.append(button);
                    }
                } else {
                    detail(item, `${slot.day}, ${match.start}–${match.end} · Open class slot`);
                    detail(item, match.availability);
                }
                results.append(item);
            }
        } catch {
            if (!request.signal.aborted) status.textContent = 'Could not load matching classes.';
        }
    }

    function open(button) {
        if (!button || dialog.open || replacing) return;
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
    confirmation.querySelector('form').addEventListener('submit', event => {
        if (replacing) {
            event.preventDefault();
            return;
        }
        if (event.submitter?.value !== 'replace') return;
        event.preventDefault();
        replace(proposedReplacement);
    });
    confirmation.addEventListener('cancel', event => {
        if (replacing) event.preventDefault();
    });
    confirmation.addEventListener('close', () => {
        proposedReplacement = null;
    });
})();
