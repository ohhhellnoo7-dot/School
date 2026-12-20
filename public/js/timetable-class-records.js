(() => {
    const dialog = document.getElementById('class-records-dialog');
    if (!dialog) return;
    const workspace = dialog.closest('.timetable-workspace');
    const content = dialog.querySelector('[data-record-content]');
    const status = dialog.querySelector('[data-record-status]');
    const header = dialog.querySelector(':scope > header');
    const actions = dialog.querySelector('.timetable-calendar-actions');
    const resetButton = () => actions.querySelector('[data-open-class-reset]');
    const classReset = workspace.querySelector('#timetable-class-reset');
    const bulkReset = workspace.querySelector('#timetable-reset-modal');
    const resetForm = classReset.querySelector('form');
    let pending;
    let saving = false;
    let academicYear;
    const teacherPicker = workspace.querySelector('#class-draft-teacher-picker');
    const subjectTeachers = dialog.querySelector('#class-subject-teachers');
    const editTeachers = subjectTeachers.querySelector('[data-edit-subject-teachers]');
    editTeachers.addEventListener('teacher-editor-saved', () => {
        content.querySelector('[data-weekend-picker]')?.remove();
        refreshSubjectTeachers(true);
    });
    const subjectChoice = subjectTeachers.querySelector('[data-subject-teacher-choice]');
    const subjectTeachersButton = header.querySelector('[data-open-subject-teachers]');
    const undoButton = header.querySelector('[data-undo-class-step]');
    let undoTimer;
    let undoDeadline = 0;
    function hideUndo() {
        clearTimeout(undoTimer);
        undoDeadline = 0;
        const restore = actions.querySelector('[data-restore-follow]');
        restore.hidden = true;
        restore.elements.step.value = '';
        undoButton.hidden = undoButton.disabled = true;
    }
    function checkUndoDeadline() {
        if (undoDeadline && Date.now() >= undoDeadline) hideUndo();
    }
    function showUndo(filters, receivedAt) {
        const restore = actions.querySelector('[data-restore-follow]');
        const step = filters.dataset.canRestoreFollow;
        const remaining = Number(filters.dataset.undoRemaining) - (Date.now() - receivedAt);
        if (!step || !(remaining > 0)) return;
        undoDeadline = Date.now() + remaining;
        restore.elements.step.value = step;
        restore.elements.namedItem('class').value = filters.elements.namedItem('class').value;
        restore.elements.academic_year.value = filters.elements.academic_year.value;
        restore.querySelector('[data-undo-deadline-label]').textContent = filters.dataset.undoDeadline;
        restore.hidden = undoButton.hidden = undoButton.disabled = false;
        undoTimer = setTimeout(hideUndo, remaining);
    }
    actions.addEventListener('toggle', checkUndoDeadline);
    document.addEventListener('visibilitychange', checkUndoDeadline);
    window.addEventListener('pageshow', checkUndoDeadline);
    let selectedSubject = '';
    let selectedLesson = '';
    let swapTarget = null;
    let subjectClass;
    let followClassChosen;
    const settings = workspace.querySelector('#schedule-settings-dialog');
    const settingsContent = settings.querySelector('[data-schedule-settings-content]');
    const settingsStatus = settings.querySelector('[data-schedule-settings-status]');
    const saveHours = settings.querySelector('[data-save-schedule-edits]');
    const pendingHours = settings.querySelector('[data-pending-schedule-edits]');
    const restoreHours = settings.querySelector('[data-restore-confirm] button');
    let transfers = [];
    let lastSavedGroup;
    let settingsRequest;
    const moveDialog = enableDragging(dialog, header);
    enableDragging(teacherPicker, teacherPicker.querySelector(':scope > header'));
    enableDragging(subjectTeachers, subjectTeachers.querySelector(':scope > header'));
    const teacherEditor = document.getElementById('edit-teacher-sessions');
    if (teacherEditor) {
        enableDragging(teacherEditor.querySelector('.modal-content'), teacherEditor.querySelector('.modal-header'), teacherEditor);
        function fitEditor() {
            if (!teacherEditor.classList.contains('teacher-panel')) return;
            const box = dialog.getBoundingClientRect();
            const height = document.documentElement.clientHeight - box.bottom - 12;
            const fits = dialog.open && subjectTeachers.open && window.matchMedia('(min-width: 1000px)').matches;
            teacherEditor.classList.toggle('below-schedule', fits);
            if (fits) {
                teacherEditor.style.setProperty('--schedule-left', box.left + 'px');
                teacherEditor.style.setProperty('--schedule-width', box.width + 'px');
                teacherEditor.style.setProperty('--editor-height', Math.max(0, height) + 'px');
            }
        }
        teacherEditor.addEventListener('teacher-panel-opened', () => {
            // Discard drag offsets from the two-panel layout before measuring.
            dialog.dispatchEvent(new Event('reset-panel-position'));
            subjectTeachers.dispatchEvent(new Event('reset-panel-position'));
            fitEditor();
        });
        new ResizeObserver(fitEditor).observe(dialog);
        subjectTeachers.addEventListener('close', fitEditor);
        window.addEventListener('resize', fitEditor);
    }

    function refreshSubjectTeachers(refreshTeachers) {
        const matchingLessons = new Set([...content.querySelectorAll('[data-open-unassigned-subject]')]
            .filter(button => button.dataset.recordLessonSubject === selectedSubject)
            .map(button => button.dataset.openUnassignedSubject));
        const lesson = subjectTeachers.open && !swapTarget
            ? selectedLesson || (matchingLessons.size === 1 ? matchingLessons.values().next().value : '')
            : '';
        for (const card of content.querySelectorAll('[data-record-lesson-id]')) {
            const matchesLesson = swapTarget?.lessonIds
                ? swapTarget.lessonIds.has(card.dataset.recordLessonId)
                : swapTarget
                ? card.dataset.assignmentTeacher === swapTarget.teacher && (swapTarget.whole || card.dataset.assignmentSubject === swapTarget.subject)
                : card.dataset.recordLessonId === lesson;
            card.classList.toggle('timetable-slot-match', matchesLesson);
            card.classList.toggle('timetable-slot-pending', matchesLesson && Boolean(card.querySelector('[data-open-unassigned-subject]')));
        }
        if (subjectTeachers.open && refreshTeachers) {
            subjectTeachers.dispatchEvent(new CustomEvent('subject-teachers-refresh', {
                detail: {
                    year: academicYear,
                    classId: content.querySelector('.class-record-filters')?.elements.namedItem('class')?.value,
                    lesson,
                    swapTarget,
                    picker: swapTarget?.whole && swapTarget.teacher === '0'
                        ? content.querySelector('[data-weekend-picker]') : null,
                    classDays: content.querySelector('.class-record-filters')?.dataset.classDays,
                    chooseLesson: !swapTarget && !lesson && matchingLessons.size > 1,
                    classSession: content.querySelector('.class-record-filters')?.dataset.classSession,
                },
            }));
        }
    }

    function syncSubjectChoice(refreshTeachers = true) {
        editTeachers.dataset.year = academicYear;
        editTeachers.dataset.classDays = content.querySelector('.class-record-filters')?.dataset.classDays || 'weekday';
        const subjects = JSON.parse(content.querySelector('[data-record-teacher-subjects]')?.dataset.recordTeacherSubjects ?? '[]');
        subjectChoice.replaceChildren(new Option(subjectChoice.dataset.placeholder, ''),
            ...subjects.map(subject => new Option(subject, subject)));
        if (selectedSubject && !subjects.includes(selectedSubject)) subjectChoice.add(new Option(selectedSubject, selectedSubject));
        subjectChoice.disabled = Boolean(swapTarget?.whole);
        subjectChoice.value = selectedSubject;
        refreshSubjectTeachers(refreshTeachers);
    }

    function selectTeacherSubject(subject, lesson = '') {
        if (swapTarget) {
            swapTarget = null;
            selectedSubject = '';
        }
        if (selectedSubject === subject && selectedLesson === lesson) return;
        selectedSubject = subject;
        selectedLesson = lesson;
        syncSubjectChoice();
    }

    function openSubjectTeachers() {
        subjectTeachers.show();
        subjectTeachersButton.setAttribute('aria-expanded', 'true');
        moveDialog();
        syncSubjectChoice();
        subjectChoice.focus({ preventScroll: true });
    }

    subjectTeachersButton.addEventListener('click', () => {
        if (subjectTeachers.open) subjectTeachers.close();
        else openSubjectTeachers();
    });
    subjectChoice.addEventListener('change', () => selectTeacherSubject(subjectChoice.value));
    subjectTeachers.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        event.stopPropagation();
        subjectTeachers.close();
    });
    subjectTeachers.addEventListener('close', () => {
        if (swapTarget?.whole) selectedSubject = '';
        swapTarget = null;
        selectedLesson = '';
        refreshSubjectTeachers(false);
        subjectTeachersButton.setAttribute('aria-expanded', 'false');
        if (dialog.open && dialog.contains(document.activeElement) && subjectTeachers.contains(document.activeElement)) {
            subjectTeachersButton.focus({ preventScroll: true });
        }
    });
    subjectTeachers.addEventListener('lesson-teacher-assigned', event => {
        if (event.detail.classChange) {
            if (swapTarget?.whole) {
                selectedSubject = '';
                subjectTeachers.close();
            }
            selectedLesson = '';
            swapTarget = null;
        }
        if (event.detail.lesson) selectedLesson = event.detail.lesson;
        const filters = content.querySelector('.class-record-filters');
        if (!filters || !dialog.open) return;
        const params = new URLSearchParams(new FormData(filters));
        refreshTimetable(params);
        load(params, null, { assignmentSaved: !event.detail.classChange });
    });

    const settingsFilters = settings.querySelector('[data-settings-filters]');
    const settingsProgram = settingsFilters.elements.namedItem('program');
    const settingsWeek = settingsFilters.elements.namedItem('class_days');
    header.querySelector('[data-open-schedule-settings]').addEventListener('click', () => {
        const filters = content.querySelector('.class-record-filters');
        settingsProgram.value = filters?.dataset.classProgram || filters?.elements.program.value || 'Khmer';
        if (!settingsProgram.value) settingsProgram.selectedIndex = 0;
        settingsWeek.value = filters?.dataset.classDays || 'weekday';
        actions.open = false;
        settings.showModal();
        loadSettings();
    });
    settingsFilters.addEventListener('change', loadSettings);

    async function loadSettings() {
        settingsRequest?.abort();
        const request = new AbortController();
        settingsRequest = request;
        const url = new URL(settings.dataset.url, window.location.href);
        url.searchParams.set('academic_year', academicYear);
        url.searchParams.set('program', settingsProgram.value);
        url.searchParams.set('class_days', settingsWeek.value);
        const editable = settingsProgram.value === 'Khmer' && settingsWeek.value === 'weekday';
        restoreHours.form.hidden = saveHours.hidden = !editable;
        settingsContent.replaceChildren();
        settingsStatus.textContent = settings.dataset.loading;
        restoreHours.disabled = true;

        try {
            const response = await fetch(url, { signal: request.signal });
            if (!response.ok || response.redirected) throw new Error('Subject hours unavailable');
            const html = await response.text();
            if (request.signal.aborted) return;
            settingsContent.innerHTML = html;
            settingsContent.querySelectorAll('[data-stage-transfer]').forEach(previewHours);
            updatePendingHours();
            settingsStatus.textContent = '';
        } catch (error) {
            if (!request.signal.aborted) settingsStatus.textContent = settings.dataset.error;
        }
    }
    function updatePendingHours() {
        saveHours.querySelector('button').disabled = !transfers.length;
        restoreHours.disabled = Boolean(transfers.length);
        pendingHours.textContent = transfers.length ? pendingHours.dataset.pending : '';
    }

    function previewHours(form) {
        const changes = transfers.filter(transfer => transfer.group === form.dataset.stageTransfer);
        if (!changes.length) return;
        const allocations = new Map(Object.entries(JSON.parse(form.dataset.allocations)));
        for (const { donor, name } of changes) {
            allocations.set(donor, allocations.get(donor) - 1);
            allocations.set(name, (allocations.get(name) ?? 0) + 1);
        }
        const donor = form.elements.donor;
        donor.length = 1;
        const rows = form.closest('section').querySelector('[data-allocation-rows]');
        const byHours = new Map();
        for (const [name, hours] of [...allocations].sort(([a], [b]) => a.localeCompare(b))) {
            if (!hours) continue;
            donor.add(new Option(`${name} (${hours})`, name));
            if (!byHours.has(hours)) byHours.set(hours, []);
            byHours.get(hours).push(name);
        }
        donor.dispatchEvent(new Event('change', { bubbles: true }));
        for (const button of form.querySelectorAll('button[name="name"]')) {
            const assigned = [...allocations].some(([name, hours]) => hours > 0 && name.toLowerCase() === button.value.toLowerCase());
            button.classList.toggle('btn-outline-danger', assigned);
            button.classList.toggle('btn-outline-primary', !assigned);
            button.classList.toggle('schedule-subject-available', !assigned);
            button.setAttribute('aria-label', assigned ? button.dataset.assigned : button.dataset.available);
        }
        rows.replaceChildren();
        for (const [hours, names] of [...byHours].sort(([a], [b]) => a - b)) {
            const row = document.createElement('div');
            row.className = 'schedule-subject-hour-row';
            const heading = document.createElement('strong');
            heading.textContent = rows.dataset.hourLabel.replace(':hours', String(hours));
            const list = document.createElement('ul');
            for (const name of names) {
                const item = document.createElement('li');
                item.textContent = name;
                list.append(item);
            }
            row.append(heading, list);
            rows.append(row);
        }
    }

    settings.addEventListener('close', () => {
        settingsRequest?.abort();
        transfers = [];
        updatePendingHours();
    });
    settings.querySelector('[data-cancel-schedule-edits]').addEventListener('click', () => settings.close());
    saveHours.addEventListener('submit', async event => {
        event.preventDefault();
        if (!transfers.length || settings.getAttribute('aria-busy') === 'true') return;
        const changes = transfers.slice();
        settings.setAttribute('aria-busy', 'true');
        settingsFilters.disabled = true;
        try {
            const response = await fetch(saveHours.action, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': saveHours.elements._token.value },
                body: JSON.stringify({ academic_year: academicYear, transfers: changes }),
            });
            if (response.status === 422) {
                const { message } = await response.json();
                pendingHours.textContent = message;
                return;
            }
            if (!response.ok || response.redirected) throw new Error();
            lastSavedGroup = changes.at(-1).group;
            settings.close();
            await load(new URLSearchParams(new FormData(content.querySelector('.class-record-filters'))));
        } catch {
            pendingHours.textContent = saveHours.dataset.error;
        } finally {
            settings.removeAttribute('aria-busy');
            settingsFilters.disabled = false;
        }
    });
    settingsContent.addEventListener('change', event => {
        const donor = event.target;
        if (!donor.matches('[data-schedule-subject-form] select[name="donor"]')) return;
        for (const button of donor.form.querySelectorAll('button[name="name"]')) {
            button.disabled = !donor.value || button.value.toLowerCase() === donor.value.toLowerCase();
        }
    });
    settings.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-schedule-subject-form]')) return;
        event.preventDefault();
        const submit = event.submitter;
        if (!submit || submit.disabled || settings.getAttribute('aria-busy') === 'true') return;
        if (form.dataset.stageTransfer) {
            if (transfers.length >= 100) return;
            selectTeacherSubject(submit.value);
            transfers.push({ group: form.dataset.stageTransfer, donor: form.elements.donor.value, name: submit.value });
            previewHours(form);
            updatePendingHours();
            return;
        }
        if (form.dataset.restoreConfirm && !window.confirm(form.dataset.restoreConfirm)) return;
        const body = new FormData(form, submit);
        const error = form.querySelector('[data-subject-error]') ?? settingsStatus;
        if (form.dataset.restoreConfirm) {
            body.set('confirm', '1');
            body.set('academic_year', academicYear);
            settingsRequest?.abort();
        }
        settings.setAttribute('aria-busy', 'true');
        settingsFilters.disabled = true;
        error.textContent = '';

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body,
            });
            if (response.status === 422) {
                const { errors } = await response.json();
                const field = Object.keys(errors ?? {})[0];
                error.textContent = errors?.[field]?.[0] ?? form.dataset.error;
                if (field === 'donor') form.elements.donor?.focus();
                else if (submit.name === 'name') submit.focus();
                else form.elements.name?.focus();
                return;
            }
            if (!response.ok || response.redirected) throw new Error();
            const html = await response.text();
            if (!settings.contains(form)) return;
            settingsContent.innerHTML = html;
            settingsContent.querySelectorAll('[data-stage-transfer]').forEach(previewHours);
            if (form.dataset.success) settingsStatus.textContent = form.dataset.success;
            if (form.dataset.restoreConfirm) {
                lastSavedGroup = undefined;
                const filters = content.querySelector('.class-record-filters');
                if (filters && dialog.open) {
                    const params = new URLSearchParams(new FormData(filters));
                    refreshTimetable(params);
                    await load(params);
                }
            }
            if (settings.open) document.getElementById(form.dataset.focusHeading ?? 'schedule-settings-subjects').focus();
        } catch {
            error.textContent = form.dataset.error;
        } finally {
            settings.removeAttribute('aria-busy');
            settingsFilters.disabled = false;
        }
    });

    function enableDragging(panel, titleBar, modal = null) {
        let drag;
        let frame;
        function paintDrag() {
            frame = null;
            if (!drag) return;
            move(drag.nextX - drag.x, drag.nextY - drag.y);
            drag.x = drag.nextX;
            drag.y = drag.nextY;
        }
        let offsetX = 0;
        let offsetY = 0;

        function move(deltaX = 0, deltaY = 0) {
            const bounds = panel.getBoundingClientRect();
            const viewport = document.documentElement;
            offsetX += Math.max(-bounds.left, Math.min(deltaX, viewport.clientWidth - bounds.right));
            offsetY += Math.max(-bounds.top, Math.min(deltaY, viewport.clientHeight - bounds.bottom));
            if (panel === dialog) {
                panel.style.inset = `${offsetY}px ${-offsetX}px ${-offsetY}px ${offsetX}px`;
            } else {
                panel.style.translate = `${offsetX}px ${offsetY}px`;
            }
        }

        titleBar.addEventListener('pointerdown', event => {
            if (!event.isPrimary || event.button !== 0 || event.target.closest('button, a, details')) return;
            drag = { id: event.pointerId, x: event.clientX, y: event.clientY };
            titleBar.setPointerCapture(drag.id);
            titleBar.classList.add('is-dragging');
            event.preventDefault();
        });
        titleBar.addEventListener('pointermove', event => {
            if (drag?.id !== event.pointerId) return;
            drag.nextX = event.clientX;
            drag.nextY = event.clientY;
            if (!frame) frame = requestAnimationFrame(paintDrag);
        });
        titleBar.addEventListener('lostpointercapture', () => {
            if (frame) {
                cancelAnimationFrame(frame);
                paintDrag();
            }
            drag = null;
            titleBar.classList.remove('is-dragging');
        });
        window.addEventListener('resize', () => {
            if (panel.open || modal?.classList.contains('show')) requestAnimationFrame(() => move());
        });
        function resetPosition() {
            if (drag && titleBar.hasPointerCapture(drag.id)) titleBar.releasePointerCapture(drag.id);
            cancelAnimationFrame(frame);
            frame = null;
            drag = null;
            offsetX = 0;
            offsetY = 0;
            panel.style.translate = '';
            panel.style.inset = '';
        }
        (modal || panel).addEventListener(modal ? 'hidden.bs.modal' : 'close', resetPosition);
        panel.addEventListener('reset-panel-position', resetPosition);
        modal?.addEventListener('teacher-panel-closed', resetPosition);

        return move;
    }

    async function load(params, changedField, { assignmentSaved = false } = {}) {
        pending?.abort();
        resetButton().disabled = true;
        actions.querySelector('[data-restore-selected-class]').hidden = true;
        hideUndo();
        const request = new AbortController();
        pending = request;
        const url = new URL(dialog.dataset.url);
        url.search = params.toString();
        status.textContent = dialog.dataset.loading;
        content.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, { signal: request.signal });
            if (!response.ok || response.redirected) throw new Error('Schedule records unavailable');
            const receivedAt = Date.now();
            const html = await response.text();
            if (request.signal.aborted) return;
            const restoreFocus = document.activeElement === changedField;
            content.innerHTML = html;
            const picker = content.querySelector('[data-weekend-picker]');
            if (picker) picker.dataset.loadedAt = String(receivedAt);
            const filters = content.querySelector('.class-record-filters');
            const classId = filters.elements.namedItem('class').value;
            const followForm = content.querySelector('[data-follow-picker]');
            if (followForm) {
                const group = followForm.elements.group;
                const savedGroup = [...group.options].find(option => option.value === lastSavedGroup);
                const classGroup = [...group.options].find(option =>
                    JSON.parse(option.dataset.sections).some(section => String(section.classId) === classId));
                group.value = (savedGroup ?? classGroup ?? group.options[0]).value;
                populateFollowSections(followForm, classId);
                followForm.closest('[data-follow-hours]').hidden = followClassChosen === classId;
            }
            if (teacherPicker.open && teacherSlot && ![...content.querySelectorAll('[data-teachers-url]')].some(slot =>
                slot.dataset.teachersUrl === teacherSlot.url && slot.dataset.draftSubjectId === String(teacherSlot.subject))) teacherPicker.close();
            const classChanged = subjectClass !== classId;
            if (swapTarget?.teacher === '0' && (classChanged || swapTarget.days !== filters.dataset.classDays ||
                !Array.from(content.querySelectorAll('[data-find-session-teacher]')).some(button => button.dataset.period === swapTarget.period))) {
                swapTarget = null;
                selectedSubject = '';
                selectedLesson = '';
            } else if (swapTarget?.whole && swapTarget.teacher !== '0' && (classChanged || swapTarget.days !== filters.dataset.classDays ||
                !Array.from(content.querySelectorAll('[data-swap-class]')).some(button =>
                    button.dataset.period === swapTarget.period && button.dataset.swapClass === swapTarget.teacher))) {
                const current = content.querySelector('.weekly-teacher[data-swap-class]');
                swapTarget = current ? {teacher: current.dataset.swapClass, whole: true, days: current.dataset.swapDays, period: current.dataset.period} : null;
                selectedSubject = current?.dataset.allLabel || '';
                selectedLesson = '';
            } else if (classChanged || (swapTarget && swapTarget.days !== filters.dataset.classDays)) {
                swapTarget = null;
                if (!subjectTeachers.open) selectedSubject = '';
                selectedLesson = '';
            }
            subjectClass = classId;
            syncSubjectChoice(!assignmentSaved || classChanged);
            const batch = filters.dataset.restoreBatch;
            const restore = actions.querySelector('[data-restore-selected-class]');
            restore.elements.batch.value = batch ?? '';
            restore.hidden = !batch;
            showUndo(filters, receivedAt);
            resetButton().disabled = Boolean(batch) || !content.querySelector('select[name="class"]')?.value;
            moveDialog();
            if (restoreFocus) content.querySelector('form').elements.namedItem(changedField.name)?.focus();
            status.textContent = '';
        } catch (error) {
            if (!request.signal.aborted) status.textContent = dialog.dataset.error;
        } finally {
            if (pending === request) content.removeAttribute('aria-busy');
        }
    }

    workspace.addEventListener('click', event => {
        if (event.target.closest('[data-open-timetable-reset]')) {
            if (dialog.open) actions.open = false;
            bulkReset.showModal();
            return;
        }
        const opener = event.target.closest('[data-class-records-open]');
        if (!opener) return;
        academicYear = opener.dataset.year;
        selectedSubject = '';
        subjectClass = undefined;
        followClassChosen = undefined;
        content.replaceChildren();
        dialog.showModal();
        load(new URLSearchParams({
            academic_year: academicYear,
            program: opener.dataset.program,
            class: opener.dataset.class,
            classroom: opener.dataset.room,
        }));
    });

    content.addEventListener('change', event => {
        if (event.target.matches('[data-follow-form] [name="recipient"]')) {
            selectTeacherSubject(event.target.value);
            return;
        }
        if (event.target.matches('[data-follow-picker] [name="group"]')) {
            populateFollowSections(event.target.form, subjectClass);
            return;
        }
        if (event.target.matches('[data-follow-picker] [name="section"]')) {
            const section = event.target;
            section.form.querySelector('[type="submit"]').hidden = section.value !== '*';
            if (section.selectedOptions[0].dataset.classId) section.form.requestSubmit();
            return;
        }
        if (event.target.matches('[data-draft-subject]')) {
            saveDraftSubject(event.target);
            return;
        }
        if (!event.target.matches('.class-record-filters select')) return;
        if (event.target.name === 'class') followClassChosen = event.target.value;
        const params = new URLSearchParams(new FormData(event.target.form));
        if (event.target.name === 'class_days') {
            // A weekday-only program or room must not hide the weekend choices.
            for (const key of ['program', 'grade', 'stream', 'session', 'classroom']) params.delete(key);
        }
        load(params, event.target);
    });
    function populateFollowSections(form, classId) {
        const section = form.elements.section;
        const sections = JSON.parse(form.elements.group.selectedOptions[0].dataset.sections);
        section.replaceChildren(new Option(section.dataset.placeholder, ''),
            ...sections.map(({ label, classId }) => {
                const option = new Option(label, String(classId));
                option.dataset.classId = classId;
                return option;
            }), new Option(section.dataset.all, '*'));
        if (sections.some(section => String(section.classId) === classId)) section.value = classId;
        form.querySelector('[type="submit"]').hidden = true;
    }

    async function applyFollow(form, button = form.querySelector('[type="submit"]')) {
        if (saving) return;
        const undoing = form.hasAttribute('data-restore-follow');
        const params = new URLSearchParams(new FormData(content.querySelector('.class-record-filters')));
        const body = new FormData(form);
        if (body.has('recipient')) selectTeacherSubject(body.get('recipient'));
        saving = true;
        button.disabled = true;
        undoButton.disabled = true;
        status.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body,
            });
            if (response.status === 422) {
                const result = await response.json();
                status.textContent = Object.values(result.errors ?? {}).flat()[0] ?? form.dataset.error;
                return;
            }
            if (!response.ok || response.redirected) throw new Error();
            refreshTimetable(params);
            actions.open = false;
            await load(params);
            if (!status.textContent) status.textContent = form.dataset.success;
            if (!undoing) {
                (content.querySelector('[data-follow-hours]:not([hidden]) summary')
                    ?? content.querySelector('.class-record-filters [name="class"]'))?.focus();
            }
        } catch {
            status.textContent = form.dataset.error;
        } finally {
            saving = false;
            if (button !== undoButton) button.disabled = false;
            undoButton.disabled = actions.querySelector('[data-restore-follow]').hidden;
        }
    }

    actions.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('[data-restore-follow]')) return;
        event.preventDefault();
        if (!saving && window.confirm(form.dataset.confirm)) applyFollow(form);
    });
    undoButton.addEventListener('click', () => applyFollow(actions.querySelector('[data-restore-follow]'), undoButton));
    async function saveDraftSubject(select) {
        const slot = select.closest('[data-draft-slot]').dataset.draftSlot;
        const subject = select.value || null;
        const selector = `[data-draft-slot="${CSS.escape(slot)}"]`;
        const saved = await saveDraftChange(select.closest('[data-draft-url]').dataset.draftUrl,
            { slot, subject_id: subject }, select, `${selector} summary`);
        select.selectedIndex = Math.max(0, [...select.options].findIndex(option => option.defaultSelected));
        const updatedSlot = content.querySelector(selector);
        if (saved && dialog.open && updatedSlot) {
            selectTeacherSubject(updatedSlot.dataset.teacherSubject);
            if (subject) openTeacherPicker(updatedSlot);
        }
    }

    async function saveDraftChange(url, payload, control, focusSelector, feedback = status) {
        if (saving) return;
        const filters = content.querySelector('.class-record-filters');
        saving = true;
        control.disabled = true;
        feedback.textContent = '';
        try {
            const response = await fetch(url, {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify(payload),
            });
            if (!response.ok) {
                const result = await response.json();
                feedback.textContent = Object.values(result.errors ?? {}).flat()[0] ?? status.dataset.actionError;
                return;
            }
            if (filters.isConnected) {
                const params = new URLSearchParams(new FormData(filters));
                refreshTimetable(params);
                if (dialog.open) {
                    await load(params);
                    if (focusSelector) content.querySelector(focusSelector)?.focus({ preventScroll: true });
                }
            }
            return true;
        } catch {
            feedback.textContent = status.dataset.actionError;
        } finally {
            saving = false;
            control.disabled = false;
        }
    }
    const teacherList = teacherPicker.querySelector('[data-draft-teachers]');
    const teacherStatus = teacherPicker.querySelector('[data-draft-teacher-status]');
    const teacherHeading = teacherPicker.querySelector('[data-teacher-slot-heading]');
    const teacherSearch = teacherPicker.querySelector('[data-draft-teacher-search]');
    const teacherProgram = teacherPicker.querySelector('[data-draft-teacher-program]');
    const teacherSession = teacherPicker.querySelector('[data-draft-teacher-session]');
    const clearTeacher = teacherPicker.querySelector('[data-clear-draft-teacher]');
    let candidateRequest;
    let teacherSlot;

    async function openTeacherPicker(slot) {
        candidateRequest?.abort();
        const request = new AbortController();
        candidateRequest = request;
        teacherSlot = { key: slot.dataset.draftSlot, url: slot.dataset.teachersUrl, subject: slot.dataset.draftSubjectId };
        teacherList.replaceChildren();
        teacherHeading.textContent = '';
        teacherSearch.value = '';
        clearTeacher.hidden = true;
        teacherStatus.textContent = teacherPicker.dataset.loading;
        teacherSession.value = '';
        if (!teacherPicker.open) teacherPicker.show();
        try {
            const response = await fetch(slot.dataset.teachersUrl, { headers: { Accept: 'application/json' }, signal: request.signal });
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (request.signal.aborted) return;
            teacherSlot = { key: slot.dataset.draftSlot, url: slot.dataset.teachersUrl, subject: result.subject_id };
            teacherHeading.textContent = `${result.subject} · ${result.day} ${result.from}–${result.to}`;
            clearTeacher.hidden = !result.current;
            teacherProgram.value = result.program ?? '';
            if (teacherProgram.selectedIndex < 0) teacherProgram.value = '';
            for (const teacher of result.teachers) {
                const item = document.createElement('li');
                item.className = 'list-group-item d-flex align-items-center gap-2 py-3';
                item.dataset.teacherName = teacher.name.toLocaleLowerCase();
                item.dataset.teacherId = teacher.id;
                item.dataset.subjects = JSON.stringify(teacher.subjects);
                item.dataset.sessions = JSON.stringify(teacher.sessions);
                if (teacher.photo) {
                    const photo = document.createElement('img');
                    photo.src = teacher.photo;
                    photo.alt = '';
                    photo.className = 'class-draft-teacher-photo';
                    item.append(photo);
                }
                const name = document.createElement('div');
                name.className = 'flex-grow-1';
                const label = document.createElement('strong');
                label.textContent = teacher.name;
                const program = document.createElement('div');
                program.className = 'small text-secondary';
                program.textContent = teacher.program ?? '';
                const subjects = document.createElement('div');
                subjects.className = 'small';
                subjects.dataset.teacherSubjects = '';
                const sessions = document.createElement('div');
                sessions.className = 'small text-secondary';
                sessions.dataset.teacherSessions = '';
                const availability = document.createElement('span');
                availability.className = 'class-draft-availability';
                availability.dataset.availability = teacher.availability;
                availability.textContent = teacherPicker.dataset[teacher.availability];
                name.append(label, program, subjects, sessions, availability);
                const assign = document.createElement('button');
                assign.type = 'button';
                assign.className = 'btn btn-sm btn-outline-primary';
                assign.disabled = teacher.id === result.current || !teacher.assignable;
                assign.textContent = teacher.id === result.current ? teacherPicker.dataset.current : teacherPicker.dataset.select;
                assign.addEventListener('click', () => chooseTeacher(teacher.id, assign));
                item.append(name, assign);
                teacherList.append(item);
            }
            filterTeachers();
        } catch {
            if (!request.signal.aborted) teacherStatus.textContent = status.dataset.actionError;
        }
    }

    function filterTeachers() {
        if (!teacherSlot) return;
        const query = teacherSearch.value.trim().toLocaleLowerCase();
        const program = teacherProgram.value;
        const session = teacherSession.value;
        let matches = false;
        for (const item of teacherList.children) {
            const byProgram = JSON.parse(item.dataset.subjects);
            const subjects = program ? byProgram[program] ?? [] : [...new Set(Object.values(byProgram).flat())];
            const sessions = JSON.parse(item.dataset.sessions).filter(entry => !program || entry.program === program);
            item.querySelector('[data-teacher-subjects]').textContent = subjects.join(', ');
            const sessionList = item.querySelector('[data-teacher-sessions]');
            sessionList.replaceChildren(...sessions.map(entry => sessionBadge(item.dataset.teacherId, entry, !program)));
            item.hidden = !subjects.length || !(!session || sessions.some(entry => entry.session === session))
                || !(item.dataset.teacherName.includes(query) || subjects.some(subject => subject.toLocaleLowerCase().includes(query)));
            matches ||= !item.hidden;
        }
        teacherStatus.textContent = matches ? '' : teacherPicker.dataset.empty;
    }

    function sessionBadge(teacherId, entry, showProgram) {
        const details = document.createElement('details');
        details.className = 'draft-teacher-session';
        const badge = document.createElement('summary');
        badge.className = 'badge text-bg-light me-1';
        badge.textContent = showProgram ? `${entry.session} · ${entry.program}` : entry.session;
        const panel = document.createElement('div');
        panel.className = 'draft-teacher-session-panel';
        details.append(badge, panel);
        details.addEventListener('toggle', async () => {
            if (!details.open || panel.dataset.loaded || !teacherSlot) return;
            panel.dataset.loaded = 'true';
            panel.textContent = teacherPicker.dataset.loading;
            try {
                const url = new URL(`${teacherSlot.url}/${teacherId}/availability`, window.location.href);
                url.search = new URLSearchParams({ program: entry.program, session: entry.session }).toString();
                const response = await fetch(url);
                if (!response.ok || response.redirected) throw new Error();
                panel.innerHTML = await response.text();
            } catch {
                delete panel.dataset.loaded;
                panel.textContent = status.dataset.actionError;
            }
        });
        return details;
    }

    async function chooseTeacher(id, control) {
        const slot = teacherSlot;
        if (!slot) return;
        const saved = await saveDraftChange(slot.url, { subject_id: slot.subject, teacher_id: id }, control, null, teacherStatus);
        if (saved && teacherPicker.open) teacherPicker.close();
    }

    teacherSearch.addEventListener('input', filterTeachers);
    teacherProgram.addEventListener('change', filterTeachers);
    teacherSession.addEventListener('change', filterTeachers);
    clearTeacher.addEventListener('click', () => chooseTeacher(null, clearTeacher));
    teacherPicker.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        event.stopPropagation();
        teacherPicker.close();
    });
    teacherPicker.addEventListener('close', () => {
        candidateRequest?.abort();
        const slot = teacherSlot;
        teacherSlot = null;
        if (slot) content.querySelector(`[data-draft-slot="${CSS.escape(slot.key)}"] [data-pick-draft-teacher]`)?.focus({ preventScroll: true });
    });
    async function showHomeroomCandidates(button) {
        const panel = button.parentElement;
        const target = panel.querySelector('[data-homeroom-swap-content]');
        const feedback = panel.querySelector('[data-homeroom-swap-error]');
        button.disabled = true;
        feedback.textContent = '';
        try {
            const response = await fetch(button.dataset.homeroomSwapOptions);
            if (!response.ok || response.redirected) throw new Error();
            target.innerHTML = await response.text();
            (target.querySelector('summary') ?? button).focus();
        } catch {
            feedback.textContent = dialog.dataset.error;
        } finally {
            button.disabled = false;
        }
    }

    async function swapHomeroom(form) {
        if (saving) return;
        const filters = content.querySelector('.class-record-filters');
        const panel = form.closest('.timetable-calendar-action-panel');
        const feedback = panel.querySelector('[data-homeroom-swap-error]');
        const button = form.querySelector('[type="submit"]');
        saving = true;
        button.disabled = true;
        feedback.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            });
            const result = await response.json();
            if (!response.ok || response.redirected) {
                feedback.textContent = Object.values(result.errors ?? {}).flat()[0] ?? status.dataset.actionError;
                return;
            }
            if (filters.isConnected && dialog.open) {
                const params = new URLSearchParams(new FormData(filters));
                refreshTimetable(params);
                await load(params);
                if (!status.textContent) status.textContent = result.message;
                content.querySelector('.class-record-homeroom-actions > summary')?.focus();
            }
        } catch {
            feedback.textContent = status.dataset.actionError;
        } finally {
            saving = false;
            button.disabled = false;
        }
    }

    function showTeacherActions(button) {
        const panel = content.querySelector('[data-teacher-actions]');
        const form = panel.querySelector('[data-stop-sessions]');
        const choices = form.querySelector('[data-stop-options]');
        const {subject, sessions, stopUrl, swapClass, swapDays, period, sessionLabel, version} = button.dataset;
        const teacher = swapClass || button.dataset.teacher;
        const subjectName = swapClass ? button.dataset.allLabel : button.dataset.subjectName;
        form.elements.operation.value = swapClass ? 'unassign' : 'stop_sessions';
        if (swapClass) panel.querySelector('[data-action-session]').textContent = sessionLabel;
        panel.querySelector('h3').textContent = button.textContent.trim() + ' · ' + subjectName;
        form.action = stopUrl;
        form.elements.current_teacher.value = teacher;
        form.querySelector('[role=alert]').textContent = '';
        const entries = swapClass ? [] : Object.entries(JSON.parse(sessions));
        form.querySelector('fieldset').hidden = entries.length <= 1;
        choices.replaceChildren();
        if (swapClass) {
            const fields = {version, whole_class: '1'};
            if (period) fields.period_id = period;
            for (const [name, value] of Object.entries(fields)) {
                choices.append(Object.assign(document.createElement('input'), {type: 'hidden', name, value}));
            }
        }
        for (const [id, entry] of entries) {
            const label = document.createElement('label');
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.name = 'versions[' + id + ']';
            input.value = entry.version;
            input.checked = id === subject;
            label.append(input, ' ' + entry.label);
            choices.append(label);
        }
        const stop = form.querySelector('[type=submit]');
        function updateStopLabel() {
            if (swapClass) {
                stop.disabled = false;
                stop.textContent = form.dataset.stopLabel + ' · ' + sessionLabel;
                return;
            }
            const count = choices.querySelectorAll(':checked').length;
            stop.disabled = count === 0;
            stop.textContent = entries.length === 1 ? stop.dataset.single : count === 2 ? stop.dataset.both : stop.dataset.one;
        }
        choices.onchange = updateStopLabel;
        updateStopLabel();
        panel.querySelector('[data-close-actions]').onclick = () => panel.close();
        panel.querySelector('[data-swap-current]').onclick = () => {
            panel.close();
            swapTarget = swapClass ? {teacher, whole: true, days: swapDays, period} : {teacher, subject, days: content.querySelector('.class-record-filters')?.dataset.classDays};
            selectedSubject = subjectName;
            selectedLesson = '';
            if (subjectTeachers.open) syncSubjectChoice();
            else openSubjectTeachers();
        };
        panel.showModal();
    }

    async function stopSessions(form) {
        const panel = form.closest('dialog');
        const labels = [...form.querySelectorAll(':checked')].map(input => input.parentElement.textContent.trim());
        if (form.elements.operation.value === 'unassign') labels.push(panel.querySelector('[data-action-session]').textContent);
        if (saving || !labels.length || !window.confirm([form.dataset.stopConfirm, panel.querySelector('h3').textContent,
            panel.querySelector('[data-stop-scope]').textContent, labels.join(', ')].join('\n'))) return;
        saving = true;
        const button = form.querySelector('[type=submit]');
        button.disabled = true;
        const error = form.querySelector('[role=alert]');
        try {
            const response = await fetch(form.action, {method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}});
            if (response.status === 422) {
                error.textContent = Object.values((await response.json()).errors).flat()[0];
                return;
            }
            if (response.status !== 204) throw new Error();
            panel.close();
            subjectTeachers.dispatchEvent(new CustomEvent('lesson-teacher-assigned', {detail: {classChange: true}}));
        } catch {
            error.textContent = status.dataset.actionError;
        } finally {
            saving = false;
            button.disabled = false;
        }
    }

    content.addEventListener('click', event => {
        const find = event.target.closest('[data-find-session-teacher]');
        if (find) {
            swapTarget = {
                teacher: '0', whole: true, days: find.dataset.swapDays, period: find.dataset.period,
                lessonIds: new Set(JSON.parse(find.dataset.lessonIds).map(String)),
            };
            selectedSubject = find.dataset.allLabel;
            selectedLesson = '';
            if (subjectTeachers.open) syncSubjectChoice();
            else openSubjectTeachers();
            return;
        }
        const teacher = event.target.closest('.weekly-teacher');
        if (teacher) {
            event.preventDefault();
            showTeacherActions(teacher);
            return;
        }
        const homeroomSwap = event.target.closest('[data-homeroom-swap-options]');
        if (homeroomSwap) {
            showHomeroomCandidates(homeroomSwap);
            return;
        }
        const button = event.target.closest('[data-pick-draft-teacher]');
        if (button) {
            const slot = button.closest('[data-draft-slot]');
            selectTeacherSubject(slot.dataset.teacherSubject);
            openTeacherPicker(slot);
        }
        const subject = event.target.closest('[data-record-lesson-subject]');
        if (subject) {
            const lesson = subject.dataset.openUnassignedSubject;
            selectTeacherSubject(subject.dataset.recordLessonSubject, lesson);
            if (!subjectTeachers.open) {
                openSubjectTeachers();
            }
        }
        const replacement = event.target.closest('[data-follow-form] [type="submit"]');
        if (replacement) selectTeacherSubject(replacement.form.elements.recipient.value);
    });
    content.addEventListener('submit', event => {
        event.preventDefault();
        const form = event.target;
        if (form.matches('[data-stop-sessions]')) return stopSessions(form);
        if (form.matches('[data-homeroom-swap]')) {
            swapHomeroom(form);
            return;
        }
        if (form.matches('[data-follow-picker]')) {
            const follow = form.closest('[data-follow-hours]');
            follow.open = false;
            const selectedClass = form.elements.section.selectedOptions[0].dataset.classId;
            followClassChosen = selectedClass;
            const lessonControl = () => content.querySelector('[data-follow-form] [type="submit"]');
            if (selectedClass === subjectClass && lessonControl()) {
                follow.hidden = true;
                lessonControl().focus();
                return;
            }
            const [grade, stream] = form.elements.group.value.split(':');
            const year = content.querySelector('.class-record-filters').elements.academic_year.value;
            const params = new URLSearchParams({ academic_year: year, program: 'Khmer', grade });
            if (stream) params.set('stream', stream);
            if (selectedClass) params.set('class', selectedClass);
            load(params).then(() => {
                const control = selectedClass ? lessonControl() : null;
                (control ?? content.querySelector('.class-record-filters [name="class"]'))?.focus();
            });
            return;
        }
        if (form.matches('[data-follow-form], [data-class-transfer]')) {
            applyFollow(form);
            return;
        }
        if (!form.matches('[data-draft-transfer]')) return;
        const recipient = form.closest('[data-transfer-subject]').dataset.transferSubject;
        saveDraftChange(form.action, {
            recipient, donor: form.elements.donor.value,
        }, form.querySelector('[type="submit"]'), `[data-transfer-subject="${CSS.escape(recipient)}"] summary`);
    });
    actions.addEventListener('click', event => {
        if (!event.target.closest('[data-open-class-reset]')) return;
        const selected = content.querySelector('select[name="class"]');
        resetForm.elements.namedItem('class').value = selected.value;
        resetForm.elements.academic_year.value = content.querySelector('[name="academic_year"]').value;
        resetForm.querySelector('[data-class-reset-label]').textContent =
            `${selected.selectedOptions[0].textContent} · ${resetForm.elements.academic_year.value}`;
        actions.open = false;
        classReset.showModal();
    });
    for (const confirmation of [classReset, bulkReset]) {
        const form = confirmation.querySelector('form');
        const password = form.elements.password;
        const toggle = form.querySelector('[data-toggle-reset-password]');
        function revealPassword(visible) {
            password.type = visible ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', String(visible));
            toggle.setAttribute('aria-label', visible ? toggle.dataset.hide : toggle.dataset.show);
            toggle.querySelector('i').className = visible ? 'bi bi-eye-slash-fill' : 'bi bi-eye-fill';
        }
        toggle.addEventListener('click', () => revealPassword(password.type === 'password'));
        form.addEventListener('submit', event => {
            event.preventDefault();
            submitChange(form, form.querySelector('[data-reset-error]'));
        });
        confirmation.querySelectorAll('[data-close-schedule-reset]').forEach(button => {
            button.addEventListener('click', () => confirmation.close());
        });
        confirmation.addEventListener('close', () => {
            form.reset();
            revealPassword(false);
            form.querySelector('[data-reset-error]').textContent = '';
            confirmation.setAttribute('aria-labelledby', `${confirmation.id}-title`);
            confirmation.querySelectorAll('[data-reset-prompt]').forEach(section => section.hidden = false);
            confirmation.querySelectorAll('[data-reset-result]').forEach(section => section.hidden = true);
            if (dialog.open) actions.querySelector('summary').focus();
        });
    }
    actions.addEventListener('click', event => {
        if (event.target.closest('[data-bs-toggle="modal"]')) dialog.close();
    });
    workspace.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('[data-timetable-restore]')) return;
        event.preventDefault();
        if (form.hasAttribute('data-restore-from-records')) {
            form.elements.records_class.value = content.querySelector('select[name="class"]')?.value ?? '';
            form.elements.records_year.value = content.querySelector('[name="academic_year"]')?.value ?? '';
        }
        submitChange(form, dialog.open ? status : workspace.querySelector('#timetable-filter-status'));
    });

    function refreshTimetable(params) {
        const schedule = workspace.querySelector('#timetable-schedule');
        if (!schedule) return;
        const url = new URL(window.location.href);
        const filters = schedule.querySelector('.timetable-filters');
        if (filters) url.search = new URLSearchParams(new FormData(filters)).toString();
        if (params?.get('class') && filters?.elements.view.value === 'students') {
            if (filters.elements.namedItem('class').value !== params.get('class')) {
                for (const field of ['grade', 'subject', 'session', 'program']) url.searchParams.delete(field);
                if (params.get('program')) url.searchParams.set('program', params.get('program'));
            }
            url.searchParams.set('view', 'students');
            url.searchParams.set('class', params.get('class'));
            url.searchParams.set('academic_year', params.get('academic_year'));
        }
        schedule.dispatchEvent(new CustomEvent('class-records-refresh', { detail: { url } }));
    }

    async function submitChange(form, feedback) {
        if (saving) return;
        const button = form.querySelector('[type="submit"]');
        const filters = content.querySelector('.class-record-filters');
        const params = filters ? new URLSearchParams(new FormData(filters)) : null;
        saving = true;
        button.disabled = true;
        feedback.textContent = '';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body: new FormData(form),
            });
            const result = await response.json();
            if (!response.ok) {
                if (form.matches('[data-timetable-restore]') && dialog.open && params) {
                    actions.open = false;
                    await load(params);
                }
                feedback.textContent = Object.values(result.errors ?? {}).flat()[0] ?? status.dataset.actionError;
                return;
            }

            actions.querySelector('.timetable-calendar-action-panel').innerHTML = result.actions;
            actions.open = false;
            if (dialog.open && params) {
                if (result.class) params.set('class', result.class);
                if (result.academic_year) params.set('academic_year', result.academic_year);
                load(params);
            } else if (result.class && result.academic_year) {
                dialog.showModal();
                load(new URLSearchParams({ academic_year: result.academic_year, class: result.class }));
            }
            if (result.class && result.academic_year) {
                refreshTimetable(new URLSearchParams({
                    class: result.class, academic_year: result.academic_year, program: params?.get('program') ?? '',
                }));
            } else {
                refreshTimetable(params);
            }
            showCompletion(result.scope === 'class' ? classReset : bulkReset, result.operation);
        } catch {
            feedback.textContent = status.dataset.actionError;
        } finally {
            saving = false;
            button.disabled = false;
        }
    }

    function showCompletion(confirmation, operation) {
        const restored = operation === 'restore';
        const target = confirmation.querySelector('[data-reset-result]');
        target.querySelector('[data-completion-title]').textContent = restored ? confirmation.dataset.restoreTitle : confirmation.dataset.resetTitle;
        target.querySelector('p').textContent = restored ? confirmation.dataset.restoreMessage : confirmation.dataset.resetMessage;
        confirmation.querySelectorAll('[data-reset-prompt]').forEach(section => section.hidden = true);
        confirmation.querySelectorAll('[data-reset-result]').forEach(section => section.hidden = false);
        confirmation.setAttribute('aria-labelledby', `${confirmation.id}-completed-title`);
        if (!confirmation.open) confirmation.showModal();
        confirmation.querySelector('.schedule-reset-close').focus();
    }
    dialog.addEventListener('close', () => {
        if (subjectTeachers.open) subjectTeachers.close();
        if (teacherPicker.open) teacherPicker.close();
        pending?.abort();
        actions.open = false;
    });
    const completed = workspace.querySelector('[data-reset-completed]');
    if (completed) {
        if (completed.dataset.class && completed.dataset.year) {
            dialog.showModal();
            load(new URLSearchParams({ academic_year: completed.dataset.year, class: completed.dataset.class }));
        }
        showCompletion(completed, completed.dataset.operation);
    }
})();
