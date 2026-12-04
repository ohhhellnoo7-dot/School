(() => {
    const regions = Array.from(document.querySelectorAll('[data-expense-live]'), region => region.dataset.expenseLive);
    const sidebar = document.querySelector('[data-expense-live-count="sidebar"]');
    let liveUrl = regions.length ? window.location.href : sidebar?.dataset.expenseLiveUrl;
    if (!liveUrl) return;
    let timer;
    let pending = false;
    let failures = 0;
    let stopped = false;

    function schedule() {
        clearTimeout(timer);
        if (document.hidden || stopped) return;
        const interval = regions.length ? 2000 : 3000;
        const delay = Math.min(interval * 2 ** failures, 15000) + Math.random() * 250;
        timer = setTimeout(refresh, delay);
    }

    function updateCount(badge, count, label) {
        const kind = badge.dataset.expenseLiveCount;
        badge.hidden = count === 0;
        if (kind === 'sidebar') {
            badge.toggleAttribute('data-pending-advance-count', count > 0);
            badge.lastChild.nodeValue = String(count);
        } else if (kind === 'modal') {
            badge.textContent = label;
        } else {
            badge.textContent = String(count);
            badge.setAttribute('aria-label', label);
        }
    }

    async function refresh() {
        if (pending || stopped || document.hidden) return;
        clearTimeout(timer);
        pending = true;
        const requestUrl = liveUrl;
        const request = new AbortController();
        const timeout = setTimeout(() => request.abort(), 12000);
        try {
            const response = await fetch(requestUrl, {
                signal: request.signal,
                cache: 'no-store',
                headers: {Accept: 'application/json', 'X-Expense-Live': regions.length ? '1' : 'count'},
            });
            if (response.redirected || response.status === 401 || response.status === 403) {
                stopped = true;
                return;
            }
            if (!response.ok) throw new Error('Could not update expenses.');

            const {html, pendingCount, pendingLabel} = await response.json();
            if (requestUrl !== liveUrl) return;
            const documentUpdate = html ? new DOMParser().parseFromString(html, 'text/html') : null;
            for (const region of regions) {
                const selector = `[data-expense-live="${region}"]`;
                const current = document.querySelector(selector);
                const next = documentUpdate?.querySelector(selector);
                if (!current || !next || current.innerHTML === next.innerHTML) continue;
                const focused = current.contains(document.activeElement) ? document.activeElement : null;
                if (focused && region !== 'queue' && !region.startsWith('cash-')) continue;
                const nextFocus = focused && Array.from(next.querySelectorAll('a[href], form[action] button:not(:disabled), #cash-report-month'))
                    .find(control => (control.id === 'cash-report-month' && control.id === focused.id)
                        || (control.matches('button') && focused.matches('button') && control.form?.action === focused.form?.action)
                        || (control.matches('a[href]') && control.href === focused.href)
                        || (control.dataset.reportMonthStep && control.dataset.reportMonthStep === focused.dataset.reportMonthStep)
                        || (control.matches('.reports-expense-view') && focused.matches('.reports-expense-view'))
                        || (control.hasAttribute('data-expense-live-open-payroll') && focused.hasAttribute('data-expense-live-withdrawal'))
                        || (control.hasAttribute('data-expense-live-withdrawal') && focused.hasAttribute('data-expense-live-hide-withdrawal')));
                const scrollLeft = current.querySelector('.table-responsive')?.scrollLeft ?? 0;
                current.replaceWith(next);
                const table = next.querySelector('.table-responsive');
                if (table) table.scrollLeft = scrollLeft;
                nextFocus?.focus({preventScroll: true});
            }
            for (const badge of document.querySelectorAll('[data-expense-live-count]')) {
                updateCount(badge, pendingCount, pendingLabel);
            }
            if (regions.includes('cash-USD') && requestUrl !== window.location.href) {
                window.history.replaceState(window.history.state, '', requestUrl);
                const month = new URL(requestUrl).searchParams.get('month') ?? '';
                for (const input of document.querySelectorAll('[data-report-month-filter]')) {
                    input.value = month;
                    input.disabled = !month;
                }
            }
            failures = 0;
        } catch {
            failures = Math.min(failures + 1, 3);
        } finally {
            clearTimeout(timeout);
            pending = false;
            if (requestUrl !== liveUrl && !stopped && !document.hidden) refresh();
            else schedule();
        }
    }

    document.addEventListener('click', event => {
        const link = event.target.closest('a[data-expense-live-withdrawal], a[data-expense-live-hide-withdrawal], a[data-report-month-step]');
        if (!link || stopped || event.defaultPrevented || event.button !== 0
            || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

        event.preventDefault();
        liveUrl = link.href;
        refresh();
    });

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('[data-report-month-form]') || stopped || event.defaultPrevented) return;

        event.preventDefault();
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form)).toString();
        liveUrl = url.href;
        refresh();
    });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) clearTimeout(timer);
        else refresh();
    });
    document.getElementById('employee-advance-modal')?.addEventListener('shown.bs.modal', refresh);
    window.addEventListener('focus', refresh);
    window.addEventListener('pageshow', event => {
        if (event.persisted) refresh();
    });
    refresh();
})();
