function setupTimetableTeacherSessions(modal) {
    if (!modal) return;

    const content = modal.querySelector('[data-teacher-session-content]');
    const status = modal.querySelector('[data-teacher-session-status]');
    const workspace = modal.parentElement;
    const filters = ['search', 'program', 'session'].map(name => `[data-edit-teacher-${name}]`);
    const subjectChoice = modal.querySelector('[data-subject-teacher-choice]');
    let academicYear;
    let pendingLoad;
    let saving = false;

    function applyFilters() {
        const [search, program, session] = filters.map(selector => content.querySelector(selector).value);
        const query = search.trim().toLocaleLowerCase();
        let visible = false;
        for (const row of content.querySelectorAll('[data-edit-teacher]')) {
            const assignments = JSON.parse(row.dataset.assignments);
            const programs = JSON.parse(row.dataset.programs);
            const matchesAssignment = session
                ? assignments.some(assignment => assignment.session === session && (!program || assignment.program === program))
                : !program || programs.includes(program) || assignments.some(assignment => assignment.program === program);
            row.hidden = !row.dataset.name.toLocaleLowerCase().includes(query) || !matchesAssignment;
            visible ||= !row.hidden;
        }
        content.querySelector('[data-edit-teacher-empty]').hidden = visible;
    }

    async function loadTeachers(saved = false) {
        pendingLoad?.abort();
        const request = new AbortController();
        pendingLoad = request;
        if (subjectChoice && (!modal.open || !subjectChoice.value)) {
            content.replaceChildren();
            status.textContent = '';
            return;
        }
        const values = filters.map(selector => content.querySelector(selector)?.value ?? '');
        const url = new URL(modal.dataset.url, window.location.href);
        url.searchParams.set('academic_year', academicYear);
        if (subjectChoice) url.searchParams.set('subject', subjectChoice.value);
        content.replaceChildren();
        status.textContent = saved ? modal.dataset.saved : modal.dataset.loading;

        try {
            const response = await fetch(url, { signal: request.signal });
            if (!response.ok || response.redirected) throw new Error();
            const html = await response.text();
            if (request.signal.aborted) return;
            content.innerHTML = html;
            filters.forEach((selector, index) => {
                const field = content.querySelector(selector);
                field.value = values[index];
                if (field.selectedIndex === -1) field.value = '';
            });
            applyFilters();
            if (!saved) status.textContent = '';
        } catch {
            if (!request.signal.aborted) status.textContent = saved
                ? `${modal.dataset.saved} ${modal.dataset.error}` : modal.dataset.error;
        }
    }

    if (subjectChoice) {
        modal.addEventListener('subject-teachers-refresh', event => {
            academicYear = event.detail.year;
            loadTeachers();
        });
        modal.addEventListener('close', () => {
            pendingLoad?.abort();
            content.replaceChildren();
            status.textContent = '';
        });
    } else {
        modal.addEventListener('show.bs.modal', event => {
            // Keep the modal above the sticky toolbar and outside the workspace stacking context.
            document.body.append(modal);
            academicYear = event.relatedTarget.dataset.year;
            content.replaceChildren();
            loadTeachers();
        });
        modal.addEventListener('hidden.bs.modal', () => workspace.append(modal));
    }
    content.addEventListener('input', event => {
        if (event.target.matches(filters[0])) applyFilters();
    });
    content.addEventListener('change', event => {
        const field = event.target;
        if (field.matches(filters.slice(1).join(','))) applyFilters();
        const khmerSubjects = field.name === 'program' && field.form?.querySelector('[data-khmer-program-subjects]');
        if (khmerSubjects) {
            khmerSubjects.hidden = khmerSubjects.disabled = field.value !== 'Khmer';
        }
        const form = field.closest('[data-add-teacher-session]');
        if (!form) return;
        const program = form.elements.program;
        const save = form.querySelector('[type="submit"]');
        if (field.name === 'slot') {
            const options = JSON.parse(form.dataset.programOptions)[field.value] ?? [];
            program.replaceChildren(new Option(program.dataset.placeholder, ''), ...options.map(option => new Option(option.label, option.value)));
            program.disabled = !options.length;
            program.closest('label').hidden = program.disabled;
        }
        save.disabled = !program.value;
    });

    content.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-add-teacher-session], [data-save-teacher-program]')) return;
        event.preventDefault();
        if (saving) return;

        const error = form.querySelector('[data-session-error]');
        const save = event.submitter ?? form.querySelector('[type="submit"]');
        const body = new FormData(form, save);
        saving = true;
        save.disabled = true;
        error.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': modal.dataset.csrf },
                body,
            });
            if (response.status === 422) {
                const result = await response.json();
                error.textContent = Object.values(result.errors ?? {}).flat()[0] ?? modal.dataset.saveError;
            } else if (response.status === 204) {
                await loadTeachers(true);
            } else {
                error.textContent = modal.dataset.saveError;
            }
        } catch {
            error.textContent = modal.dataset.saveError;
        } finally {
            saving = false;
            save.disabled = form.hasAttribute('data-add-teacher-session') && !form.elements.program.value;
        }
    });
}

setupTimetableTeacherSessions(document.getElementById('edit-teacher-sessions'));
setupTimetableTeacherSessions(document.getElementById('class-subject-teachers'));
