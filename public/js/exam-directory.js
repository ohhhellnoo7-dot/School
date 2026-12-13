(() => {
    const page = document.querySelector('#exam-directory');
    if (!page) return;
    const cards = [...page.querySelectorAll('.ex-class')];
    const filters = [...page.querySelectorAll('[data-filter]')];
    const search = page.querySelector('[type=search]');
    const setup = page.querySelector('#ex-setup');
    const tabs = [...page.querySelectorAll('[data-mode-button]')];
    const empty = page.querySelector('#ex-empty');
    const year = page.querySelector('#ex-year');

    function filter() {
        const words = search.value.toLowerCase().trim().split(/\s+/);
        let count = 0;
        for (const card of cards) {
            const text = card.dataset.name.toLowerCase();
            card.hidden = filters.some(field => field.value && card.dataset[field.dataset.filter] !== field.value)
                || !words.every(word => text.includes(word));
            if (!card.hidden) count++;
        }
        empty.hidden = count > 0;
        page.querySelector('#ex-count').textContent = count;
    }
    function reset() {
        filters.forEach(field => field.selectedIndex = Math.max(0, [...field.options].findIndex(option => option.defaultSelected)));
        search.value = '';
        filter();
    }
    function mode(name) {
        page.dataset.mode = name;
        tabs.forEach(button => button.setAttribute('aria-pressed', button.dataset.modeButton === name));
        const adminSetup = setup && name === 'settings';
        if (setup) setup.hidden = !adminSetup;
        page.querySelector('#ex-browse').hidden = Boolean(adminSetup);
        for (const card of cards) {
            const detail = name === 'settings' || name === 'summary';
            card.hash = detail ? name : '';
            card.querySelector('.ex-open span').textContent = name === 'settings' ? 'Subject settings'
                : name === 'summary' ? 'View summary'
                : card.classList.contains('ex-home') ? 'Scores & attendance' : 'Open scores';
        }
        if (name === 'list') reset();
    }
    tabs.forEach(button => button.addEventListener('click', () => mode(button.dataset.modeButton)));
    filters.forEach(field => field.addEventListener('change', filter));
    search.addEventListener('input', filter);
    empty.querySelector('button')?.addEventListener('click', reset);
    year.addEventListener('change', () => year.form.requestSubmit());
    const nav = document.querySelector('[data-school-nav-scroll]');
    const active = nav?.querySelector('a.active');
    if (active && page.dataset.admin === '0') {
        const first = active.previousElementSibling || active;
        nav.scrollTop += first.getBoundingClientRect().top - nav.getBoundingClientRect().top;
    }
    filter();
})();
