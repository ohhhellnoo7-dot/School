function filterTimetableEveningOptions(field, program) {
    if (field.disabled) return field.value;
    const split = JSON.parse(field.dataset.splitPrograms || '[]').includes(program);
    for (const option of field.options) {
        if (!option.value.startsWith('Evening')) continue;
        option.hidden = !!program && (option.value === 'Evening' ? split : !split);
        if (option.hidden && option.selected) field.value = '';
    }
    return field.value;
}

function setupTimetableTeacherSessions(modal) {
    if (!modal) return;

    const content = modal.querySelector('[data-teacher-session-content]');
    const status = modal.querySelector('[data-teacher-session-status]');
    const workspace = modal.parentElement;
    const filters = ['search', 'program', 'session'].map(name => `[data-edit-teacher-${name}]`);
    const subjectChoice = modal.querySelector('[data-subject-teacher-choice]');
    let classDays = 'weekday';
    let academicYear;
    let lesson;
    let chooseLesson;
    let classSession;
    let classId;
    let swapTarget;
    let pendingLoad;
    let saving = false;

    const teacherIndex = new WeakMap();
    function syncDistinctSubjectChoices(form) {
        const selects = [...form.querySelectorAll('select[name="subjects[]"], select[name="session_subjects[]"]')]
            .filter(select => !select.disabled);
        for (const select of selects) {
            const selectedElsewhere = new Set(selects
                .filter(other => other !== select)
                .map(other => other.value)
                .filter(Boolean));
            for (const option of select.options) {
                option.disabled = Boolean(option.value && selectedElsewhere.has(option.value));
            }
        }
    }

    function updateKhmerSessionSubjects(form) {
        const subjects = form.querySelector('[data-khmer-session-subjects]');
        if (!subjects) return;

        const program = form.elements.program?.value ?? '';
        const slot = form.elements.slot?.value ?? form.querySelector('input[name="slot"]')?.value ?? '';
        const sourceSlot = subjects.dataset.subjectSourceSlot ?? '';
        const locked = subjects.dataset.subjectsLocked === 'true'
            || sourceSlot === '__primary__'
            || Boolean(sourceSlot && slot && sourceSlot !== slot);
        const active = program === 'Khmer';

        subjects.hidden = !active;
        subjects.querySelectorAll('select[name="session_subjects[]"]').forEach((select, index) => {
            select.disabled = !active || locked;
            select.required = active && !locked && index < Number(subjects.dataset.requiredSubjectCount || 1);
        });
        subjects.querySelectorAll('[data-locked-session-subject]').forEach(input => {
            input.disabled = !active || !locked;
        });
        const help = subjects.querySelector('[data-khmer-subject-help]');
        if (help) help.textContent = locked && help.dataset.lockedText
            ? help.dataset.lockedText
            : help.dataset.editableText;
    }

    function teacherMatch(row) {
        if (teacherIndex.has(row)) return teacherIndex.get(row);
        const programs = new Set(JSON.parse(row.dataset.programs));
        const sessions = new Map();
        for (const entry of JSON.parse(row.dataset.assignments)) {
            programs.add(entry.program);
            for (const key of [entry.session, entry.slot || entry.filter]) {
                if (!key) continue;
                if (!sessions.has(key)) sessions.set(key, new Set());
                sessions.get(key).add(entry.program);
            }
        }
        const match = { name: row.dataset.name.toLocaleLowerCase(), programs, sessions };
        teacherIndex.set(row, match);
        return match;
    }

    function applyFilters() {
        const [searchField, programField, field] = filters.map(selector => content.querySelector(selector));
        const search = searchField.value;
        const program = programField.value;
        const session = filterTimetableEveningOptions(field, program);
        const query = search.trim().toLocaleLowerCase();
        const slot = session.toLowerCase().replace(' ', '_');
        let visible = 0;
        for (const row of content.querySelectorAll('[data-edit-teacher]')) {
            const match = teacherMatch(row);
            const matchesUnconfiguredProgram = match.sessions.size === 0
                && (program ? match.programs.has(program) : match.programs.size > 0);
            const matchesAssignment = session
                ? [session, slot].some(key => program ? match.sessions.get(key)?.has(program) : match.sessions.has(key))
                    || matchesUnconfiguredProgram
                : !program || match.programs.has(program);
            const hide = !matchesAssignment || !match.name.includes(query);
            if (row.hidden !== hide) row.hidden = hide;
            if (!hide) visible++;
        }
        const count = content.querySelector('[data-available-teacher-count]');
        if (count) count.textContent = visible;
        let scheduled = 0;
        for (const row of content.querySelectorAll('[data-scheduled-match]')) {
            row.hidden = !row.dataset.name.toLocaleLowerCase().includes(query);
            if (!row.hidden) scheduled++;
        }
        const summary = content.querySelector('[data-scheduled-match-count]');
        if (summary) {
            summary.hidden = !scheduled;
            summary.querySelector('strong').textContent = visible + scheduled;
        }
        content.querySelector('[data-edit-teacher-empty]').hidden = visible + scheduled > 0;
    }

    async function loadTeachers(saved, { assignmentSaved = false, addWeekend = false, picker = null } = {}) {
        pendingLoad?.abort();
        const request = new AbortController();
        pendingLoad = request;
        if (subjectChoice && (!modal.open || !subjectChoice.value)) {
            content.replaceChildren();
            status.textContent = '';
            return;
        }
        const values = swapTarget ? ['', '', classSession] : filters.map(selector => content.querySelector(selector)?.value ?? '');
        const url = new URL(modal.dataset.url, window.location.href);
        url.searchParams.set('academic_year', academicYear);
        if (classDays) url.searchParams.set('class_days', classDays);
        if (addWeekend) url.searchParams.set('add_weekend', '1');
        if (subjectChoice && !swapTarget?.whole) url.searchParams.set('subject', subjectChoice.value);
        if (lesson) url.searchParams.set('lesson', lesson);
        if (classSession) url.searchParams.set('class_session', classSession);
        if (classId) url.searchParams.set('class_id', classId);
        if (swapTarget) {
            url.searchParams.set('swap_teacher', swapTarget.teacher);
            if (swapTarget.whole) {
                url.searchParams.set('whole_class', '1');
                if (swapTarget.period) url.searchParams.set('period_id', swapTarget.period);
            } else url.searchParams.set('swap_subject', swapTarget.subject);
        }
        const prepared = picker?.isConnected && Date.now() - Number(picker.dataset.loadedAt) < 60000;
        if (!saved && !assignmentSaved) content.replaceChildren();
        status.textContent = prepared ? '' : modal.dataset.loading;
        let timedOut = false;
        const timer = window.setTimeout(() => {
            timedOut = true;
            request.abort();
        }, 15000);
        try {
            let html;
            if (!prepared) {
                const response = await fetch(url, { signal: request.signal });
                if (!response.ok || response.redirected) throw new Error();
                html = await response.text();
            }
            if (request.signal.aborted) return;
            if (saved) {
                const fragment = document.createElement('template');
                fragment.innerHTML = html;
                const selector = `[data-edit-teacher="${CSS.escape(saved.teacher)}"]`;
                const updated = fragment.content.querySelector(selector);
                // Adding a weekend teacher switches from the setup list to the weekend roster.
                if (updated && content.querySelector('[data-add-weekend="0"]')) {
                    content.innerHTML = html;
                    content.querySelector(filters[0]).value = values[0];
                }
                const current = content.querySelector(selector);
                if (current && updated) {
                    const editor = updated.querySelector(`[data-teacher-editor="${CSS.escape(saved.editor)}"]`);
                    if (editor) editor.open = true;
                    current.replaceWith(updated);
                    applyFilters();
                    const search = content.querySelector(filters[0]).value.trim().toLocaleLowerCase();
                    if (updated.hidden && updated.dataset.name.toLocaleLowerCase().includes(search)) {
                        content.querySelector(filters[1]).value = '';
                        content.querySelector(filters[2]).value = '';
                        applyFilters();
                    }
                    if (saved.restoreFocus && !updated.hidden) {
                        (editor?.querySelector('summary') ?? updated.querySelector('a'))?.focus({ preventScroll: true });
                    }
                } else if (current) {
                    current.remove();
                    applyFilters();
                }
                status.textContent = modal.dataset.saved;

                const schedule = document.getElementById('timetable-schedule');
                const timetableUrl = new URL(window.location.href);
                const program = timetableUrl.searchParams.get('program');
                if (classDays === 'weekday' && program && timetableUrl.searchParams.get('teacher') === saved.teacher
                    && updated && !JSON.parse(updated.dataset.programs).includes(program)) {
                    timetableUrl.searchParams.delete('teacher');
                }
                schedule?.dispatchEvent(new CustomEvent('class-records-refresh', { detail: { url: timetableUrl } }));
                return;
            }
            const scroll = content.parentElement.scrollTop;
            if (prepared) content.replaceChildren(picker.content.cloneNode(true));
            else content.innerHTML = html;
            filters.forEach((selector, index) => {
                const field = content.querySelector(selector);
                field.value = values[index];
                if (field.selectedIndex === -1) field.value = '';
            });
            applyFilters();
            if (assignmentSaved) content.parentElement.scrollTop = scroll;
            status.textContent = assignmentSaved ? modal.dataset.lessonAssigned : chooseLesson ? modal.dataset.chooseLesson : '';
        } catch {
            if (pendingLoad === request && (timedOut || !request.signal.aborted)) {
                const message = assignmentSaved ? modal.dataset.lessonAssigned : saved ? modal.dataset.saved : '';
                status.textContent = [message, modal.dataset.error].filter(Boolean).join(' ');
                const retry = document.createElement('button');
                retry.type = 'button';
                retry.className = 'btn btn-sm btn-outline-primary ms-2';
                retry.textContent = 'Retry';
                retry.addEventListener('click', () => loadTeachers(saved, {assignmentSaved, addWeekend}), {once: true});
                status.append(retry);
            }
        } finally {
            window.clearTimeout(timer);
            if (pendingLoad === request) pendingLoad = null;
        }
    }

    if (subjectChoice) {
        modal.addEventListener('subject-teachers-refresh', event => {
            academicYear = event.detail.year;
            lesson = event.detail.lesson;
            chooseLesson = event.detail.chooseLesson;
            classSession = event.detail.classSession;
            classId = event.detail.classId;
            classDays = event.detail.classDays;
            swapTarget = event.detail.swapTarget;
            loadTeachers(null, { picker: event.detail.picker });
        });
        modal.addEventListener('close', () => {
            pendingLoad?.abort();
            content.replaceChildren();
            status.textContent = '';
        });
    } else {
        const opener = document.querySelector('[data-edit-subject-teachers]');
        const records = opener?.closest('#class-records-dialog');
        const closeButton = modal.querySelector('.teacher-sessions-close');
        function closePanel() {
            if (!modal.classList.contains('teacher-panel')) return;
            pendingLoad?.abort();
            modal.classList.remove('teacher-panel', 'show', 'below-schedule');
            modal.setAttribute('aria-hidden', 'true');
            modal.removeAttribute('role');
            closeButton.setAttribute('data-bs-dismiss', 'modal');
            opener.setAttribute('aria-expanded', 'false');
            workspace.append(modal);
            modal.dispatchEvent(new Event('teacher-panel-closed'));
            if (records.open && opener.closest('dialog').open) {
                opener.focus({preventScroll: true});
            }
        }
        // Keep all three panels inside the same native dialog and focus scope.
        opener?.addEventListener('click', () => {
            // Bootstrap leaves display: none inline after the standalone modal closes.
            modal.style.removeProperty('display');
            if (modal.classList.contains('teacher-panel')) return modal.focus();
            academicYear = opener.dataset.year;
            classDays = opener.dataset.classDays;
            records.append(modal);
            closeButton.removeAttribute('data-bs-dismiss');
            opener.setAttribute('aria-expanded', 'true');
            modal.removeAttribute('aria-hidden');
            modal.setAttribute('role', 'dialog');
            modal.classList.add('teacher-panel', 'show');
            modal.dispatchEvent(new Event('teacher-panel-opened'));
            content.replaceChildren();
            loadTeachers();
            modal.focus({preventScroll: true});
        });
        records?.addEventListener('close', closePanel);
        closeButton.addEventListener('click', closePanel);
        modal.addEventListener('keydown', event => {
            if (event.key === 'Escape' && modal.classList.contains('teacher-panel')) {
                event.preventDefault();
                event.stopPropagation();
                closePanel();
            }
        });
        modal.addEventListener('show.bs.modal', event => {
            document.body.append(modal);
            academicYear = event.relatedTarget.dataset.year;
            content.replaceChildren();
            loadTeachers();
        });
        modal.addEventListener('hidden.bs.modal', () => {
            workspace.append(modal);
        });
    }
    if (!subjectChoice) {
        content.addEventListener('click', event => {
            const card = event.target.closest('[data-edit-teacher]');
            if (!card || event.target.closest('a, button, form, details')) return;
            const section = card.querySelector('details[open]') || card.querySelector('.teacher-session-hours') || card.querySelector('details');
            if (section) section.open = !section.open;
        });
        content.addEventListener('toggle', event => {
            const section = event.target;
            const card = section.closest('[data-edit-teacher]');
            if (!card || !section.matches('details[open]')) return;
            for (const other of content.querySelectorAll('[data-edit-teacher] details[open]')) {
                if (other !== section) other.open = false;
            }
            const body = modal.querySelector('.modal-body');
            body.scrollTop += card.getBoundingClientRect().top - body.getBoundingClientRect().top - 4;
        }, true);
    }
    content.addEventListener('click', event => {
        const add = event.target.closest('[data-add-weekend]');
        if (add && !saving) {
            loadTeachers(null, {addWeekend: add.dataset.addWeekend === '1'});
            return;
        }
        const button = event.target.closest('[data-teacher-days]');
        if (!button || saving || button.dataset.teacherDays === classDays) return;
        classDays = button.dataset.teacherDays;
        content.querySelector(filters[1]).value = '';
        content.querySelector(filters[2]).value = '';
        loadTeachers();
    });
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
        const allSubjects = field.form?.querySelector('[data-all-subjects]');
        if (allSubjects && ['slot', 'program'].includes(field.name)) {
            const program = field.name === 'program' ? field.value : '';
            const catalog = JSON.parse(content.querySelector('[data-program-subjects]').dataset.programSubjects);
            allSubjects.hidden = !program || program === 'Khmer';
            allSubjects.querySelector('span').textContent = allSubjects.hidden ? '' : (catalog[program] ?? []).join(', ');
            updateKhmerSessionSubjects(field.form);
        }
        const subjectForm = field.closest('[data-save-teacher-program], [data-add-teacher-session]');
        if (subjectForm) syncDistinctSubjectChoices(subjectForm);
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
        if (['slot', 'program'].includes(field.name)) updateKhmerSessionSubjects(form);
        save.disabled = !program.value;
    });

    content.addEventListener('submit', async event => {
        const form = event.target;
        const classChange = form.matches('[data-change-class-teacher]');
        const assigning = classChange || form.matches('[data-assign-lesson-teacher]');
        if (!assigning && !form.matches('[data-add-teacher-session], [data-save-teacher-program]')) return;
        event.preventDefault();
        if (saving) return;

        const error = form.querySelector('[data-session-error]');
        const save = event.submitter ?? form.querySelector('[type="submit"]');
        const body = new FormData(form, save);
        const requestedLesson = lesson;
        if (assigning) body.set('academic_year', academicYear);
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
                if (classChange) {
                    content.replaceChildren();
                    modal.dispatchEvent(new CustomEvent('lesson-teacher-assigned', { detail: { classChange: true } }));
                    return;
                }
                if (assigning) {
                    form.remove();
                    const sameLesson = modal.open && lesson === requestedLesson;
                    modal.dispatchEvent(new CustomEvent('lesson-teacher-assigned', {
                        detail: { lesson: sameLesson ? requestedLesson : '' },
                    }));
                    if (sameLesson) {
                        await loadTeachers(null, { assignmentSaved: true });
                    }
                    return;
                }
                if (modal.classList.contains('teacher-panel')) {
                    document.querySelector('[data-edit-subject-teachers]').dispatchEvent(new Event('teacher-editor-saved'));
                }
                const row = form.closest('[data-edit-teacher]');
                const editor = form.closest('[data-teacher-editor]').dataset.teacherEditor;
                const restoreFocus = form.contains(document.activeElement) || document.activeElement === document.body;
                if (row.isConnected) {
                    await loadTeachers({
                        teacher: row.dataset.editTeacher,
                        editor: editor === 'add' ? body.get('slot') : editor,
                        restoreFocus,
                    });
                }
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
