const initializeDirectorySearch = () => {
    const search = document.querySelector('section.directory-panel input[name="search"]');
    const form = search?.closest('form');
    const panel = form?.closest('section.panel');
    if (!panel || form.hasAttribute('data-directory-search-ready')) return;
    form.setAttribute('data-directory-search-ready', '');
    const liveFilters = form.hasAttribute('data-live-filters');
    let timer;
    let controller;
    let version = 0;
    const status = document.createElement('div');
    status.className = 'small text-secondary px-4 pb-2';
    status.setAttribute('role', 'status');
    form.after(status);
    const refresh = (delay = 0) => {
        clearTimeout(timer);
        controller?.abort();
        const current = ++version;
        if (liveFilters && !form.checkValidity()) {
            status.textContent = 'Select a valid attendance date to update the results.';
            return;
        }
        timer = setTimeout(async () => {
            if (!panel.isConnected) return;
            controller = new AbortController();
            const url = new URL(form.action || location.href);
            url.search = new URLSearchParams(new FormData(form)).toString();
            url.searchParams.delete('page');
            status.textContent = liveFilters ? 'Updating results...' : 'Searching...';
            try {
                const response = await fetch(url, { signal: controller.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!response.ok || response.redirected) throw new Error('Search failed');
                const html = new DOMParser().parseFromString(await response.text(), 'text/html');
                if (current !== version || !panel.isConnected) return;
                const next = html.querySelector('section.directory-panel');
                for (const selector of ['.panel-header', '.table-responsive', ':scope > .p-3']) {
                    const replacement = next?.querySelector(selector);
                    const existing = panel.querySelector(selector);
                    if (!replacement || !existing) throw new Error('Missing results');
                    existing.replaceWith(replacement);
                }
                const accountSummary = panel.closest('.user-accounts')?.querySelector('.accounts-summary');
                const nextAccounts = html.querySelector('.user-accounts .accounts-summary');
                if (accountSummary && nextAccounts) accountSummary.replaceWith(nextAccounts);
                // Student attendance totals must follow the same live search as the roster.
                const summary = document.querySelector('.students-page .attendance-summary');
                const nextSummary = html.querySelector('.students-page .attendance-summary');
                if (summary && nextSummary) {
                    summary.replaceWith(nextSummary);
                    document.dispatchEvent(new Event('student-attendance-summary-replaced'));
                }
                panel.querySelectorAll('[data-attendance-count]').forEach(count => {
                    const replacement = next.querySelector(`[data-attendance-count="${count.dataset.attendanceCount}"]`);
                    if (replacement) {
                        count.dataset.count = replacement.dataset.count;
                        count.textContent = replacement.textContent;
                    }
                });
                panel.querySelectorAll('form[data-confirm]').forEach(deleteForm => {
                    deleteForm.addEventListener('submit', event => {
                        if (!confirm(deleteForm.dataset.confirm)) event.preventDefault();
                    });
                });
                history.replaceState(history.state, '', url);
                status.textContent = '';
            } catch (error) {
                if (current === version && error.name !== 'AbortError') {
                    status.textContent = liveFilters
                        ? 'Results could not load. Change a filter or press Enter in search to try again.'
                        : 'Search could not load. Use the filter button to try again.';
                }
            }
        }, delay);
    };
    search.addEventListener('input', () => refresh(300));
    const pageSize = form.querySelector('[data-account-page-size]');
    if (pageSize) {
        panel.addEventListener('change', event => {
            if (event.target.matches('[data-account-page-limit]')) {
                pageSize.value = event.target.value;
                refresh();
                return;
            }
            if (!event.target.matches('[data-account-select], [data-account-select-all]')) return;

            const selectAll = panel.querySelector('[data-account-select-all]');
            const choices = [...panel.querySelectorAll('[data-account-select]')];
            if (event.target === selectAll) choices.forEach(choice => { choice.checked = selectAll.checked; });
            const selected = choices.filter(choice => choice.checked).length;
            selectAll.checked = choices.length > 0 && selected === choices.length;
            selectAll.indeterminate = selected > 0 && selected < choices.length;
            const count = panel.querySelector('[data-account-selection-count]');
            count.hidden = selected === 0;
            count.textContent = count.dataset.label.replace(':count', selected);
        });
    }
    if (liveFilters) {
        const accountProgramFilter = form.querySelector('[data-account-program-filter]');
        if (accountProgramFilter) {
            const homeroomFilter = form.querySelector('[data-account-homeroom-filter]');
            const homeroom = form.elements.namedItem('homeroom');
            const role = form.elements.namedItem('filter');
            const program = form.elements.namedItem('program');
            const session = form.elements.namedItem('session');
            const sessionFilter = form.querySelector('[data-account-session-filter]');
            const syncAccountFilters = () => {
                const showProgram = ['student', 'teacher'].includes(role.value);
                accountProgramFilter.hidden = program.disabled = !showProgram;
                if (!showProgram) program.value = '';
                sessionFilter.hidden = session.disabled = !showProgram;
                if (!showProgram) session.value = '';
                homeroomFilter.hidden = homeroom.disabled = role.value !== 'teacher';
                if (homeroom.disabled) homeroom.checked = false;
            };
            syncAccountFilters();
            role.addEventListener('change', syncAccountFilters);
            form.addEventListener('homeroom-updated', () => refresh());
        }
        form.addEventListener('change', event => {
            if (event.target.matches('select, input[type="date"], input[type="radio"], #accounts-homeroom')) refresh();
        });
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter' && !event.isComposing) {
                event.preventDefault();
                refresh();
            }
        });
    }
    form.addEventListener('submit', () => { clearTimeout(timer); controller?.abort(); ++version; });
};

initializeDirectorySearch();
document.addEventListener('portal-page-changed', initializeDirectorySearch);
