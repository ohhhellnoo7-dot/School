(() => {
    const dialog = document.getElementById('class-records-dialog');
    if (!dialog) return;
    const workspace = dialog.closest('.timetable-workspace');
    const content = dialog.querySelector('[data-record-content]');
    const status = dialog.querySelector('[data-record-status]');
    const header = dialog.querySelector(':scope > header');
    const resetButton = dialog.querySelector('[data-open-class-reset]');
    const resetForm = dialog.querySelector('[data-class-reset-form]');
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
        resetForm.hidden = true;
        resetForm.reset();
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
        resetForm.querySelector('[data-class-reset-label]').textContent = selected.selectedOptions[0].textContent;
        actions.open = false;
        resetForm.hidden = false;
        moveDialog();
        resetForm.elements.password.focus();
    });
    resetForm.querySelector('[data-cancel-class-reset]').addEventListener('click', () => {
        resetForm.reset();
        resetForm.hidden = true;
        actions.querySelector('summary').focus();
    });
    actions.addEventListener('click', event => {
        if (event.target.closest('[data-bs-toggle="modal"]')) dialog.close();
    });
    dialog.addEventListener('close', () => {
        pending?.abort();
        actions.open = false;
        resetForm.reset();
        resetForm.hidden = true;
        if (drag && header.hasPointerCapture(drag.id)) header.releasePointerCapture(drag.id);
        offsetX = 0;
        offsetY = 0;
        dialog.style.translate = '';
    });
})();
