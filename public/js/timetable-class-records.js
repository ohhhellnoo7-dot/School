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
    let drag;
    let offsetX = 0;
    let offsetY = 0;

    function moveDialog(deltaX = 0, deltaY = 0) {
        const bounds = dialog.getBoundingClientRect();
        const viewport = document.documentElement;
        offsetX += Math.max(-bounds.left, Math.min(deltaX, viewport.clientWidth - bounds.right));
        offsetY += Math.max(-bounds.top, Math.min(deltaY, viewport.clientHeight - bounds.bottom));
        dialog.style.translate = `${offsetX}px ${offsetY}px`;
    }

    header.addEventListener('pointerdown', event => {
        if (!event.isPrimary || event.button !== 0 || event.target.closest('button, a, details')) return;
        drag = { id: event.pointerId, x: event.clientX, y: event.clientY };
        header.setPointerCapture(drag.id);
        header.classList.add('is-dragging');
        event.preventDefault();
    });
    header.addEventListener('pointermove', event => {
        if (drag?.id !== event.pointerId) return;
        moveDialog(event.clientX - drag.x, event.clientY - drag.y);
        drag.x = event.clientX;
        drag.y = event.clientY;
    });
    header.addEventListener('lostpointercapture', () => {
        drag = null;
        header.classList.remove('is-dragging');
    });
    window.addEventListener('resize', () => {
        if (dialog.open) moveDialog();
    });

    async function load(params, changedField) {
        pending?.abort();
        resetButton().disabled = true;
        actions.querySelector('[data-restore-selected-class]').hidden = true;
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
            const batch = content.querySelector('.class-record-filters').dataset.restoreBatch;
            const restore = actions.querySelector('[data-restore-selected-class]');
            restore.elements.batch.value = batch ?? '';
            restore.hidden = !batch;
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
        content.replaceChildren();
        dialog.showModal();
        load(new URLSearchParams({ academic_year: opener.dataset.year, class: opener.dataset.class, classroom: opener.dataset.room }));
    });

    content.addEventListener('change', event => {
        if (event.target.matches('[data-draft-subject]')) {
            saveDraftSubject(event.target);
            return;
        }
        if (!event.target.matches('.class-record-filters select')) return;
        load(new URLSearchParams(new FormData(event.target.form)), event.target);
    });
    async function saveDraftSubject(select) {
        const slot = select.closest('[data-draft-slot]').dataset.draftSlot;
        await saveDraftChange(select.closest('[data-draft-url]').dataset.draftUrl,
            { slot, subject_id: select.value || null }, select,
            `[data-draft-slot="${CSS.escape(slot)}"] summary`);
        select.selectedIndex = Math.max(0, [...select.options].findIndex(option => option.defaultSelected));
    }

    async function saveDraftChange(url, payload, control, focusSelector) {
        if (saving) return;
        const filters = content.querySelector('.class-record-filters');
        saving = true;
        control.disabled = true;
        status.textContent = '';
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
                status.textContent = Object.values(result.errors ?? {}).flat()[0] ?? status.dataset.actionError;
                return;
            }
            if (dialog.open && filters.isConnected) {
                await load(new URLSearchParams(new FormData(filters)));
                content.querySelector(focusSelector)?.focus({ preventScroll: true });
            }
        } catch {
            status.textContent = status.dataset.actionError;
        } finally {
            saving = false;
            control.disabled = false;
        }
    }
    content.addEventListener('submit', event => {
        event.preventDefault();
        const form = event.target;
        if (!form.matches('[data-draft-transfer]')) return;
        const recipient = form.closest('[data-transfer-subject]').dataset.transferSubject;
        const option = form.elements.donor.selectedOptions[0];
        saveDraftChange(form.action, {
            recipient, donor: option.dataset.donor ?? option.value, slot: option.dataset.slot ?? null,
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
            workspace.querySelector('#timetable-schedule')?.dispatchEvent(new CustomEvent('teacher-replacement-refresh', {
                detail: { resolve() {} },
            }));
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
        pending?.abort();
        actions.open = false;
        if (drag && header.hasPointerCapture(drag.id)) header.releasePointerCapture(drag.id);
        offsetX = 0;
        offsetY = 0;
        dialog.style.translate = '';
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
