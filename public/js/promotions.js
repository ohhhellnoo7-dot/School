(() => {
    const panel = document.getElementById('promotion');
    if (!panel) return;
    let pending;
    let refreshSelection;

    async function loadPreview(url) {
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const timeout = setTimeout(() => request.abort(), 20000);
        const status = panel.querySelector('[data-preview-status]');
        const form = panel.querySelector('form[method="post"]');
        form.inert = true;
        panel.setAttribute('aria-busy', 'true');
        status.textContent = 'Loading…';
        try {
            const response = await fetch(url, {
                headers: {'X-Promotion-Preview': '1'},
                cache: 'no-store', signal: request.signal
            });
            if (!response.ok || response.redirected) throw new Error();
            const template = document.createElement('template');
            template.innerHTML = await response.text();
            if (pending !== request) return;
            if (!template.content.querySelector('.pr-programs [aria-current]')) throw new Error();
            history.replaceState(history.state, '', url);
            panel.replaceChildren(template.content);
            initialize();
            panel.querySelector('.pr-programs [aria-current]').focus({preventScroll: true});
            return true;
        } catch {
            if (pending === request) status.textContent = 'Could not load students. Select the program to retry.';
        } finally {
            clearTimeout(timeout);
            if (pending === request) {
                pending = null;
                form.inert = false;
                panel.removeAttribute('aria-busy');
            }
        }
    }

    panel.addEventListener('click', event => {
        const link = event.target.closest('.pr-programs a');
        if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        loadPreview(link.href);
    });
    panel.addEventListener('submit', event => {
        if (event.target.method !== 'get') return;
        event.preventDefault();
        const url = new URL(event.target.action);
        url.search = new URLSearchParams(new FormData(event.target));
        loadPreview(url);
    });
    panel.refreshAfterUndo = () => loadPreview(location.href);
    window.addEventListener('pageshow', () => refreshSelection?.());
    initialize();

    function initialize() {
        refreshSelection = null;
        document.querySelectorAll('#promotion img[data-fallback]').forEach(image => {
            function fallback() {
                image.removeEventListener('error', fallback);
                if (image.src !== image.dataset.fallback) image.src = image.dataset.fallback;
            }
            image.addEventListener('error', fallback);
            if (image.complete && !image.naturalWidth) fallback();
        });
        const all = document.querySelector('#pr-all');
        const pass = document.querySelector('#pr-pass');
        if (!all || !pass) return;
        const boxes = [...all.form.querySelectorAll('tbody input[type=checkbox]:enabled')];
        const summary = document.querySelector('#pr-selection');
        const original = [summary.textContent, pass.textContent];
        function refresh() {
            const count = boxes.filter(box => box.checked).length;
            all.indeterminate = count > 0 && count < boxes.length;
            all.checked = count === boxes.length;
            summary.textContent = count ? count + ' selected' : original[0];
            pass.textContent = count ? 'Pass selected (' + count + ')' : original[1];
            pass.value = count ? 'selected' : 'all';
            if (all.form.elements.confirm) all.form.elements.confirm.checked = false;
        }
        all.onchange = () => {
            boxes.forEach(box => box.checked = all.checked);
            refresh();
        };
        boxes.forEach(box => box.onchange = refresh);
        refreshSelection = refresh;
        refresh();
    }
})();
