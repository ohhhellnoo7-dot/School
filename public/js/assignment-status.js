(() => {
    const link = document.querySelector('[data-assignment-status]');
    if (!link) return;
    let pending;

    function showUnread(count) {
        let badge = link.querySelector('[data-assignment-count]');
        if (!count) return badge?.remove();
        if (!badge) {
            badge = document.createElement('span');
            badge.className = 'ms-auto badge rounded-pill bg-danger text-white';
            badge.dataset.assignmentCount = '';
            badge.setAttribute('aria-live', 'polite');
            link.append(badge);
        }
        if (badge.textContent !== String(count)) {
            badge.textContent = count;
            badge.setAttribute('aria-label', count + ' unread assignments');
        }
    }

    async function sync() {
        if (document.hidden || pending) return;
        const inbox = document.querySelector('[data-assignment-profiles]');
        const url = new URL(link.dataset.assignmentStatus);
        if (inbox) url.searchParams.set('version', inbox.dataset.version || 'initial');
        const controller = new AbortController();
        pending = controller;
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(url, {
                headers: {Accept: 'application/json'}, cache: 'no-store', signal: controller.signal
            });
            if (!response.ok || response.redirected) return;
            const data = await response.json();
            if (controller.signal.aborted || document.hidden || inbox !== document.querySelector('[data-assignment-profiles]')) return;
            showUnread(data.unread);
            const upcoming = document.querySelector('[data-assignment-upcoming]');
            if (upcoming) upcoming.textContent = data.upcoming;
            if (inbox && typeof data.html === 'string') {
                if (document.getElementById('study-exit-dialog')?.open) return;
                // Replacing a file input would discard a student's chosen file.
                if ([...inbox.querySelectorAll('input[type=file]')].some(input => input.files.length)) return;
                const collapsed = new Set([...inbox.querySelectorAll('.aw-profile:not([open])')].map(item => item.dataset.teacher));
                const focused = document.activeElement?.closest('.aw-profile')?.dataset.teacher;
                inbox.innerHTML = data.html;
                inbox.dataset.version = data.version;
                inbox.querySelectorAll('.aw-profile').forEach(profile => {
                    if (collapsed.has(profile.dataset.teacher) && !profile.querySelector('summary').hidden) profile.open = false;
                    if (profile.dataset.teacher === focused) profile.querySelector('summary').focus({preventScroll: true});
                });
                inbox.dispatchEvent(new Event('assignment-profiles-updated'));
            }
        } catch {
            // Keep the last successful counts during a temporary connection failure.
        } finally {
            clearTimeout(timeout);
            pending = null;
        }
    }

    document.addEventListener('assignments-read', () => pending?.abort());
    document.addEventListener('visibilitychange', sync);
    document.addEventListener('portal-page-changed', sync);
    window.addEventListener('pageshow', event => { if (event.persisted) sync(); });
    window.addEventListener('focus', sync);
    setInterval(sync, 4000);
})();
