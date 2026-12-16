(() => {
    const board = document.querySelector('.ta-board');
    if (!board) return;
    const grid = board.querySelector('.aw-grid');
    grid.querySelectorAll('.ta-info').forEach(details => {
        details.addEventListener('toggle', () => {
            if (!details.open) return;
            const card = details.closest('.ta-card');
            const bounds = card.getBoundingClientRect();
            const top = document.querySelector('.topbar')?.getBoundingClientRect().bottom || 0;
            if (bounds.top < top || bounds.bottom > window.innerHeight) {
                card.scrollIntoView({block:'start', behavior:matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
            }
        });
    });
    const controls = board.querySelectorAll('[data-layout]');
    function layout(value) {
        grid.classList.toggle('ta-list', value === 'list');
        controls.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.layout === value)));
    }
    layout(sessionStorage.getItem('assignment-layout') || 'grid');
    controls.forEach(button => button.onclick = () => {
        layout(button.dataset.layout);
        sessionStorage.setItem('assignment-layout', button.dataset.layout);
    });
    board.querySelectorAll('.ta-tools select').forEach(select => select.onchange = () => select.form.requestSubmit());
    document.addEventListener('click', event => {
        board.querySelectorAll('.ta-menu[open]').forEach(menu => {
            if (!menu.contains(event.target)) menu.open = false;
        });
    });
    board.addEventListener('keydown', event => {
        const menu = event.target.closest('.ta-menu');
        if (menu && event.key === 'Escape') {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
    grid.querySelectorAll('[data-files]').forEach(panel => {
        const card = panel.closest('.ta-card');
        const total = card.querySelector('.ta-total');
        new MutationObserver(() => {
            const count = panel.querySelectorAll('[data-review]').length;
            const rate = +total.dataset.enrolled ? Math.min(100, Math.round(100 * count / total.dataset.enrolled)) : 0;
            total.querySelector('b').textContent = count;
            total.querySelector('progress').value = rate;
            total.querySelector('em').textContent = rate + '%';
            card.hidden = panel.hidden;
        }).observe(panel, {childList:true, attributes:true, attributeFilter:['hidden']});
    });
})();
