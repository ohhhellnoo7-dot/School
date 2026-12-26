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
    // Measure before the browser expands the first subject. Switching subjects
    // keeps that height until the last one closes or the records are replaced.
    content.addEventListener('click', event => {
        if (!event.target.closest('.class-record-hour-transfer > summary') ||
            content.querySelector('.class-record-hour-transfer[open]')) return;
        dialog.style.setProperty('--records-collapsed-height', dialog.getBoundingClientRect().height + 'px');
    }, true);
    new ResizeObserver(() => {
        if (dialog.open) moveDialog();
    }).observe(dialog);
    // Non-modal panels must be inside the modal records dialog to stay interactive.
    dialog.append(settings);
    const moveSettings = enableDragging(settings, settings);
    new ResizeObserver(() => {
        if (settings.open) moveSettings();
    }).observe(settings);
    for (const panel of [settings, subjectTeachers]) {
        const raise = () => {
            settings.classList.toggle('panel-in-front', panel === settings);
            subjectTeachers.classList.toggle('panel-in-front', panel === subjectTeachers);
        };
        panel.addEventListener('pointerdown', raise, true);
        panel.addEventListener('focusin', raise);
    }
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
    const settingsButton = header.querySelector('[data-open-schedule-settings]');
    function syncSettings(filters, force = false) {
        if (!settings.open || !filters) return;
        const program = filters.elements.namedItem('program');
        const week = filters.elements.namedItem('class_days').value;
        const changed = settingsProgram.value !== program.value || settingsWeek.value !== week;
        settingsProgram.replaceChildren(...Array.from(program.options, option => option.cloneNode(true)));
        settingsProgram.value = program.value;
        settingsWeek.value = week;
        if (changed || force) loadSettings();
        else syncSubjectScope();
    }
    settingsButton.setAttribute('aria-controls', settings.id);
    settingsButton.setAttribute('aria-expanded', 'false');
    settingsButton.addEventListener('click', () => {
        if (settings.open) {
            settings.dispatchEvent(new Event('reset-panel-position'));
            settingsProgram.focus({ preventScroll: true });
            return;
        }
        const filters = content.querySelector('.class-record-filters');
        actions.open = false;
        settings.show();
        settingsButton.setAttribute('aria-expanded', 'true');
        dialog.dispatchEvent(new Event('reset-panel-position'));
        settingsProgram.focus({ preventScroll: true });
        syncSettings(filters, true);
    });
    settingsFilters.addEventListener('change', event => {
        const filters = content.querySelector('.class-record-filters');
        if (!filters) return;
        filters.elements.namedItem(event.target.name).value = event.target.value;
        changeRecordScope(filters, event.target.name);
    });

    function changeRecordScope(filters, field) {
        const params = new URLSearchParams(new FormData(filters));
        for (const key of ['grade', 'stream', 'session', 'classroom', 'class']) params.delete(key);
        if (settings.open) {
            if (field === 'class_days') {
                // Wait for the server to resolve the programs available in the new week.
                settingsRequest?.abort();
                settingsWeek.value = filters.elements.class_days.value;
                settingsContent.replaceChildren();
                settingsStatus.textContent = settings.dataset.loading;
                restoreHours.form.hidden = saveHours.hidden = true;
                settingsProgram.disabled = filters.elements.program.disabled = true;
            }
        }
        load(params, filters.elements.namedItem(field));
        if (field === 'program') syncSettings(filters, true);
    }

    function updateSettingsHours(html) {
        const next = document.createElement('template');
        next.innerHTML = html;
        const key = row => row.dataset.settingsOwners + ':' + row.dataset.periodIndex;
        const current = new Map([...settingsContent.querySelectorAll('[data-settings-owners]')].map(row => [key(row), row]));
        const rows = [...next.content.querySelectorAll('[data-settings-owners]')];
        if (!rows.length || rows.length !== current.size || rows.some(row => !current.has(key(row)))) return false;
        for (const row of rows) {
            const live = current.get(key(row));
            if (!live.isEqualNode(row)) live.replaceChildren(...row.childNodes);
        }
        return true;
    }

    async function loadSettings(background = null, keepVisible = Boolean(background)) {
        settingsRequest?.abort();
        if (!settingsProgram.value) {
            settingsContent.replaceChildren();
            settingsStatus.textContent = settingsProgram.selectedOptions[0]?.textContent || '';
            restoreHours.form.hidden = saveHours.hidden = true;
            return;
        }
        const request = new AbortController();
        settingsRequest = request;
        const url = new URL(settings.dataset.url, window.location.href);
        url.searchParams.set('academic_year', academicYear);
        url.searchParams.set('program', settingsProgram.value);
        url.searchParams.set('class_days', settingsWeek.value);
        const editable = settingsProgram.value === 'Khmer' && settingsWeek.value === 'weekday';
        restoreHours.form.hidden = saveHours.hidden = !editable;
        if (!keepVisible) {
            settingsContent.replaceChildren();
            settingsStatus.textContent = settings.dataset.loading;
        }
        restoreHours.disabled = true;

        try {
            const response = await fetch(url, { signal: request.signal });
            if (!response.ok || response.redirected) throw new Error('Subject hours unavailable');
            const html = await response.text();
            // Keep the drag source mounted until the user releases it.
            while (keepVisible && catalogDrag && !request.signal.aborted) {
                await new Promise(resolve => setTimeout(resolve, 60));
            }
            if (request.signal.aborted) return;
            if (background && (background.pending || background.version !== background.refreshVersion)) return;
            if (keepVisible && !editable && updateSettingsHours(html)) {
                settingsStatus.textContent = '';
                return;
            }
            settingsContent.innerHTML = html;
            syncSubjectScope();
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

    settings.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.defaultPrevented) return;
        event.preventDefault();
        event.stopPropagation();
        settings.close();
    });
    settings.addEventListener('close', () => {
        settingsButton.setAttribute('aria-expanded', 'false');
        if (dialog.open) {
            moveDialog();
            settingsButton.focus({ preventScroll: true });
        }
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
    settings.addEventListener('change', event => {
        const form = event.target.closest('[data-remove-catalog]');
        if (!form) return;
        const all = form.querySelector('[data-select-unused]');
        const choices = [...form.querySelectorAll('input[name="names[]"]:enabled')];
        if (event.target === all) choices.forEach(choice => choice.checked = all.checked);
        const count = choices.filter(choice => choice.checked).length;
        all.checked = count > 0 && count === choices.length;
        all.indeterminate = count > 0 && count < choices.length;
        const submit = form.querySelector('[type="submit"]');
        submit.disabled = !count;
        submit.querySelector('span').textContent = count;
    });

    function prioritizeClassHours(owner, periodIndex) {
        const rows = [...settingsContent.querySelectorAll('[data-settings-owners]')];
        const current = rows.find(row => row.hasAttribute('aria-current'));
        const matches = rows.filter(row => owner && row.dataset.settingsOwners.split(',').includes(owner));
        const selected = matches.find(row => row.dataset.periodIndex === periodIndex) ?? matches[0];
        if (current === selected) return;
        if (current) {
            current.removeAttribute('aria-current');
            const next = rows.find(row => Number(row.dataset.settingsOrder) > Number(current.dataset.settingsOrder));
            current.parentElement.insertBefore(current, next ?? null);
        }
        if (selected) {
            selected.setAttribute('aria-current', 'true');
            settingsContent.querySelector('[data-settings-owners]').before(selected);
            settingsContent.closest('[data-record-content]').scrollTop = 0;
        }
    }

    function syncSubjectScope() {
        const form = settingsContent.querySelector('[data-evening-stop]')?.form;
        const filters = content.querySelector('.class-record-filters');
        const matchesClass = filters && filters.dataset.classProgram === settingsProgram.value
            && filters.dataset.classDays === settingsWeek.value;
        const weekly = matchesClass && content.querySelector('[data-weekly-subjects]');
        const normalize = name => name.trim().replace(/\s+/g, ' ').toLowerCase();
        const assigned = weekly && new Set(JSON.parse(weekly.dataset.weeklySubjects).map(normalize));
        for (const item of settingsContent.querySelectorAll('[data-settings-subject]')) {
            const missing = !!assigned && !assigned.has(normalize(item.dataset.settingsSubject));
            item.classList.toggle('missing-subject', missing);
            item.querySelector('[data-missing-label]').hidden = !missing;
        }
        if (!matchesClass) return;
        prioritizeClassHours(filters.dataset.timetableOwner, filters.dataset.periodIndex);
        if (!form) return;
        const grade = form.elements.grade;
        const value = filters.dataset.classGrade;
        grade.value = value && [...grade.options].some(option => option.value === value) ? value : '';
        grade.dispatchEvent(new Event('change', { bubbles: true }));
    }

    settings.addEventListener('toggle', event => {
        if (event.target.matches('details') && event.target.querySelector('[data-evening-stop]')) syncSubjectScope();
    }, true);

    settings.addEventListener('change', event => {
        const form = event.target.closest('[data-program-subject]');
        const list = form?.querySelector('[data-evening-stop]');
        if (!list) return;
        const submit = form.querySelector('[type="submit"]');
        const all = list.querySelector('[data-check-all]');
        const grade = form.elements.grade.value;
        const scopeChanged = event.target.name === 'grade';
        const choices = [...list.querySelectorAll('[data-grades]')];
        for (const choice of choices) {
            const scopes = JSON.parse(choice.dataset.grades);
            const grades = Object.values(scopes).flat();
            choice.disabled = choice.parentElement.hidden = !grades.length || (!!grade && grade !== 'all' && !grades.map(String).includes(grade));
            if (scopeChanged || choice.disabled) choice.checked = false;
            if (event.target === all) choice.checked = all.checked && !choice.disabled;
        }
        if (scopeChanged || list.contains(event.target)) form.elements.confirm.checked = false;
        const available = choices.filter(choice => !choice.disabled);
        const names = new Set(available.map(choice => choice.value));
        for (const badge of settingsContent.querySelectorAll('[data-catalog-subject]')) {
            badge.closest('li').hidden = !names.has(badge.dataset.catalogSubject);
        }
        settingsContent.querySelector('#schedule-settings-subjects span').textContent = `(${names.size})`;
        const count = available.filter(choice => choice.checked).length;
        all.disabled = !available.length;
        all.checked = count > 0 && count === available.length;
        all.indeterminate = count > 0 && count < available.length;
        submit.disabled = !count;
        submit.textContent = `${submit.dataset.bulkLabel} (${count})`;
    });

    settings.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches('[data-schedule-subject-form], [data-program-subject]')) return;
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
        if (submit.dataset.confirm && !window.confirm(submit.dataset.confirm)) return;
        const body = new FormData(form, submit);
        const error = form.querySelector('[data-subject-error]') ?? settingsStatus;
        if (form.hasAttribute('data-remove-catalog') && transfers.some(change => body.getAll('names[]').includes(change.name))) {
            error.textContent = pendingHours.dataset.pending;
            return;
        }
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
            syncSubjectScope();
            settingsContent.querySelectorAll('[data-stage-transfer]').forEach(previewHours);
            if (form.dataset.success) settingsStatus.textContent = form.dataset.success;
            if (form.dataset.restoreConfirm || form.hasAttribute('data-program-subject')) {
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
            if (!event.isPrimary || event.button !== 0 || event.target.closest('button, a, input, select, textarea, label, summary, [contenteditable]')) return;
            if (panel === settings) {
                // Keep touch scrolling and the native scrollbar available inside the list.
                const list = event.target.closest('[data-record-content]');
                if (list && (event.pointerType === 'touch' || event.clientX >= list.getBoundingClientRect().left + list.clientWidth)) return;
            } else if (event.target.closest('details')) return;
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

    // Keep exact filter matches only within a short, read-only browsing session.
    const recordIndex = new Map();
    function recordKey(params) {
        const key = new URLSearchParams(params);
        key.sort();
        return key.toString();
    }
    workspace.addEventListener('submit', () => recordIndex.clear(), true);
    dialog.addEventListener('close', () => recordIndex.clear());

    function updatePlacedLessons(html, batch) {
        const next = document.createElement('template');
        next.innerHTML = html;
        const nextFilters = next.content.querySelector('.class-record-filters');
        if (!nextFilters || nextFilters.dataset.timetableOwner !== batch.form.dataset.timetableOwner ||
            nextFilters.dataset.periodIndex !== batch.form.dataset.periodIndex) return false;
        const grid = content.querySelector('.class-record-week');
        const incoming = next.content.querySelector('.class-record-week');
        if (!grid || !incoming || grid.style.cssText !== incoming.style.cssText) return false;
        const days = [...grid.querySelectorAll('.class-record-day')];
        const updates = [...incoming.querySelectorAll('.class-record-day')];
        if (days.length !== updates.length) return false;
        for (const selector of ['[data-record-teacher-subjects]', '.class-record-hours']) {
            const old = content.querySelector(selector);
            const fresh = next.content.querySelector(selector);
            if (old && fresh && !old.isEqualNode(fresh)) old.replaceWith(fresh);
        }
        days.forEach((day, index) => {
            if (!day.isEqualNode(updates[index])) day.replaceChildren(...updates[index].childNodes);
        });
        if (settings.open) syncSubjectScope();
        syncSubjectChoice(true);
        status.textContent = batch.error || batch.success;
        return true;
    }

    async function load(params, changedField, { assignmentSaved = false, placement = null, hours = null } = {}) {
        pending?.abort();
        if (!changedField) recordIndex.clear();
        if (!placement && !hours) {
            resetButton().disabled = true;
            actions.querySelector('[data-restore-selected-class]').hidden = true;
            hideUndo();
        }
        const request = new AbortController();
        pending = request;
        const url = new URL(dialog.dataset.url);
        url.search = params.toString();
        if (!placement && !hours) {
            status.textContent = dialog.dataset.loading;
            content.setAttribute('aria-busy', 'true');
        }
        try {
            const key = recordKey(params);
            let match = recordIndex.get(key);
            if (!match || Date.now() - match.receivedAt > 15000) {
                const response = await fetch(url, { signal: request.signal });
                if (!response.ok || response.redirected) throw new Error('Schedule records unavailable');
                match = { receivedAt: Date.now(), html: await response.text() };
            } else {
                // Let the scope handler sync the settings panel before replacing its source form.
                await Promise.resolve();
            }
            const { receivedAt, html } = match;
            if (request.signal.aborted) return;
            if (placement && (placement.pending || placement.version !== placement.refreshVersion)) return;
            if (placement && (catalogDrag || draggedLesson || draggedSubject || selectedEveningSubject())) {
                placement.refreshVersion = null;
                schedulePlacementRefresh(placement);
                return;
            }
            if (placement && updatePlacedLessons(html, placement)) return;
            if (hours && updatePlacedLessons(html, hours)) return;
            const restoreFocus = document.activeElement === changedField;
            content.innerHTML = html;
            const picker = content.querySelector('[data-weekend-picker]');
            if (picker) picker.dataset.loadedAt = String(receivedAt);
            const filters = content.querySelector('.class-record-filters');
            recordIndex.set(key, match);
            recordIndex.set(recordKey(new FormData(filters)), match);
            while (recordIndex.size > 24) recordIndex.delete(recordIndex.keys().next().value);
            const resolvingWeek = settingsProgram.disabled;
            settingsProgram.disabled = false;
            syncSettings(filters, resolvingWeek);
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
            resetButton().disabled = Boolean(batch) || !content.querySelector('.class-record-filters [name="class"]')?.value;
            moveDialog();
            if (restoreFocus) content.querySelector('form').elements.namedItem(changedField.name)?.focus();
            status.textContent = placement?.error || placement?.success || hours?.success || '';
        } catch (error) {
            if (!request.signal.aborted) {
                status.textContent = dialog.dataset.error;
                if (settingsProgram.disabled) {
                    settingsProgram.disabled = false;
                    const filters = content.querySelector('.class-record-filters');
                    filters.elements.program.disabled = false;
                    filters.elements.class_days.value = filters.dataset.classDays;
                    syncSettings(filters, true);
                }
            }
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

    const classOptionSearchIndex = new WeakMap();
    const normalizeClassSearchText = value => String(value ?? '').normalize('NFKC').toLocaleLowerCase().trim().replace(/\s+/g, ' ');
    function classSearchEntries(form) {
        let index = classOptionSearchIndex.get(form);
        if (index) return index;
        try {
            index = JSON.parse(form.querySelector('[data-class-search-index]')?.textContent || '[]').map(item => ({
                ...item,
                text: normalizeClassSearchText(`${item.label} ${item.program} ${item.grade ?? ''} ${item.stream ?? ''} ${item.session}`),
            }));
        } catch {
            index = [];
        }
        classOptionSearchIndex.set(form, index);
        return index;
    }
    content.addEventListener('input', event => {
        const input = event.target.closest('[data-class-search]');
        if (!input) return;
        const form = input.closest('.class-record-filters');
        if (!form) return;
        const index = classSearchEntries(form);
        const terms = normalizeClassSearchText(input.value).split(' ').filter(Boolean);
        const matches = terms.length ? index.filter(entry => terms.every(term => entry.text.includes(term))) : [];
        const count = input.parentElement.querySelector('[data-class-match-count]');
        if (count) count.textContent = (count.dataset.template || ':count matches').replace(':count', String(terms.length ? matches.length : index.length));
        const results = input.parentElement.querySelector('[data-class-search-results]');
        if (!results) return;
        results.replaceChildren();
        if (!terms.length) {
            results.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            return;
        }
        if (!matches.length) {
            const empty = document.createElement('div');
            empty.className = 'class-record-class-search-empty';
            empty.textContent = results.dataset.empty;
            results.append(empty);
        } else {
            for (const [index, item] of matches.slice(0, 12).entries()) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'class-record-class-search-result';
                button.dataset.classSearchResult = String(index);
                button.setAttribute('role', 'option');
                const title = document.createElement('span');
                title.textContent = item.label;
                const details = document.createElement('small');
                details.textContent = [item.program, item.grade ? `Grade ${item.grade}` : '', item.stream, item.session]
                    .filter(Boolean).join(' · ');
                button.append(title, details);
                results.append(button);
            }
        }
        results.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    });

    content.addEventListener('focusin', event => {
        const input = event.target.closest('[data-class-search]');
        if (input && input.value === input.dataset.currentLabel) input.select();
    });

    content.addEventListener('click', event => {
        const result = event.target.closest('[data-class-search-result]');
        if (!result) {
            if (!event.target.closest('[data-class-search]')) {
                for (const input of content.querySelectorAll('[data-class-search]')) {
                    input.parentElement.querySelector('[data-class-search-results]').hidden = true;
                    input.setAttribute('aria-expanded', 'false');
                }
            }
            return;
        }
        const form = result.closest('.class-record-filters');
        const input = form?.querySelector('[data-class-search]');
        if (!form || !input) return;
        const entries = classSearchEntries(form);
        const terms = normalizeClassSearchText(input.value).split(' ').filter(Boolean);
        const matches = entries.filter(entry => terms.every(term => entry.text.includes(term)));
        const item = matches[Number(result.dataset.classSearchResult)];
        if (!item) return;
        form.elements.namedItem('class').value = String(item.id);
        const params = new URLSearchParams(new FormData(form));
        params.set('program', item.program);
        params.set('class', String(item.id));
        params.set('session', item.session);
        if (item.grade) params.set('grade', String(item.grade)); else params.delete('grade');
        if (item.stream) params.set('stream', item.stream); else params.delete('stream');
        params.delete('classroom');
        followClassChosen = String(item.id);
        input.value = item.label;
        input.dataset.currentLabel = item.label;
        input.setAttribute('aria-expanded', 'false');
        input.parentElement.querySelector('[data-class-search-results]').hidden = true;
        load(params);
    });
    content.addEventListener('keydown', event => {
        if (!event.target.matches('[data-class-search]')) return;
        const results = event.target.parentElement.querySelector('[data-class-search-results]');
        if (event.key === 'Escape') {
            results.hidden = true;
            event.target.setAttribute('aria-expanded', 'false');
            return;
        }
        if (event.key === 'Enter' && !results.hidden) {
            const first = results.querySelector('[data-class-search-result]');
            if (first) {
                event.preventDefault();
                first.click();
            }
        }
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
        if (['program', 'class_days'].includes(event.target.name)) {
            changeRecordScope(event.target.form, event.target.name);
            return;
        }
        if (event.target.name === 'class') followClassChosen = event.target.value;
        const params = new URLSearchParams(new FormData(event.target.form));
        if (event.target.name === 'class' && event.target.selectedOptions[0]?.dataset.session) {
            params.set('session', event.target.selectedOptions[0].dataset.session);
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
            if (settings.open && settingsProgram.value !== 'Khmer') await loadSettings();
            if (!status.textContent) status.textContent = form.dataset.success;
            if (!undoing) {
                (content.querySelector('[data-follow-hours]:not([hidden]) summary')
                    ?? content.querySelector('.class-record-filters [data-class-search]'))?.focus();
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

    let catalogDrag = null;
    function matchingCatalog(source) {
        const filters = content.querySelector('.class-record-filters');
        return source && filters && filters.dataset.classProgram === source.dataset.program &&
            filters.dataset.classDays === source.dataset.week;
    }
    function hourDrop(source) {
        return matchingCatalog(source) ? content.querySelector('[data-hour-drop]') : null;
    }
    function weeklyButton(source) {
        return [...content.querySelectorAll('[data-evening-subject]')].find(button =>
            button.dataset.name === source.dataset.catalogSubject && !button.closest('li').hidden);
    }
    function highlightHourChoices(form, changed) {
        const selected = new Set();
        if (!form.hidden) {
            form.querySelectorAll('[data-version]:checked').forEach(item => selected.add(item.value));
        }
        for (const card of content.querySelectorAll('[data-record-lesson-id]')) {
            const id = card.dataset.recordLessonId;
            card.classList.toggle('hour-selected', selected.has(id));
            if (changed?.checked && changed.value === id) {
                card.scrollIntoView({ block: 'nearest', inline: 'nearest',
                    behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
            }
        }
    }
    function updateHourSelection(form, changed) {
        highlightHourChoices(form, changed);
        const choices = [...form.querySelectorAll('[data-version]')];
        const hours = form.elements.hours;
        const target = hours.validity.valid ? hours.valueAsNumber * 60 : 0;
        const used = choices.reduce((sum, item) => sum + (item.checked ? Number(item.dataset.duration) : 0), 0);
        for (const item of choices) item.disabled = false;
        if (changed?.matches('[data-version]') && changed.checked && used % 60 === 0) {
            hours.value = String(used / 60);
        }
        const requested = hours.validity.valid ? hours.valueAsNumber * 60 : 0;
        form.querySelector('[data-chosen]').textContent = requested ? `${used / 60} / ${requested / 60} h` : hours.validationMessage;
        form.querySelector('[type="submit"]').disabled = !requested || used !== requested;
    }
    function chooseCatalogHours(source) {
        if (saving) return;
        const zone = hourDrop(source);
        if (!zone) {
            settingsStatus.textContent = source.dataset.unavailable;
            return;
        }
        const name = source.dataset.catalogSubject;
        const evening = zone.querySelector('[data-evening-hours]');
        if (evening) {
            evening.hidden = true;
            const existing = weeklyButton(source);
            selectEveningSubject(existing);
            settingsStatus.textContent = '';
            if (existing) return existing.focus();
            if (!Number(evening.elements.hours.max)) {
                settingsStatus.textContent = evening.dataset.full;
                return;
            }
            evening.reset();
            evening.dataset.subject = name;
            evening.querySelector('[data-recipient]').textContent = name;
            evening.querySelector('[role="alert"]').textContent = '';
            evening.hidden = false;
            evening.elements.hours.focus();
            evening.elements.hours.select();
            return;
        }
        const form = zone.querySelector('[data-allocate-hours]');
        const unfilled = JSON.parse(form.dataset.unfilled);
        if (Number(form.dataset.excess) > (unfilled[name] ?? 0)) {
            form.hidden = true;
            highlightHourChoices(form);
            settingsStatus.textContent = form.dataset.limit;
            return;
        }
        settingsStatus.textContent = '';
        form.reset();
        form.dataset.subject = name;
        form.querySelector('[data-recipient]').textContent = name;
        form.querySelector('[role="alert"]').textContent = '';
        let available = 0;
        for (const item of form.querySelectorAll('[data-version]')) {
            item.closest('label').hidden = item.dataset.name === name;
            if (item.dataset.name !== name) available += Number(item.dataset.duration);
        }
        form.elements.hours.max = Math.min(20, Math.floor(available / 60));
        form.querySelector('[data-available-hours]').textContent = form.elements.hours.max;
        form.hidden = false;
        updateHourSelection(form);
        form.elements.hours.focus();
        form.elements.hours.select();
    }
    settingsContent.addEventListener('dragstart', event => {
        const source = event.target.closest('[data-catalog-subject]');
        if (!source) return;
        catalogDrag = source;
        event.dataTransfer.effectAllowed = 'copy';
        event.dataTransfer.setData('text/plain', source.dataset.catalogSubject);
        hourDrop(source)?.classList.add('hour-drop-ready');
        if (matchingCatalog(source)) {
            selectEveningSubject(null);
            content.querySelectorAll('[data-catalog-slot], [data-catalog-new-slot]').forEach(slot => slot.classList.add('ready'));
        }
    });
    function clearCatalogDrag() {
        hourDrop(catalogDrag)?.classList.remove('hour-drop-ready');
        content.querySelector('.swap-over')?.classList.remove('swap-over');
        content.querySelectorAll('[data-catalog-slot], [data-catalog-new-slot]').forEach(slot => slot.classList.remove('ready', 'over'));
        catalogDrag = null;
    }
    settingsContent.addEventListener('dragend', () => {
        if (catalogDrag) clearCatalogDrag();
    });
    settingsContent.addEventListener('click', event => {
        const source = event.target.closest('[data-catalog-subject]');
        if (source) chooseCatalogHours(source);
    });
    function catalogLesson(target) {
        const card = target.closest('[data-record-lesson-id]');
        if (!card) return null;
        const item = content.querySelector(`[data-allocate-hours] [data-version][value="${card.dataset.recordLessonId}"]`);
        return item && item.dataset.name !== catalogDrag.dataset.catalogSubject && Number(item.dataset.duration) % 60 === 0 ? item : null;
    }
    async function placeCatalogInBlankSlot(source, slot) {
        if (saving || !content.contains(slot) || !settingsContent.contains(source)) return;
        const form = content.querySelector('.class-record-filters');
        const params = new URLSearchParams(new FormData(form));
        saving = true;
        status.textContent = source.dataset.saving;
        try {
            const response = await putScheduleChange(slot.dataset.catalogUrl, {
                academic_year: params.get('academic_year'), class_days: params.get('class_days'),
                class: params.get('class'), program: source.dataset.program, name: source.dataset.catalogSubject,
                day: slot.dataset.day, starts_at: slot.dataset.startsAt, ends_at: slot.dataset.endsAt,
            });
            if (!response.ok) {
                const result = await response.json();
                status.textContent = Object.values(result.errors ?? {}).flat()[0] || status.dataset.actionError;
                return;
            }
            status.textContent = source.dataset.success;
            await load(params);
            if (settings.open) await loadSettings();
        } catch {
            status.textContent = status.dataset.actionError;
        } finally {
            saving = false;
        }
    }
    document.addEventListener('dragover', event => {
        if (!matchingCatalog(catalogDrag) || saving) return;
        const slot = event.target.closest('[data-catalog-slot], [data-catalog-new-slot]');
        const card = catalogLesson(event.target) && event.target.closest('[data-record-lesson-id]');
        const previous = content.querySelector('.swap-over');
        if (previous !== card) previous?.classList.remove('swap-over');
        if (!slot && !card && !hourDrop(catalogDrag)?.contains(event.target)) return;
        card?.classList.add('swap-over');
        slot?.classList.add('over');
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
    }, true);
    document.addEventListener('drop', event => {
        if (!matchingCatalog(catalogDrag) || saving) return;
        const slot = event.target.closest('[data-catalog-slot], [data-catalog-new-slot]');
        const lesson = catalogLesson(event.target);
        if (!slot && !lesson && !hourDrop(catalogDrag)?.contains(event.target)) return;
        event.preventDefault();
        const source = catalogDrag;
        clearCatalogDrag();
        if (lesson) {
            lesson.form.hidden = true;
            highlightHourChoices(lesson.form);
            return placeLesson(source, event.target.closest('[data-record-lesson-id]'), lesson);
        }
        if (!slot) return chooseCatalogHours(source);
        const editor = content.querySelector('[data-evening-hours]');
        if (editor) editor.hidden = true;
        if (slot.matches('[data-catalog-new-slot]')) {
            return placeCatalogInBlankSlot(source, slot);
        }
        // A drag from Schedule settings always goes through the catalog
        // placement path, so it updates this class's subject hours as well as
        // placing the lesson (the same behavior used by English classes).
        placeLesson(source, slot);
    }, true);
    content.addEventListener('input', event => {
        const form = event.target.closest('[data-allocate-hours]');
        if (!form) return;
        updateHourSelection(form, event.target);
    });
    content.addEventListener('click', event => {
        if (!event.target.closest('[data-cancel-hours]')) return;
        const form = event.target.closest('form');
        form.hidden = true;
        highlightHourChoices(form);
    });
    async function removeClassSubject(form) {
        const filters = content.querySelector('.class-record-filters');
        const recipient = form.elements.recipient;
        const saved = await saveDraftChange(form.action, {
            class: filters.elements.namedItem('class').value,
            academic_year: filters.elements.academic_year.value,
            class_days: filters.elements.class_days.value,
            subject: form.dataset.subject,
            minutes: form.dataset.minutes,
            recipient: recipient?.value,
            recipient_minutes: recipient?.selectedOptions[0].dataset.minutes,
        }, form.querySelector('[type="submit"]'), null, form.querySelector('[role="alert"]'));
        if (saved) {
            const count = Number(saved.headers.get('X-Unassigned-Lessons'));
            status.textContent = count ? form.dataset.unassigned.replace(':count', count) : form.dataset.success;
            if (settings.open) await loadSettings();
        }
    }

    async function allocateHours(form) {
        const filters = content.querySelector('.class-record-filters');
        const choices = form.hasAttribute('data-evening-transfer')
            ? form.querySelectorAll('option[data-version]:checked, input[type="hidden"][data-version]')
            : form.querySelectorAll('[data-version]:checked');
        await saveDraftChange(form.action, {
            class: filters.elements.namedItem('class').value,
            academic_year: filters.elements.academic_year.value,
            program: filters.dataset.classProgram,
            name: form.elements.recipient?.value ?? form.dataset.subject,
            class_days: filters.dataset.classDays,
            hours: Number(form.elements.hours?.value ?? 1),
            slots: [...choices].map(item => ({
                id: Number(item.value), version: item.dataset.version,
            })),
        }, form.querySelector('[type="submit"]'), null, form.querySelector('[role="alert"]'), {
            form: filters, success: form.dataset.success,
        });
    }

    let draggedLesson = null;
    let selectedBinLesson = null;
    let lessonBinReached = false;
    const findLessonBin = () => content.querySelector('[data-lesson-bin]');
    function clearLessonDrag() {
        draggedLesson?.classList.remove('swap-source');
        draggedLesson = null;
        content.querySelector('.swap-over')?.classList.remove('swap-over');
    }
    content.addEventListener('dragstart', event => {
        const card = event.target.closest('[data-bin-url]');
        if (!card || saving || card.dataset.swapping || event.target.closest('[data-follow-form]')) return;
        selectEveningSubject(null);
        draggedLesson = card;
        selectedBinLesson = card;
        lessonBinReached = false;
        findLessonBin()?.classList.add('bin-active');
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('application/x-timetable-lesson', JSON.stringify({
            id: card.dataset.recordLessonId,
            url: card.dataset.binUrl,
        }));
        event.dataTransfer.setData('text/plain', card.querySelector('.class-record-lesson-heading button').textContent);
        card.classList.add('swap-source');
    });
    content.addEventListener('click', event => {
        const bin = event.target.closest('[data-lesson-bin]');
        if (bin) {
            event.preventDefault();
            const lesson = selectedBinLesson ?? draggedLesson;
            if (lesson) binLesson(lesson.dataset.recordLessonId, lesson.dataset.binUrl, lesson);
            else status.textContent = 'Select or drag a subject lesson first.';
            return;
        }
        const remove = event.target.closest('[data-bin-lesson]');
        if (remove) {
            const card = remove.closest('[data-bin-url]');
            if (card) binLesson(card.dataset.recordLessonId, card.dataset.binUrl, card);
            return;
        }
        const card = event.target.closest('[data-bin-url]');
        if (!card || event.target.closest('button, a, input, select, textarea')) return;
        selectedBinLesson = card;
        content.querySelectorAll('[data-bin-url].bin-selected').forEach(item => item.classList.remove('bin-selected'));
        card.classList.add('bin-selected');
        findLessonBin()?.classList.add('bin-active');
    });
    function swapDestination(event) {
        const card = event.target.closest('[data-subject-swap]');
        if (!card || !content.contains(draggedLesson) || card.dataset.swapping || saving) return;
        if (card.hasAttribute('data-swap-vacancy')) {
            return card.dataset.duration === draggedLesson.dataset.duration ? card : null;
        }
        if (card.dataset.duration === draggedLesson.dataset.duration &&
            card.dataset.assignmentSubject !== draggedLesson.dataset.assignmentSubject) return card;
    }
    content.addEventListener('dragover', event => {
        const lessonBin = findLessonBin();
        if (lessonBin && event.target.closest('[data-lesson-bin]')) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            lessonBin.classList.add('bin-ready');
            lessonBinReached = true;
            return;
        }
        lessonBinReached = false;
        findLessonBin()?.classList.remove('bin-ready');
        if (!draggedLesson) return;
        const card = swapDestination(event);
        const previous = content.querySelector('.swap-over');
        if (previous !== card) previous?.classList.remove('swap-over');
        if (!card) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        card.classList.add('swap-over');
    });
    // Some browsers omit drop on a small button target; dragend coordinates still identify the Bin.
    content.addEventListener('dragend', event => {
        const source = draggedLesson;
        if (!source) return;
        const lessonBin = findLessonBin();
        const endedOnBin = lessonBinReached || document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-lesson-bin]');
        if (endedOnBin) {
            draggedLesson = null;
            lessonBinReached = false;
            source.classList.remove('swap-source');
            binLesson(source.dataset.recordLessonId, source.dataset.binUrl, source);
            return;
        }
        setTimeout(() => {
            lessonBinReached = false;
            if (draggedLesson === source) clearLessonDrag();
        }, 0);
    });
    content.addEventListener('drop', event => {
        const binTarget = event.target.closest('[data-lesson-bin]');
        if (binTarget) {
            event.preventDefault();
            const transferred = event.dataTransfer.getData('application/x-timetable-lesson');
            let lessonId = draggedLesson?.dataset.recordLessonId;
            let url = draggedLesson?.dataset.binUrl;
            try {
                const lesson = JSON.parse(transferred);
                lessonId = lesson.id || lessonId;
                url = lesson.url || url;
            } catch {}
            const source = draggedLesson;
            if (source) source.classList.remove('swap-source');
            draggedLesson = null;
            binLesson(lessonId, url, source);
            return;
        }
        const target = swapDestination(event);
        if (!target) return;
        event.preventDefault();
        const source = draggedLesson;
        clearLessonDrag();
        swapLessons(source, target);
    });

    async function binLesson(lessonId, url, card) {
        if (!lessonId || !url || saving) return;
        const form = content.querySelector('.class-record-filters');
        const params = new URLSearchParams(new FormData(form));
        saving = true;
        findLessonBin()?.classList.remove('bin-ready');
        try {
            const response = await putScheduleChange(url, {
                academic_year: params.get('academic_year'), class_days: params.get('class_days'),
                class: params.get('class'), lesson: lessonId,
            });
            if (response.status !== 204) {
                const result = await response.json().catch(() => ({}));
                throw new Error(Object.values(result.errors ?? {}).flat()[0] ?? result.message ?? status.dataset.actionError);
            }
            card?.remove();
            clearLessonDrag();
            selectedBinLesson = null;
            findLessonBin()?.classList.remove('bin-active');
            recordIndex.clear();
            await load(params);
            refreshTimetable(params);
        } catch (error) {
            clearLessonDrag();
            status.textContent = error.message || status.dataset.actionError;
        } finally { saving = false; }
    }

    function exchangeSubjects(a, b) {
        const headings = [a, b].map(card => card.querySelector('.class-record-lesson-heading'));
        const names = headings.map(heading => heading.querySelector('button').textContent);
        const hours = headings.map(heading => heading.querySelector('.class-record-lesson-hours'));
        [a.dataset.assignmentSubject, b.dataset.assignmentSubject] = [b.dataset.assignmentSubject, a.dataset.assignmentSubject];
        headings.forEach((heading, index) => {
            const card = index ? b : a;
            const name = names[1 - index];
            heading.querySelector('button').textContent = name;
            card.querySelectorAll('[data-record-lesson-subject]').forEach(el => el.dataset.recordLessonSubject = name);
            if (hours[index]) headings[1 - index].append(hours[index]);
        });
    }

    async function swapLessons(source, target) {
        const form = content.querySelector('.class-record-filters');
        const params = new URLSearchParams(new FormData(form));
        const batch = beginPlacement(form, params, source);
        const isVacancy = target.hasAttribute('data-swap-vacancy');
        const lessons = [source, target].map(({dataset}) => ({
            id: dataset.recordLessonId || dataset.swapVacancy, subject: dataset.assignmentSubject || null, day: dataset.day,
        }));
        source.dataset.swapping = target.dataset.swapping = 'true';
        if (!isVacancy) exchangeSubjects(source, target);
        status.textContent = source.dataset.saving;
        try {
            const response = await putScheduleChange(source.dataset.subjectSwap, {
                academic_year: params.get('academic_year'), class_days: params.get('class_days'),
                class: params.get('class'), lessons,
            });
            if (response.status !== 204) {
                const body = await response.text();
                let result = {};
                try { result = JSON.parse(body); } catch {}
                batch.error = Object.values(result.errors ?? {}).flat()[0] || result.message ||
                    `Schedule update failed (${response.status}).`;
                throw new Error('Swap rejected');
            }
        } catch (error) {
            if (!isVacancy) exchangeSubjects(source, target);
            batch.error ||= error?.message === 'Failed to fetch'
                ? 'Could not reach the schedule server. Check your connection and try again.'
                : status.dataset.actionError;
        } finally {
            delete source.dataset.swapping;
            delete target.dataset.swapping;
            finishPlacement(batch, source);
        }
    }

    let draggedSubject = null;
    const selectedEveningSubject = () => content.querySelector('[data-evening-subject][aria-pressed="true"]');
    function selectEveningSubject(button) {
        selectedEveningSubject()?.setAttribute('aria-pressed', 'false');
        button?.setAttribute('aria-pressed', 'true');
        content.querySelectorAll('[data-evening-slot]').forEach(slot => slot.classList.toggle('ready', !!button));
    }
    content.addEventListener('dragstart', event => {
        const button = event.target.closest('[data-evening-subject]');
        if (!button || saving) return;
        draggedSubject = button;
        event.dataTransfer.effectAllowed = 'copy';
        event.dataTransfer.setData('text/plain', button.textContent.trim());
        selectEveningSubject(button);
    });
    content.addEventListener('dragover', event => {
        const slot = event.target.closest('[data-evening-slot]');
        if (!slot || !content.contains(draggedSubject) || saving) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
        slot.classList.add('over');
    });
    content.addEventListener('dragleave', event => event.target.closest('[data-catalog-slot]')?.classList.remove('over'));
    function endEveningDrag() {
        draggedSubject = null;
        selectEveningSubject(null);
        content.querySelectorAll('[data-evening-slot].over').forEach(slot => slot.classList.remove('over'));
    }
    content.addEventListener('dragend', () => {
        if (draggedSubject) endEveningDrag();
    });
    content.addEventListener('drop', event => {
        const slot = event.target.closest('[data-evening-slot]');
        if (!slot || !content.contains(draggedSubject)) return;
        event.preventDefault();
        const button = draggedSubject;
        endEveningDrag();
        placeLesson(button, slot);
    });
    content.addEventListener('click', event => {
        if (saving) return;
        const subject = event.target.closest('[data-evening-subject]');
        if (subject) {
            selectEveningSubject(selectedEveningSubject() === subject ? null : subject);
            return;
        }
        const slot = event.target.closest('[data-evening-slot]');
        const selected = selectedEveningSubject();
        if (slot && selected) {
            selectEveningSubject(null);
            placeLesson(selected, slot);
            return;
        }
        const catalogSlot = event.target.closest('[data-catalog-slot]');
        if (catalogSlot && selected) {
            selectEveningSubject(null);
            placeLesson(selected, catalogSlot);
            return;
        }
        const button = event.target.closest('[data-fill-stopped]');
        if (button) fillPeriods(button, JSON.parse(button.dataset.slots));
    });
    content.addEventListener('click', event => {
        const button = event.target.closest('[data-highlight-subject]');
        if (!button) return;

        const subjectId = button.dataset.highlightSubject;
        const active = !button.classList.contains('subject-highlight-chip-selected');
        content.querySelectorAll('[data-highlight-subject]').forEach(item => {
            const selected = active && item.dataset.highlightSubject === subjectId;
            item.classList.toggle('subject-highlight-chip-selected', selected);
            if (!item.hasAttribute('data-evening-subject')) item.setAttribute('aria-pressed', String(selected));
        });

        let firstMatch = null;
        content.querySelectorAll('.class-record-lesson[data-assignment-subject]').forEach(card => {
            const matches = active && card.dataset.assignmentSubject === subjectId;
            card.classList.toggle('subject-highlighted', matches);
            if (matches && !firstMatch) firstMatch = card;
        });
        if (firstMatch) firstMatch.scrollIntoView({
            block: 'nearest',
            inline: 'nearest',
            behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
        });
    });

    const placementBatches = new WeakMap();
    function schedulePlacementRefresh(batch) {
        clearTimeout(batch.timer);
        batch.timer = setTimeout(async () => {
            if (batch.pending) return;
            if (dialog.open && content.contains(batch.form)) {
                if (catalogDrag || draggedLesson || draggedSubject || selectedEveningSubject()) return schedulePlacementRefresh(batch);
                batch.refreshVersion = batch.version;
                await load(batch.params, null, { placement: batch });
            }
            if (batch.refreshSettings && !batch.pending && batch.refreshVersion === batch.version && settings.open) loadSettings(batch);
            if (!batch.pending && batch.refreshVersion === batch.version) refreshTimetable(batch.params);
        }, 120);
    }

    function beginPlacement(form, params, button) {
        const batch = placementBatches.get(form) ?? { form, params, pending: 0, version: 0 };
        placementBatches.set(form, batch);
        clearTimeout(batch.timer);
        if (!batch.pending) batch.error = '';
        batch.pending++;
        batch.version++;
        batch.success = button.dataset.success;
        return batch;
    }
    function finishPlacement(batch, button) {
        batch.pending--;
        if (content.contains(batch.form)) status.textContent = batch.error || (batch.pending ? button.dataset.saving : batch.success);
        if (!batch.pending) schedulePlacementRefresh(batch);
    }

    async function placeLesson(button, slot, replacement = null) {
        const catalog = button.hasAttribute('data-catalog-subject');
        if (saving || !(catalog ? settingsContent : content).contains(button) || !content.contains(slot)) return;
        const form = content.querySelector('.class-record-filters');
        const params = new URLSearchParams(new FormData(form));
        const total = content.querySelector('[data-week-minutes]');
        const duration = Number((replacement ?? slot).dataset.duration);
        const batch = beginPlacement(form, params, button);
        const preview = document.createElement('article');
        preview.className = 'class-record-lesson';
        preview.style.gridArea = slot.style.gridArea;
        const details = document.createElement('div');
        details.className = 'class-record-lesson-details';
        const name = document.createElement('strong');
        name.textContent = button.dataset.catalogSubject ?? button.dataset.name;
        const room = document.createElement('small');
        room.className = 'text-secondary d-block';
        room.textContent = button.dataset.saving;
        details.append(name, room);
        preview.append(details);
        slot.replaceWith(preview);

        // Apply deltas so a failed save only rolls back its own day.
        function updateMinutes(delta) {
            if (catalog) return;
            const minutes = Number(button.dataset.minutes) + delta;
            const weekly = Number(total.dataset.weekMinutes) + delta;
            button.dataset.minutes = minutes;
            total.dataset.weekMinutes = weekly;
            button.closest('li').hidden = minutes >= Number(button.dataset.target);
            button.querySelector('strong').textContent = minutes ? `${minutes / 60} h` : '';
            total.textContent = total.dataset.target === undefined
                ? `${weekly / 60} h` : `${weekly / 60}/${total.dataset.target / 60} h`;
        }
        updateMinutes(duration);
        try {
            const response = await putScheduleChange(replacement ? replacement.form.action : button.dataset.url, {
                academic_year: params.get('academic_year'), class_days: params.get('class_days'),
                class: params.get('class'),
                ...(replacement ? {
                    program: button.dataset.program, name: button.dataset.catalogSubject, hours: duration / 60,
                    slots: [{ id: Number(replacement.value), version: replacement.dataset.version }],
                } : catalog ? { program: button.dataset.program, name: button.dataset.catalogSubject, slot: Number(slot.dataset.catalogSlot) }
                    : { subject: button.dataset.eveningSubject, slots: [Number(slot.dataset.eveningSlot)] }),
            });
            if (response.status !== 204) {
                const result = await response.json();
                batch.error = Object.values(result.errors ?? {}).flat()[0] || status.dataset.actionError;
                throw new Error('Placement rejected');
            }
            room.textContent = slot.dataset.room || button.dataset.success;
            batch.refreshSettings = true;
        } catch {
            preview.replaceWith(slot);
            updateMinutes(-duration);
            batch.error ||= status.dataset.actionError;
        } finally {
            finishPlacement(batch, button);
        }
    }

    async function fillPeriods(button, slots) {
        if (saving) return;
        const filters = content.querySelector('.class-record-filters').elements;
        const saved = await saveDraftChange(button.dataset.url, {
            academic_year: filters.academic_year.value,
            class_days: filters.class_days.value,
            class: filters.namedItem('class').value,
            subject: button.dataset.fillStopped,
            slots,
        }, button);
        if (!saved) return;
        if (!status.textContent) status.textContent = button.dataset.success;
        if (settings.open) await loadSettings();
    }

    function putScheduleChange(url, payload) {
        recordIndex.clear();
        return fetch(url, {
            method: 'PUT',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify(payload),
        });
    }

    async function saveDraftChange(url, payload, control, focusSelector, feedback = status, hours = null) {
        if (saving) return;
        const filters = content.querySelector('.class-record-filters');
        saving = true;
        control.disabled = true;
        feedback.textContent = '';
        try {
            const response = await putScheduleChange(url, payload);
            if (!response.ok) {
                const result = await response.json();
                feedback.textContent = Object.values(result.errors ?? {}).flat()[0] ?? status.dataset.actionError;
                return;
            }
            if (filters.isConnected) {
                const params = new URLSearchParams(new FormData(filters));
                refreshTimetable(params);
                if (dialog.open) {
                    await Promise.all([
                        load(params, null, { hours }),
                        hours && settings.open && loadSettings(null, true),
                    ]);
                    if (focusSelector) content.querySelector(focusSelector)?.focus({ preventScroll: true });
                }
            }
            return response;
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
        if (form.matches('[data-allocate-hours], [data-evening-hours], [data-evening-transfer]')) return allocateHours(form);
        if (form.matches('[data-remove-class-subject]')) return removeClassSubject(form);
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
                (control ?? content.querySelector('.class-record-filters [data-class-search]'))?.focus();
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
        const selected = content.querySelector('.class-record-filters [name="class"]');
        const selectedLabel = content.querySelector('.class-record-filters [data-class-search]')?.value ?? '';
        resetForm.elements.namedItem('class').value = selected.value;
        resetForm.elements.academic_year.value = content.querySelector('[name="academic_year"]').value;
        resetForm.querySelector('[data-class-reset-label]').textContent =
            `${selectedLabel} · ${resetForm.elements.academic_year.value}`;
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
            form.elements.records_class.value = content.querySelector('.class-record-filters [name="class"]')?.value ?? '';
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
        if (settings.open) settings.close();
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
