(() => {
    const initialized = 'homeroomNavigationInitialized';
    if (document.documentElement.dataset[initialized]) return;
    document.documentElement.dataset[initialized] = 'true';

    let pending;
    document.addEventListener('click', async (event) => {
        const link = event.target.closest('[data-homeroom-switch]');
        const page = link?.closest('[data-homeroom-page]');
        if (!page || event.defaultPrevented || event.button !== 0
            || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

        event.preventDefault();
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const status = page.querySelector('[data-homeroom-status]');
        status.hidden = false;
        status.textContent = page.dataset.loading;
        page.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(link.href, {
                signal: request.signal,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!response.ok || response.redirected) throw new Error('Roster request failed');
            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const nextPage = template.content.querySelector('[data-homeroom-page]');
            if (!nextPage) throw new Error('Roster content is missing');
            if (request.signal.aborted || !page.isConnected) return;

            page.replaceWith(nextPage);
            history.replaceState(history.state, '', link.href);
            const activeSwitch = nextPage.querySelector('.homeroom-sessions [aria-current="true"]');
            activeSwitch?.focus({ preventScroll: true });
            nextPage.querySelector('#homeroom-roster')?.scrollIntoView({ block: 'nearest' });
        } catch {
            if (!request.signal.aborted) status.textContent = page.dataset.error;
        } finally {
            if (pending === request) {
                pending = null;
                page.removeAttribute('aria-busy');
            }
        }
    });
})();
