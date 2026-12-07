(() => {
    const pending = new WeakSet();

    async function refreshNotices(notices) {
        if (pending.has(notices)) return;

        pending.add(notices);
        try {
            const url = notices.dataset.schoolDayOffAnnouncements ?? notices.dataset.tuitionAnnouncements;
            const response = await fetch(url, {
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
            pending.delete(notices);
        }
    }

    function refresh() {
        if (document.hidden) return;
        document.querySelectorAll('[data-school-day-off-announcements], [data-tuition-announcements]').forEach(refreshNotices);
    }

    window.setInterval(refresh, 30000);
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('storage', event => {
        if (event.key === 'school-day-off-changed') refresh();
    });
    document.addEventListener('school-day-off-changed', refresh);
})();
