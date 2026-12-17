(() => {
    const root = document.documentElement;
    const key = 'scholar-hover-menus';
    const session = root.dataset.hoverSession;
    root.dataset.hoverMenus = 'off';
    try {
        if (session && sessionStorage.getItem(key) === session) root.dataset.hoverMenus = 'on';
    } catch {}
    // Capture hover events before individual menu handlers run. Clicks and keyboard input stay available.
    ['pointerover', 'mouseover', 'mouseenter', 'pointerenter'].forEach(type => {
        document.addEventListener(type, event => {
            if (root.dataset.hoverMenus === 'off') event.stopImmediatePropagation();
        }, true);
    });
    document.addEventListener('DOMContentLoaded', () => {
        const button = document.getElementById('hover-menus-toggle');
        const update = () => {
            const enabled = root.dataset.hoverMenus !== 'off';
            button?.setAttribute('aria-pressed', String(enabled));
            if (button) button.querySelector('span').textContent = 'Hover menus: ' + (enabled ? 'On' : 'Off');
        };
        update();
        button?.addEventListener('click', () => {
            root.dataset.hoverMenus = root.dataset.hoverMenus === 'off' ? 'on' : 'off';
            try {
                if (root.dataset.hoverMenus === 'on') sessionStorage.setItem(key, session);
                else sessionStorage.removeItem(key);
            } catch {}
            document.querySelectorAll('details[open]').forEach(menu => menu.open = false);
            document.querySelectorAll('.dropdown-menu.show').forEach(menu => {
                const trigger = menu.parentElement.querySelector('[data-bs-toggle="dropdown"]');
                if (trigger && window.bootstrap) bootstrap.Dropdown.getOrCreateInstance(trigger).hide();
            });
            document.querySelectorAll('.stat-breakdown.is-open').forEach(menu => menu.classList.remove('is-open'));
            document.dispatchEvent(new Event('hover-menus-change'));
            update();
        });
        document.addEventListener('click', event => {
            const trigger = event.target.closest('.stat-breakdown-trigger');
            document.querySelectorAll('.stat-breakdown.is-open').forEach(menu => {
                if (!menu.contains(event.target)) menu.classList.remove('is-open');
            });
            if (trigger) {
                const open = trigger.closest('.stat-breakdown').classList.toggle('is-open');
                trigger.setAttribute('aria-expanded', String(open));
            }
        });
    });
})();
