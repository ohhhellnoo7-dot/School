const homeroomDialog = document.querySelector('#homeroom-manager');

if (homeroomDialog) {
    const toggle = document.querySelector('#accounts-homeroom');
    const trigger = toggle.closest('[data-account-homeroom-filter]');
    const content = homeroomDialog.querySelector('[data-homeroom-content]');
    const status = homeroomDialog.querySelector('[role="status"]');
    let currentUrl = homeroomDialog.dataset.url;
    let pendingLoad;
    let saving = false;

    function showStatus(message, error = false) {
        status.textContent = message;
        status.toggleAttribute('data-error', error);
    }

    async function loadManager(url, message = '') {
        pendingLoad?.abort();
        const controller = new AbortController();
        pendingLoad = controller;
        showStatus('Loading homeroom teachers…');
        try {
            const response = await fetch(url, { signal: controller.signal, cache: 'no-store' });
            if (!response.ok || response.redirected) throw new Error('Could not load homeroom teachers.');
            const html = await response.text();
            if (controller.signal.aborted) return;
            currentUrl = url;
            content.innerHTML = html;
            homeroomDialog.scrollTop = 0;
            showStatus(message);
        } catch (error) {
            if (!controller.signal.aborted) {
                showStatus(message ? `${message} Close and reopen the manager to see the updated list.` : error.message, true);
                if (message) content.replaceChildren();
            }
        }
    }

    function openManager() {
        if (homeroomDialog.open) return;
        homeroomDialog.showModal();
        loadManager(currentUrl);
    }

    trigger.addEventListener('dblclick', event => {
        event.preventDefault();
        openManager();
    });
    toggle.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.shiftKey) {
            event.preventDefault();
            openManager();
        }
    });

    content.addEventListener('click', event => {
        const link = event.target.closest('a');
        if (!link) return;
        event.preventDefault();
        if (!saving) loadManager(link.href);
    });

    content.addEventListener('change', event => {
        if (event.target.name !== 'sessions_to_swap') return;
        const sessionCount = event.target.value;
        const options = event.target.form.elements.namedItem('target');
        options.value = '';
        let eligible = false;
        options.querySelectorAll('[data-swap-sessions]').forEach(option => {
            option.hidden = option.disabled = option.dataset.swapSessions !== sessionCount;
            eligible ||= !option.disabled;
        });
        options.querySelector('[data-homeroom-target-placeholder]').textContent = eligible
            ? 'Choose another class taught by this teacher'
            : `No eligible classes for ${sessionCount} ${sessionCount === '1' ? 'session' : 'sessions'}`;

        const details = event.target.closest('[data-homeroom-teacher-details]');
        details.querySelector('[data-homeroom-session-label]').textContent = sessionCount === '1' ? '· 1 session' : '· 2 sessions';
        let visible = false;
        details.querySelectorAll('[data-teaching-sessions]').forEach(row => {
            row.hidden = row.dataset.teachingSessions !== sessionCount;
            visible ||= !row.hidden;
        });
        const empty = details.querySelector('[data-homeroom-no-matches]');
        if (empty) empty.hidden = visible;
    });

    content.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving) return;
        const form = event.target;
        // The hidden action field shadows the form.action property on mutation forms.
        const endpoint = new URL(form.getAttribute('action'), document.baseURI);
        const fields = new FormData(form);
        if (event.submitter?.name) fields.set(event.submitter.name, event.submitter.value);
        if (form.method === 'get') {
            endpoint.search = new URLSearchParams(fields).toString();
            loadManager(endpoint.href);
            return;
        }
        if (form.dataset.homeroomConfirm && !confirm(form.dataset.homeroomConfirm)) return;
        pendingLoad?.abort();
        const submit = event.submitter;
        if (submit) submit.disabled = true;
        saving = true;
        showStatus('Saving assignment…');
        try {
            const response = await fetch(endpoint.href, {
                method: 'POST',
                body: fields,
                headers: { Accept: 'application/json' },
            });
            if (response.redirected || response.status === 419) throw new Error('Your session expired. Reload User Accounts and try again.');
            const data = await response.json().catch(() => null);
            if (!response.ok || !data?.message) {
                throw new Error(data?.errors ? Object.values(data.errors).flat().join(' ') : data?.message || 'Could not save the homeroom assignment.');
            }
            toggle.form.dispatchEvent(new Event('homeroom-updated'));
            const next = new URL(currentUrl);
            if (fields.get('action') === 'assign') {
                next.searchParams.delete('vacancy');
                if (next.searchParams.get('view') !== 'classes') {
                    next.searchParams.set('teacher', fields.get('teacher_id'));
                }
            }
            await loadManager(next.href, data.message);
        } catch (error) {
            showStatus(error.message || 'Could not save the homeroom assignment.', true);
        } finally {
            saving = false;
            if (submit) submit.disabled = false;
        }
    });

    if (homeroomDialog.hasAttribute('data-open-on-load')) openManager();
}
