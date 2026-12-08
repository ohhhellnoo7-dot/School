(() => {
    const form = document.querySelector('[data-portal-search]');
    if (!form) return;

    const input = form.elements.namedItem('search');
    const status = form.querySelector('#portal-search-status');
    const breadcrumb = document.querySelector('.breadcrumb-label strong');
    const sidebarSelector = '#sidebar .school-nav a';
    const sidebarLinks = Array.from(document.querySelectorAll(sidebarSelector));
    const normalize = value => value.trim().toLocaleLowerCase().replace(/\s+/g, ' ');
    const destinations = sidebarLinks.map(link => ({
        url: link.href,
        labels: [
            normalize(link.querySelector('.nav-label')?.textContent || link.textContent),
            ...new URL(link.href).pathname.split('/').filter(Boolean).slice(-1).map(slug => normalize(slug.replaceAll('-', ' '))),
        ],
    }));

    function matchingPage() {
        const query = normalize(input.value);
        if (!query) return;
        // Prefer exact titles, then title prefixes, then the start of a later word.
        const exact = destinations.find(page => page.labels.includes(query));
        if (exact) return exact;
        const prefixes = destinations.flatMap(page => page.labels
            .filter(label => label.startsWith(query))
            .map(label => ({ page, length: label.length })));
        prefixes.sort((first, second) => first.length - second.length);
        return prefixes[0]?.page
            || destinations.find(page => page.labels.some(label => label.split(' ').some(word => word.startsWith(query))));
    }

    function pageScripts(doc) {
        const scripts = [];
        for (let node = doc.getElementById('portal-page-scripts-start')?.nextElementSibling;
            node && node.id !== 'portal-page-scripts-end'; node = node.nextElementSibling) {
            if (node.matches('script')) scripts.push(node);
        }
        return scripts;
    }

    function readPage(doc, url) {
        return {
            url,
            main: doc.querySelector('#main-content'),
            title: doc.title,
            breadcrumb: doc.querySelector('.breadcrumb-label strong')?.textContent,
            bodyClass: doc.body.className,
            activeLinks: new Set(Array.from(doc.querySelectorAll(sidebarSelector + '.active'), link => link.href)),
            styles: Array.from(doc.head.querySelectorAll('link[rel="stylesheet"]')),
            scripts: pageScripts(doc),
        };
    }

    const original = readPage(document, location.href);
    let displayed = original;
    const pages = new Map([[original.url, original]]);
    const styles = new Map(original.styles.map(link => [link.href, link]));
    const libraries = new Set(Array.from(document.scripts, script => script.src).filter(url => url.includes('/vendor/')));
    let timer;
    let pending;
    let initializing = Promise.resolve();

    function applyStyles(page) {
        let next = null;
        const active = new Set();
        for (const source of [...page.styles].reverse()) {
            let link = styles.get(source.href);
            if (!link) {
                link = source.cloneNode();
                document.head.insertBefore(link, next);
                styles.set(link.href, link);
            }
            active.add(link);
            next = link;
        }
        for (const link of styles.values()) link.disabled = !active.has(link);
    }

    async function startScripts(page) {
        for (const source of page.scripts) {
            if (libraries.has(source.src) || source.src.includes('/js/student-excuses.js')) continue;
            const script = document.createElement('script');
            for (const { name, value } of source.attributes) script.setAttribute(name, value);
            if (source.src) {
                await new Promise((resolve, reject) => {
                    script.onload = resolve;
                    script.onerror = reject;
                    document.body.append(script);
                }).finally(() => script.remove());
                if (source.src.includes('/vendor/')) libraries.add(source.src);
            } else {
                // Route-local declarations must not collide when another page runs its script.
                script.textContent = source.type === 'module' ? source.textContent : '{\n' + source.textContent + '\n}';
                document.body.append(script);
                script.remove();
            }
        }
    }

    function showPage(page) {
        if (displayed === page) return;
        applyStyles(page);
        displayed.main.replaceWith(page.main);
        displayed = page;
        document.title = page.title;
        document.body.className = page.bodyClass;
        if (breadcrumb && page.breadcrumb) breadcrumb.textContent = page.breadcrumb;
        for (const link of sidebarLinks) {
            const active = page.activeLinks.has(link.href);
            link.classList.toggle('active', active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        }
        sidebarLinks.find(link => page.activeLinks.has(link.href))?.scrollIntoView({ block: 'nearest' });
        window.scrollTo(0, 0);
        status.textContent = page.breadcrumb || page.title;
        document.dispatchEvent(new Event('portal-page-changed'));
        if (!page.initialized && page !== original) {
            page.initialized = true;
            initializing = startScripts(page).catch(() => { status.textContent = status.dataset.error; });
        }
    }

    async function navigate(destination, request) {
        if (form.hasAttribute('data-portal-search-full-navigation')) {
            window.location.assign(destination.url);
            return;
        }

        try {
            let page = pages.get(destination.url);
            if (!page) {
                const response = await fetch(destination.url, { signal: request.signal });
                if (!response.ok || response.redirected) throw new Error('Page request failed');
                page = readPage(new DOMParser().parseFromString(await response.text(), 'text/html'), destination.url);
                if (!page.main) throw new Error('Page content is missing');
            }

            await initializing;
            if (request.signal.aborted) return;
            pages.set(destination.url, page);
            history.pushState({ portalPage: destination.url }, '', destination.url);
            showPage(page);
        } catch {
            if (!request.signal.aborted) status.textContent = status.dataset.error;
        }
    }

    function search(delay = 300) {
        const destination = matchingPage();
        if (pending && pending.url === destination?.url && delay !== 0) return;
        clearTimeout(timer);
        pending?.request.abort();
        pending = null;
        status.textContent = input.value.trim() && !destination ? status.dataset.noMatch : '';
        if (!destination || destination.url === displayed.url) return;

        const request = new AbortController();
        pending = { url: destination.url, request };
        timer = setTimeout(async () => {
            await navigate(destination, request);
            if (pending?.request === request) pending = null;
        }, delay);
    }

    input.addEventListener('input', event => { if (!event.isComposing) search(); });
    input.addEventListener('compositionend', () => search());
    form.addEventListener('submit', event => {
        event.preventDefault();
        search(0);
    });
    window.addEventListener('popstate', async event => {
        clearTimeout(timer);
        pending?.request.abort();
        pending = null;
        await initializing;
        showPage(pages.get(event.state?.portalPage) || original);
    });
})();
