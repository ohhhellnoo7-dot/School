(() => {
    let pending = false;

    async function refresh() {
        if (pending || document.hidden) return;
        const notices = document.querySelector('[data-school-day-off-announcements]');
        if (!notices) return;

        pending = true;
        try {
            const response = await fetch(notices.dataset.schoolDayOffAnnouncements, {
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok || response.redirected) return;
            const fragment = document.createElement('template');
            fragment.innerHTML = (await response.text()).trim();
            if (notices.innerHTML.trim() !== fragment.innerHTML) notices.replaceChildren(fragment.content);
        } catch {
            // Keep the last loaded announcements and retry on the next refresh.
        } finally {
            pending = false;
        }
    }

    window.setInterval(refresh, 30000);
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('storage', event => {
        if (event.key === 'school-day-off-changed') refresh();
    });
    document.addEventListener('school-day-off-changed', refresh);
})();
