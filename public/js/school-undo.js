(() => {
    const trigger = document.getElementById('school-undo');
    const dialog = document.getElementById('undo-dialog');
    const cancel = dialog.querySelector('#undo-cancel');
    const ok = dialog.querySelector('#undo-ok');
    const progress = dialog.querySelector('#undo-progress');
    const headers = {Accept: 'application/json'};
    let step, lookup;
    const locked = () => ['validating', 'restoring', 'success'].includes(dialog.dataset.state);

    for (const petal of dialog.querySelectorAll('.ud-petal')) {
        petal.style.setProperty('--duration', (6 + Math.random() * 6) + 's');
        petal.style.animationDelay = -Math.random() * 12 + 's';
    }

    function show(state, title, message) {
        dialog.dataset.state = state;
        dialog.querySelector('#undo-title').textContent = title;
        dialog.querySelector('#undo-message').textContent = message;
        dialog.querySelector('#undo-detail').hidden = state !== 'confirm';
        cancel.hidden = locked();
        cancel.textContent = ['error', 'empty'].includes(state) ? 'Close' : 'Cancel';
        ok.hidden = !['error', 'confirm'].includes(state);
        ok.textContent = state === 'error' ? 'Retry' : 'Confirm undo';
        progress.hidden = !locked();
        const index = ['validating', 'restoring', 'success'].indexOf(state);
        progress.querySelectorAll('li').forEach((item, i) => {
            item.classList.toggle('done', i < index);
            if (i === index) item.setAttribute('aria-current', 'step');
            else item.removeAttribute('aria-current');
        });
        progress.querySelector('[role=status]').textContent =
            progress.querySelector('[aria-current]')?.textContent || '';
        if (!dialog.open) dialog.showModal();
        if (!cancel.hidden) cancel.focus({preventScroll: true});
    }

    async function latest(signal) {
        const response = await fetch(dialog.dataset.latest, {headers, cache: 'no-store', signal});
        if (!response.ok) throw new Error();
        return (await response.json()).step;
    }

    async function review() {
        trigger.disabled = true;
        step = null;
        const controller = new AbortController();
        lookup = controller;
        show('checking', 'Checking your last save...', 'Looking for the most recent change.');
        try {
            const current = await latest(controller.signal);
            if (controller.signal.aborted || !dialog.open) return;
            if (!current) return show('empty', 'Nothing to undo', 'No saved changes available to undo.');
            step = current;
            dialog.querySelector('#undo-label').textContent = step.label;
            dialog.querySelector('#undo-date').textContent = step.created_at;
            show('confirm', 'Undo last change?', 'Your previous saved data will be restored.');
        } catch {
            if (!controller.signal.aborted && dialog.open) {
                show('error', 'Unable to check your last save', 'Check your connection and try again.');
            }
        }
    }

    dialog.addEventListener('cancel', event => {
        if (locked()) event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        lookup?.abort();
        step = null;
        trigger.disabled = false;
        trigger.focus();
    });
    cancel.addEventListener('click', () => { if (!locked()) dialog.close(); });
    trigger.addEventListener('click', review);

    ok.addEventListener('click', async () => {
        // Reopen review even after an ambiguous network failure. Never replay a POST.
        if (dialog.dataset.state === 'error') return review();
        if (dialog.dataset.state !== 'confirm' || !step) return;
        const loading = ['Restoring your changes...', 'Please wait while we restore your previous records.'];
        show('validating', ...loading);
        try {
            const current = await latest();
            if (current?.id !== step.id) {
                return show('error', 'A newer save was detected', 'Nothing was restored. Retry to review the latest save.');
            }
            show('restoring', ...loading);
            const response = await fetch(dialog.dataset.restore, {
                method: 'POST',
                headers: {...headers, 'X-CSRF-TOKEN': dialog.dataset.token, 'Content-Type': 'application/json'},
                body: JSON.stringify({step: step.id})
            });
            if (response.status === 419 || response.status === 401) {
                return show('error', 'Session expired', 'Refresh the page and sign in again.');
            }
            const result = await response.json();
            if (!response.ok || result.restored !== true) {
                return show('error', 'Unable to undo', result.errors?.undo?.[0] ||
                    (response.status === 409 && result.message) || 'Could not undo this change.');
            }
        } catch {
            return show('error', 'Unable to confirm undo', dialog.dataset.state === 'validating'
                ? 'Could not check the latest change. Check your connection and retry.'
                : 'The connection was interrupted. Check your records before trying again.');
        }
        const panel = document.querySelector('#dashboard-content, #promotion');
        if (panel?.refreshAfterUndo) {
            show('restoring', 'Records restored', 'Updating the displayed records...');
            if (!await panel.refreshAfterUndo()) {
                return show('empty', 'Records restored', panel.id === 'promotion'
                    ? 'Select the program again to load the restored students.'
                    : 'The dashboard could not update. Finish any edits and click Refresh to see the restored records.');
            }
        }
        show('success', 'Successfully restored!', 'Your previous records have been restored successfully.');
        setTimeout(() => {
            dialog.dataset.leaving = 'true';
            setTimeout(() => {
                if (!panel?.refreshAfterUndo) return location.reload();
                dialog.close();
                delete dialog.dataset.leaving;
            }, 250);
        }, 1300);
    });
})();
