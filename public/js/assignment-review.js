(() => {
    const grid = document.querySelector('[data-live].aw-grid');
    const dialog = document.getElementById('assignment-review');
    if (!grid || !dialog || grid.dataset.reviewReady) return;
    grid.dataset.reviewReady = 'true';
    const panels = [...grid.querySelectorAll('[data-files]')];
    if (!panels.length) return;
    const url = new URL(grid.dataset.live);
    panels.forEach(panel => url.searchParams.append('ids[]', panel.dataset.files));
    const preview = dialog.querySelector('.review-preview');
    const form = dialog.querySelector('form');
    const save = form.querySelector('button');
    const message = form.querySelector('[role="status"]');
    const status = document.getElementById('review-sync');
    const headers = {Accept:'application/json'};
    let pending, objectUrl, revision, session;

    async function sync() {
        if (document.hidden || !grid.isConnected || pending) return;
        const controller = pending = new AbortController();
        const timer = setTimeout(() => controller.abort(), 12000);
        try {
            const response = await fetch(url, {headers, cache:'no-store', signal:controller.signal});
            if (!response.ok) throw Error();
            const result = await response.json();
            if (controller.signal.aborted) return;
            for (const panel of panels) {
                const html = result[panel.dataset.files];
                if (!html) {
                    panel.hidden = true;
                    continue;
                }
                panel.hidden = false;
                const template = document.createElement('template');
                template.innerHTML = html.trim();
                if (template.innerHTML === panel.innerHTML.trim()) continue;
                const previous = panel.querySelectorAll('[data-review]').length;
                const focused = panel.contains(document.activeElement);
                panel.replaceChildren(template.content);
                if (panel.querySelectorAll('[data-review]').length > previous) panel.open = true;
                if (focused) panel.querySelector('summary').focus({preventScroll:true});
            }
            status.textContent = '';
        } catch {
            status.textContent = 'Live updates paused. Retrying…';
        } finally {
            clearTimeout(timer);
            if (pending === controller) pending = null;
        }
    }
    const interval = setInterval(() => {
        if (!grid.isConnected) {
            clearInterval(interval);
            document.removeEventListener('visibilitychange', sync);
        } else sync();
    }, 5000);
    document.addEventListener('visibilitychange', sync);

    dialog.querySelector('header button').onclick = () => dialog.close();
    dialog.addEventListener('close', () => {
        session?.abort();
        preview.replaceChildren();
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        objectUrl = null;
    });

    grid.addEventListener('click', async event => {
        const trigger = event.target.closest('[data-review],[data-grade]');
        if (!trigger || dialog.open) return;
        const row = trigger.closest('.review-row');
        const file = row.querySelector('[data-review]');
        const download = row.querySelector('a').href;
        const controller = session = new AbortController();
        revision = file.dataset.revision;
        form.action = file.dataset.review;
        form.querySelector('a').href = download;
        form.elements.score.value = file.dataset.score;
        form.elements.score.max = file.dataset.max;
        form.querySelector('[data-score-max]').textContent = file.dataset.max || '—';
        form.querySelector('[data-monthly-target]').textContent = !file.dataset.max
            ? 'Check the class track and subject settings before grading.'
            : file.dataset.monthly ? 'Replaces the monthly mark for ' + file.dataset.monthly + (file.dataset.team ? ' for every teammate.' : '.') : '';
        save.textContent = file.dataset.team ? 'Save for Team ' + file.dataset.team : 'Save score';
        dialog.querySelector('header strong').textContent = row.querySelector('strong').textContent;
        dialog.querySelector('header small').textContent = file.textContent.trim();
        message.textContent = '';
        preview.textContent = 'Opening file…';
        save.disabled = true;
        dialog.showModal();
        try {
            const response = await fetch(download, {cache:'no-store', signal:controller.signal});
            if (!response.ok || response.headers.get('X-Submission-Revision') !== revision) {
                preview.textContent = 'This file has changed or is unavailable. Close and reopen the latest submission.';
                sync();
                return;
            }
            const type = response.headers.get('X-Preview-Type');
            const bytes = await response.arrayBuffer();
            if (controller.signal.aborted) return;
            save.disabled = !file.dataset.max;
            const tags = {'application/pdf':'iframe','image/jpeg':'img','image/png':'img','image/webp':'img','image/gif':'img',
                'audio/mpeg':'audio','audio/wav':'audio','audio/ogg':'audio','video/mp4':'video','video/webm':'video'};
            if (Object.hasOwn(tags, type)) {
                const element = document.createElement(tags[type]);
                objectUrl = URL.createObjectURL(new Blob([bytes], {type}));
                element.src = objectUrl;
                element.title = element.alt = file.textContent.trim();
                element.controls = true;
                element.onerror = () => { if (!controller.signal.aborted) preview.textContent = 'Preview unavailable. Download the file to review it.'; };
                preview.replaceChildren(element);
            } else if (type?.startsWith('text/') || type === 'application/json') {
                const text = document.createElement('pre');
                text.textContent = new TextDecoder().decode(bytes);
                preview.replaceChildren(text);
            } else {
                preview.textContent = 'This format has no browser preview. Download the file to review it.';
            }
        } catch {
            if (!controller.signal.aborted) preview.textContent = 'Could not load the file. Close and try again.';
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (save.disabled) return;
        save.disabled = true;
        message.textContent = 'Saving…';
        const controller = session;
        const body = new FormData(form);
        body.set('_method', 'PATCH');
        body.set('revision', revision);
        try {
            const response = await fetch(form.action, {method:'POST', headers, body, signal:controller.signal});
            const result = await response.json();
            if (response.status === 422) {
                message.textContent = result.message;
                save.disabled = false;
                return;
            }
            if ([403, 409].includes(response.status)) {
                message.textContent = result.message;
                sync();
                return;
            }
            if (!response.ok) throw Error();
            revision = result.revision;
            document.dispatchEvent(new Event('assignment-graded'));
            message.textContent = 'Saved · ' + result.score + ' / ' + form.elements.score.max;
            pending?.abort();
            pending = null;
            sync();
        } catch {
            if (controller.signal.aborted) return;
            message.textContent = 'Could not save the score. Check your connection and try again.';
        }
        save.disabled = false;
    });
})();
