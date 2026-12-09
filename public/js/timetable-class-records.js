(() => {
    const dialog = document.getElementById('class-records-dialog');
    if (!dialog) return;
    const workspace = dialog.closest('.timetable-workspace');
    const content = dialog.querySelector('[data-record-content]');
    const status = dialog.querySelector('[data-record-status]');
    const header = dialog.querySelector(':scope > header');
    const resetButton = dialog.querySelector('[data-open-class-reset]');
    const classReset = workspace.querySelector('#timetable-class-reset');
    const bulkReset = workspace.querySelector('#timetable-reset-modal');
    const resetForm = classReset.querySelector('form');
    let pending;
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
        resetButton.disabled = true;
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
            resetButton.disabled = !content.querySelector('select[name="class"]')?.value;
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
        if (!event.target.matches('select')) return;
        load(new URLSearchParams(new FormData(event.target.form)), event.target);
    });
    content.addEventListener('submit', event => event.preventDefault());
    const actions = dialog.querySelector('.timetable-calendar-actions');
    resetButton.addEventListener('click', () => {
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
        confirmation.querySelectorAll('[data-close-schedule-reset]').forEach(button => {
            button.addEventListener('click', () => confirmation.close());
        });
        confirmation.addEventListener('close', () => {
            form.reset();
            revealPassword(false);
            confirmation.removeAttribute('data-reset-completed');
            confirmation.setAttribute('aria-labelledby', `${confirmation.id}-title`);
            confirmation.querySelectorAll('[data-reset-prompt]').forEach(section => section.hidden = false);
            confirmation.querySelectorAll('[data-reset-result]').forEach(section => section.hidden = true);
            if (dialog.open) actions.querySelector('summary').focus();
        });
    }
    actions.addEventListener('click', event => {
        if (event.target.closest('[data-bs-toggle="modal"]')) dialog.close();
    });
    actions.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('[data-restore-from-records]')) return;
        form.elements.records_class.value = content.querySelector('select[name="class"]')?.value ?? '';
        form.elements.records_year.value = content.querySelector('[name="academic_year"]')?.value ?? '';
    });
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
        completed.setAttribute('aria-labelledby', `${completed.id}-completed-title`);
        completed.showModal();
    }
})();
