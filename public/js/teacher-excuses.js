(() => {
    const modal = document.querySelector('#teacher-excuse-modal');
    if (modal) setupForm(modal);

    const review = document.querySelector('[data-excuse-review-completion]');
    if (review) showReview(review);

    function showReview(review, onClose) {
        document.body.append(review);
        review.addEventListener('shown.bs.modal', () => review.querySelector('[data-review-done]').focus());
        review.addEventListener('hidden.bs.modal', () => {
            bootstrap.Modal.getInstance(review)?.dispose();
            review.remove();
            document.querySelector('.page-heading a')?.focus();
            onClose?.();
        });
        bootstrap.Modal.getOrCreateInstance(review, { backdrop: 'static' }).show();
    }

    const notifications = document.querySelector('[data-excuse-review-notifications]');
    if (notifications) watchReviews(notifications.dataset.excuseReviewNotifications);

    function watchReviews(url) {
        const csrf = document.querySelector('meta[name="csrf-token"]').content;
        const table = document.querySelector('[data-excuse-live-table]');
        const feed = table ? window.location.href : url;
        let checking = false;
        let seenUrl;
        let lastTable;
        const busy = () => document.querySelector('.modal.show, dialog[open], [data-excuse-review-completion]');

        async function check() {
            if (checking || document.hidden || (!table && busy())) return;
            checking = true;
            try {
                if (seenUrl) {
                    const seen = await fetch(seenUrl, {
                        method: 'POST',
                        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                        signal: AbortSignal.timeout(10000),
                    });
                    if (seen.ok && !seen.redirected) seenUrl = null;
                }
                const response = await fetch(feed, {
                    headers: { Accept: 'application/json' },
                    cache: 'no-store',
                    signal: AbortSignal.timeout(10000),
                });
                if (!response.ok || response.redirected) return;
                const { html, table: markup } = await response.json();
                if (table && typeof markup === 'string' && markup !== lastTable && !table.contains(document.activeElement)) {
                    table.innerHTML = markup;
                    lastTable = markup;
                }
                if (!html || seenUrl || document.hidden || busy()) return;
                const template = document.createElement('template');
                template.innerHTML = html.trim();
                const review = template.content.firstElementChild;
                showReview(review, () => {
                    seenUrl = review.dataset.reviewSeenUrl;
                    check();
                });
            } catch {
                // Retry on the next check after a temporary connection failure.
            } finally {
                checking = false;
            }
        }

        document.addEventListener('visibilitychange', check);
        window.addEventListener('pageshow', check);
        window.addEventListener('focus', check);
        setInterval(check, table ? 3000 : 5000);
        check();
    }

    document.querySelectorAll('[data-excuse-review-form]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.dataset.submitting) {
                event.preventDefault();
                return;
            }
            if (!event.submitter) {
                event.preventDefault();
                return;
            }
            form.dataset.submitting = 'true';
        });
        window.addEventListener('pageshow', () => { delete form.dataset.submitting; });
    });

    function setupForm(modal) {
        const form = modal.querySelector('[data-excuse-form]');
        const panels = form.querySelectorAll('[data-excuse-panel]');
        const submit = form.querySelector('button[type="submit"]');
        const close = form.querySelector('.excuse-close');
        const retry = form.querySelector('[data-excuse-retry]');
        const days = form.elements.days;
        const reason = form.elements.reason;
        const counter = form.querySelector('[data-excuse-characters]');
        const locale = document.documentElement.lang;
        const formatDate = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: 'UTC' });
        const formatNumber = new Intl.NumberFormat(locale);
        let state = 'form';

        function show(next, focus = true) {
            state = next;
            modal.dataset.excuseState = next;
            panels.forEach(panel => { panel.hidden = panel.dataset.excusePanel !== next; });
            close.disabled = next === 'loading';
            submit.disabled = next === 'loading';
            if (focus) {
                const target = next === 'form' ? form.elements.starts_on : form.querySelector(`[data-excuse-panel="${next}"] h3`);
                target.focus();
            }
            bootstrap.Modal.getInstance(modal)?.handleUpdate();
        }

        function updateCount() {
            counter.textContent = `${formatNumber.format(reason.value.length)} / ${formatNumber.format(reason.maxLength)}`;
        }

        function showError(message, canRetry) {
            form.querySelector('[data-excuse-error]').textContent = message;
            retry.hidden = !canRetry;
            show('error');
        }

        form.querySelector('.excuse-stepper-buttons').hidden = false;
        counter.hidden = false;
        updateCount();
        reason.addEventListener('input', updateCount);
        form.querySelectorAll('[data-excuse-step]').forEach(button => {
            button.addEventListener('click', () => {
                const next = (days.valueAsNumber || Number(days.min)) + Number(button.dataset.excuseStep);
                days.value = Math.max(Number(days.min), Math.min(Number(days.max), next));
            });
        });

        modal.addEventListener('show.bs.modal', () => {
            form.querySelectorAll('img[data-src]').forEach(img => { img.src = img.dataset.src; });
        });
        modal.addEventListener('hide.bs.modal', event => {
            if (state === 'loading') event.preventDefault();
        });
        modal.addEventListener('hidden.bs.modal', () => {
            if (state === 'success') {
                form.reset();
                const key = form.elements.submission_key;
                key.value = key.defaultValue = form.dataset.nextKey;
                updateCount();
            }
            show('form', false);
        });
        form.querySelector('[data-excuse-back]').addEventListener('click', () => show('form'));
        retry.addEventListener('click', () => {
            show('form', false);
            form.requestSubmit();
        });

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (state !== 'form' || !form.reportValidity()) return;

            const payload = new FormData(form);
            show('loading');
            const minimum = new Promise(resolve => window.setTimeout(resolve, 5000));
            let response;
            try {
                response = await fetch(form.action, {
                    method: 'POST',
                    body: payload,
                    headers: { Accept: 'application/json' },
                    signal: AbortSignal.timeout(45000),
                });
            } catch {
                showError(form.dataset.networkError, true);
                return;
            }

            const result = await response.json().catch(() => null);
            if (!response.ok || response.redirected) {
                const details = Object.values(result?.errors ?? {}).flat().join('\n');
                const message = form.dataset[`status${response.status}`] || details || result?.message || form.dataset.responseError;
                showError(message, response.status >= 500 || response.status === 429);
                return;
            }

            const date = new Date(`${result?.starts_on}T00:00:00Z`);
            const status = ['pending', 'approved', 'rejected'].includes(result?.status) ? form.dataset[result.status] : null;
            if (!result?.id || !status || Number.isNaN(date.getTime()) || !Number.isInteger(result.days) || !result.next_key) {
                showError(form.dataset.responseError, true);
                return;
            }
            await minimum;
            form.dataset.nextKey = result.next_key;
            form.querySelector('[data-excuse-start]').textContent = formatDate.format(date);
            form.querySelector('[data-excuse-days]').textContent = formatNumber.format(result.days);
            form.querySelector('[data-excuse-reason]').textContent = result.reason;
            form.querySelector('[data-excuse-status]').textContent = status;
            form.querySelector('[data-excuse-pending-copy]').hidden = result.status !== 'pending';
            show('success');
        });

        if (modal.hasAttribute('data-reopen-teacher-excuse')) bootstrap.Modal.getOrCreateInstance(modal).show();
    }


    const badge = document.querySelector('[data-teacher-excuse-count]');
    if (!badge) return;

    let updating = false;
    async function refresh() {
        if (document.hidden || updating) return;
        updating = true;
        try {
            const response = await fetch(badge.dataset.teacherExcuseCount, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            });
            if (!response.ok || response.redirected) return;
            const { count } = await response.json();
            document.querySelectorAll('[data-teacher-excuse-count]').forEach(badge => {
                badge.hidden = count === 0;
                badge.textContent = count;
            });
        } catch {
            // Keep the last count until the next successful refresh.
        } finally {
            updating = false;
        }
    }

    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('pageshow', refresh);
    setInterval(refresh, 10000);
})();
