(() => {
    const form = document.querySelector('[data-student-payment-search]');
    if (!form) return;
    const motion = document.querySelector('#fee-search .fs-motion');
    motion?.addEventListener('click', () => {
        const paused = motion.parentElement.classList.toggle('is-paused');
        motion.setAttribute('aria-pressed', String(paused));
        motion.querySelector('i').className = paused ? 'bi bi-play-fill' : 'bi bi-pause-fill';
    });
    const status = document.querySelector('[data-student-payment-status]');
    let timer;
    let pending;

    form.querySelector('[data-clear-search]').addEventListener('click', () => {
        form.elements.search.value = '';
        form.elements.search.focus();
        refresh();
    });
    form.addEventListener('reset', event => {
        event.preventDefault();
        form.elements.search.value = '';
        form.elements.program.value = '';
        form.elements.payment_status.value = '';
        form.elements.grade.value = '';
        form.elements.session.value = '';
        refresh();
    });
    form.addEventListener('input', refresh);
    function refresh() {
        clearTimeout(timer);
        pending?.abort();
        timer = setTimeout(async () => {
            const request = new AbortController();
            pending = request;
            const url = new URL(form.action);
            url.search = new URLSearchParams(new FormData(form)).toString();
            status.textContent = 'Searching…';
            try {
                const response = await fetch(url, { signal: request.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!response.ok || response.redirected) throw new Error('Search failed');
                const html = new DOMParser().parseFromString(await response.text(), 'text/html');
                const results = html.querySelector('[data-student-payment-results]');
                if (!results) throw new Error('Search results unavailable');
                if (request.signal.aborted) return;
                document.querySelector('[data-student-payment-results]').replaceWith(results);
                status.textContent = '';
            } catch (error) {
                if (!request.signal.aborted) status.textContent = 'Search could not load. Press Search to try again.';
            }
        }, 250);
    }
})();

(() => {
    const section = document.querySelector('#student-payment-quote');
    if (!section) return;
    let pending;
    let childRequest;
    const programChecks = root => [...root.querySelectorAll('input[type="checkbox"][name="enrollments[]"]')];
    const syncSelectAll = root => {
        const all = root.querySelector('[data-payment-select-all]');
        if (!all) return;
        const checks = programChecks(root);
        const checked = checks.filter(check => check.checked).length;
        all.checked = checked === checks.length;
        all.indeterminate = checked > 0 && checked < checks.length;
    };
    syncSelectAll(section);

    const picker = document.querySelector('[data-payment-child-picker]');
    const childStatus = document.querySelector('[data-payment-child-status]');
    let selectedChild = picker?.querySelector('option[selected]')?.value ?? '';
    if (picker) picker.value = selectedChild;
    picker?.addEventListener('change', async () => {
        const child = picker.value;
        const url = new URL(picker.form.action);
        url.searchParams.set(picker.name, child);
        childRequest?.abort();
        const request = new AbortController();
        childRequest = request;
        section.inert = true;
        childStatus.textContent = 'Loading payment details…';

        try {
            const response = await fetch(url, { signal: request.signal, cache: 'no-store' });
            if (!response.ok || response.redirected) throw new Error('Payment details unavailable');
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updated = html.querySelector('#student-payment-quote');
            if (!updated?.querySelector('[data-payment-preview]')) throw new Error('Payment details unavailable');
            if (request.signal.aborted) return;

            pending?.abort();
            section.replaceChildren(...updated.childNodes);
            section.hidden = false;
            syncSelectAll(section);
            selectedChild = child;
            history.replaceState(null, '', url);
            childStatus.textContent = 'Payment details loaded.';
        } catch {
            if (!request.signal.aborted) {
                picker.value = selectedChild;
                childStatus.textContent = 'Could not load payment details. Select the child again to retry.';
            }
        } finally {
            if (childRequest === request) section.inert = false;
        }
    });

    const update = async (form, focused) => {
        const status = section.querySelector('[data-payment-preview-status]');
        pending?.abort();
        const request = new AbortController();
        pending = request;
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form)).toString();
        const preview = section.querySelector('[data-payment-preview]');
        const record = preview.querySelector('[data-payment-record]');
        const method = record?.elements.method.value;
        const reference = record?.elements.reference?.value;
        if (record?.elements.confirmed) {
            record.querySelector('button[type="submit"], button:not([type])').disabled = true;
            record.elements.confirmed.checked = false;
        }
        preview.setAttribute('aria-busy', 'true');
        status.textContent = 'Updating payment preview…';

        try {
            const response = await fetch(url, { signal: request.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok || response.redirected) throw new Error('Preview unavailable');
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updated = html.querySelector('[data-payment-preview]');
            if (!updated) throw new Error('Preview unavailable');
            if (request.signal.aborted) return;

            const updatedRecord = updated.querySelector('[data-payment-record]');
            if (updatedRecord && method !== undefined) {
                updatedRecord.elements.method.value = method;
                if (updatedRecord.elements.reference) updatedRecord.elements.reference.value = reference;
            }
            const restoreFocus = document.activeElement === focused;
            preview.replaceWith(updated);
            syncSelectAll(updated);
            if (restoreFocus && focused) {
                const match = focused.matches('[data-payment-select-all]')
                    ? updated.querySelector('[data-payment-select-all]')
                    : [...updated.querySelectorAll('[data-payment-duration], input[type="checkbox"][name="enrollments[]"]')]
                        .find(control => control.dataset.paymentDuration === focused.dataset.paymentDuration && control.value === focused.value);
                match?.focus({ preventScroll: true });
            }
            history.replaceState(null, '', url);
            status.textContent = 'Payment preview updated.';
        } catch {
            if (request.signal.aborted) return;
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'btn btn-sm btn-outline-primary ms-2';
            retry.textContent = 'Retry';
            retry.addEventListener('click', () => update(form, focused));
            status.replaceChildren('Could not update the payment preview.', retry);
            preview.removeAttribute('aria-busy');
        }
    };

    section.addEventListener('change', event => {
        if (event.target.matches('[data-payment-selection] input[type="checkbox"]')) {
            if (event.target.matches('[data-payment-select-all]')) {
                programChecks(event.target.form).forEach(check => { check.checked = event.target.checked; });
            }
            syncSelectAll(event.target.form);
            update(event.target.form, event.target);
        }
    });
    section.addEventListener('click', event => {
        const duration = event.target.closest('[data-payment-duration]');
        const form = section.querySelector('[data-payment-selection]');
        if (!duration || !form || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        form.elements.months.value = duration.dataset.paymentDuration;
        update(form, duration);
    });
    section.addEventListener('submit', event => {
        if (event.target.matches('[data-payment-selection]')) {
            event.preventDefault();
            update(event.target);
        } else if (event.target.matches('[data-payment-record]') && event.target.querySelector('button[type="submit"]')?.disabled) {
            event.preventDefault();
        }
    });
})();

(() => {
    const dialog = document.querySelector('[data-payment-loading]');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const title = dialog.querySelector('h2');
    const status = dialog.querySelector('[data-payment-status]');
    const progress = dialog.querySelector('.payment-dialog-progress');
    const art = dialog.querySelector('.payment-dialog-illustration');
    const outcome = dialog.querySelector('.payment-dialog-outcome');
    const actions = dialog.querySelector('.payment-dialog-actions');
    const receipt = dialog.querySelector('[data-payment-receipt]');
    const retry = dialog.querySelector('[data-payment-retry]');
    const close = dialog.querySelector('[data-payment-close]');
    const steps = [...dialog.querySelectorAll('.payment-dialog-steps li')];
    const initialTitle = title.textContent;
    const initialStatus = status.textContent;
    let pending = false;
    let submission;
    let next;

    function showState(state, heading, message, hasReceipt = false) {
        dialog.dataset.state = state;
        title.textContent = heading;
        status.textContent = message;
        const loading = state === 'loading';
        progress.hidden = !loading;
        art.hidden = !loading;
        outcome.hidden = loading;
        outcome.className = 'bi payment-dialog-outcome ' + (state === 'error' ? 'bi-exclamation-circle-fill' : 'bi-check-circle-fill');
        actions.hidden = loading;
        receipt.hidden = !hasReceipt;
        retry.hidden = true;
        steps.forEach((step, index) => {
            const complete = hasReceipt || (state === 'coverage' && index === 0);
            step.dataset.step = complete ? 'complete' : 'pending';
            step.querySelector('.payment-step-check').hidden = !complete;
            step.querySelector('[data-step-status]').textContent = complete ? ' (Completed)'
                : state === 'coverage' ? ' (Not required)' : loading ? ' (Awaiting confirmation)' : ' (Unconfirmed)';
        });
    }

    function dismiss() {
        if (pending) return;
        dialog.close();
        if (next) {
            const destination = new URL(next, window.location.href);
            const current = new URL(window.location.href);
            if (destination.pathname === current.pathname && destination.search === current.search) {
                history.replaceState(null, '', destination);
                window.location.reload();
            } else {
                window.location.assign(destination);
            }
        } else {
            submission.button.disabled = false;
            submission.button.focus();
        }
    }

    async function record() {
        pending = true;
        submission.button.disabled = true;
        delete dialog.dataset.paymentConfirmed;
        showState('loading', initialTitle, initialStatus);
        if (!dialog.open) dialog.showModal();
        const showResultAfter = performance.now() + 5000;
        const request = new AbortController();
        const timeout = setTimeout(() => request.abort(), 15000);
        try {
            const response = await fetch(submission.url, {
                method: 'POST',
                body: submission.fields,
                headers: { Accept: 'application/json' },
                signal: request.signal,
            });
            const data = await response.json();
            if (!response.ok || !data.next) {
                const retryable = response.status >= 500 || response.ok;
                const message = data.errors ? Object.values(data.errors).flat().join(' ') : data.message;
                showState('error', retryable ? 'Payment not confirmed' : 'Payment could not be recorded',
                    retryable ? 'Retry this same request to check or finish recording the payment.'
                        : (message || 'Review the payment details and try again.'));
                retry.hidden = !retryable;
                (retryable ? retry : close).focus();
                return;
            }

            const amounts = data.amounts.map(({amount, currency}) => amount + ' ' + currency).join(' + ');
            clearTimeout(timeout);
            const remaining = showResultAfter - performance.now();
            if (remaining > 0) await new Promise(resolve => setTimeout(resolve, remaining));
            if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                dialog.dataset.paymentConfirmed = '';
                await new Promise(resolve => setTimeout(resolve, 350));
            }
            next = data.next;
            if (data.receipt) {
                receipt.href = data.receipt;
                showState('success', 'Payment recorded successfully!', amounts, true);
                receipt.focus();
            } else {
                showState('coverage', 'Tuition coverage recorded', 'No payment was due for this invoice.');
                close.focus();
            }
        } catch {
            showState('error', 'Payment not confirmed', 'Retry this same request to check or finish recording the payment.');
            retry.hidden = false;
            retry.focus();
        } finally {
            clearTimeout(timeout);
            pending = false;
        }
    }

    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        dismiss();
    });
    close.addEventListener('click', dismiss);
    retry.addEventListener('click', record);
    document.addEventListener('submit', event => {
        const form = event.target.closest('[data-payment-record]');
        if (!form || event.defaultPrevented) return;
        event.preventDefault();
        if (pending || next) return;

        submission = {url: form.action, fields: new FormData(form), button: form.querySelector('button[type="submit"]')};
        record();
    });
})();

(() => {
    const section = document.querySelector('#student-payment-quote');
    if (!section) return;
    const states = new WeakMap();

    function showRequestLimit(panel) {
        panel.querySelector('[data-bakong-start]').hidden = true;
        panel.querySelector('[data-bakong-check]').hidden = true;
        panel.querySelector('[data-bakong-qr]').hidden = true;
        panel.querySelector('[data-bakong-status]').textContent = '';
        panel.querySelector('[data-bakong-limit]').hidden = false;
        delete panel.dataset.bakongError;
    }

    function startCountdown(panel, state, seconds) {
        const timer = panel.querySelector('[data-bakong-timer]');
        const time = panel.querySelector('[data-bakong-time]');
        const deadline = Date.now() + seconds * 1000;
        function tick() {
            clearTimeout(state.expiryTimer);
            if (!panel.isConnected) return;
            const remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
            time.textContent = Math.floor(remaining / 60) + ':' + String(remaining % 60).padStart(2, '0');
            timer.style.setProperty('--qr-time-remaining', Math.max(0, deadline - Date.now()) / 60000);
            timer.hidden = remaining === 0;
            if (remaining > 0) {
                state.expiryTimer = setTimeout(tick, Math.min(250, deadline - Date.now()));
                return;
            }
            panel.querySelector('[data-bakong-qr]').hidden = true;
            panel.querySelector('[data-bakong-status]').textContent = 'QR expired. Checking for a payment…';
            check(panel, state);
        }
        tick();
    }

    function openConfirmation(preview, data, amount, result) {
        const dialog = preview.querySelector('[data-bakong-confirmation]');
        if (typeof dialog?.showModal !== 'function') {
            result.querySelector('h3').focus();
            return;
        }
        dialog.querySelector('[data-bakong-confirmation-reference]').textContent = data.transactionReference;
        dialog.querySelector('[data-bakong-confirmation-date]').textContent = data.recordedAt;
        dialog.querySelector('[data-bakong-confirmation-amount]').textContent = amount;
        dialog.querySelector('[data-bakong-confirmation-receipt]').href = data.receipt;
        const download = new URL(data.receipt, location.href);
        download.searchParams.set('print', '1');
        dialog.querySelector('[data-bakong-confirmation-download]').href = download;
        dialog.querySelector('[data-bakong-close]').onclick = () => dialog.close();
        const motion = dialog.querySelector('[data-bakong-motion]');
        function setMotion(enabled) {
            dialog.dataset.motion = enabled ? 'playing' : 'paused';
            motion.textContent = enabled ? motion.dataset.pauseLabel : motion.dataset.playLabel;
        }
        setMotion(!matchMedia('(prefers-reduced-motion: reduce)').matches);
        motion.onclick = () => setMotion(dialog.dataset.motion !== 'playing');
        dialog.addEventListener('close', () => result.querySelector('[data-bakong-receipt]').focus(), { once: true });
        dialog.showModal();
        dialog.scrollTop = 0;
        dialog.querySelector('h2').focus({ preventScroll: true });
    }

    async function request(panel, attempt, checkAvailability = false) {
        const form = panel.closest('form');
        const fields = new FormData(form);
        fields.delete('reference');
        if (panel.dataset.bakongResume) {
            fields.set('resume', panel.dataset.bakongResume);
            delete panel.dataset.bakongResume;
        }
        if (attempt) fields.set('attempt', attempt);
        if (checkAvailability) fields.set('check_availability', '1');
        const response = await fetch(panel.dataset.bakongUrl, {
            method: 'POST',
            body: fields,
            headers: { Accept: 'application/json' },
        });
        const data = await response.json();
        if (!response.ok) {
            const error = new Error(data.errors ? Object.values(data.errors).flat().join(' ') : 'Bakong could not check this payment.');
            error.requestLimited = Boolean(data.errors?.bakong_limit);
            throw error;
        }
        return data;
    }

    async function check(panel, state) {
        clearTimeout(state.timer);
        if (!panel.isConnected || state.busy) return;
        const status = panel.querySelector('[data-bakong-status]');
        const image = panel.querySelector('[data-bakong-qr]');
        const retry = panel.querySelector('[data-bakong-check]');
        state.busy = true;
        retry.hidden = true;
        delete panel.dataset.bakongError;
        try {
            const data = await request(panel, state.attempt);
            if (data.receipt) {
                clearTimeout(state.expiryTimer);
                panel.querySelector('[data-bakong-timer]').hidden = true;
                image.hidden = true;
                panel.querySelector('[data-bakong-start]').hidden = true;
                status.textContent = 'Payment confirmed.';
                const preview = panel.closest('[data-payment-preview]');
                const result = preview.querySelector('[data-bakong-success]');
                const amount = data.amounts
                    .map(({ amount, currency }) => amount + ' ' + currency).join(' + ');
                result.querySelector('[data-bakong-paid-amount]').textContent = amount;
                result.querySelector('[data-bakong-receipt]').href = data.receipt;
                result.hidden = false;
                if (panel.isConnected) openConfirmation(preview, data, amount, result);
            } else if (data.status === 'pending') {
                status.textContent = state.previousSelection
                    ? 'The earlier QR for ' + state.amount + ' is still active. Wait for it to expire before generating a QR for the current total.'
                    : state.paymentLabel
                    ? state.paymentLabel + ' Confirm the payment in your banking app after scanning.'
                    : 'Waiting for payment confirmation from Bakong.';
                state.timer = setTimeout(() => check(panel, state), 20000);
            } else if (data.status === 'expired') {
                image.hidden = true;
                clearTimeout(state.expiryTimer);
                panel.querySelector('[data-bakong-timer]').hidden = true;
                retry.hidden = false;
                panel.querySelector('[data-bakong-start]').hidden = data.retryAfter > 0;
                if (data.retryAfter > 0) {
                    status.textContent = 'QR expired. Still checking Bakong for your payment. Please wait.';
                    state.timer = setTimeout(() => check(panel, state), data.retryAfter * 1000);
                } else {
                    status.textContent = 'QR expired. If you already paid, check this payment again before generating another QR.';
                }
            }
        } catch (error) {
            if (error.requestLimited) {
                clearTimeout(state.expiryTimer);
                panel.querySelector('[data-bakong-timer]').hidden = true;
                showRequestLimit(panel);
                return;
            }
            panel.dataset.bakongError = '';
            status.textContent = error.message;
            retry.hidden = false;
        } finally {
            state.busy = false;
        }
    }

    section.addEventListener('click', async event => {
        const button = event.target.closest('[data-bakong-start], [data-bakong-check], [data-bakong-availability]');
        if (!button) return;
        const panel = button.closest('[data-bakong-url]');
        const previous = states.get(panel);
        if (button.matches('[data-bakong-availability]')) {
            const notice = panel.querySelector('[data-bakong-availability-status]');
            button.disabled = true;
            notice.textContent = 'Checking Bakong…';
            try {
                const data = await request(panel, null, true);
                if (data.available) {
                    panel.querySelector('[data-bakong-limit]').hidden = true;
                    const start = panel.querySelector('[data-bakong-start]');
                    start.hidden = false;
                    start.focus();
                }
            } catch (error) {
                notice.textContent = error.requestLimited ? 'Bakong’s daily limit is still in effect.' : error.message;
            } finally {
                button.disabled = false;
            }
            return;
        }
        if (button.matches('[data-bakong-check]')) {
            if (previous) check(panel, previous);
            return;
        }

        const status = panel.querySelector('[data-bakong-status]');
        const image = panel.querySelector('[data-bakong-qr]');
        button.disabled = true;
        delete panel.dataset.bakongError;
        status.textContent = 'Preparing payment QR…';
        try {
            const data = await request(panel);
            const state = { attempt: data.attempt, previousSelection: data.previousSelection, amount: data.amount };
            if (previous) {
                clearTimeout(previous.timer);
                clearTimeout(previous.expiryTimer);
            }
            states.set(panel, state);
            button.hidden = true;
            image.hidden = true;
            if (data.qr) {
                image.src = data.qr;
                image.hidden = false;
                state.paymentLabel = 'Scan to pay ' + data.amount + '.';
                status.textContent = state.paymentLabel;
            }
            if (data.requestLimited) {
                showRequestLimit(panel);
            } else if (data.verificationMessage) {
                if (data.expiresIn > 0) startCountdown(panel, state, data.expiresIn);
                panel.dataset.bakongError = '';
                status.textContent = data.verificationMessage;
                panel.querySelector('[data-bakong-check]').hidden = false;
            } else if (data.qr) {
                startCountdown(panel, state, data.expiresIn);
                state.timer = setTimeout(() => check(panel, state), 20000);
            } else {
                if (data.expiresIn > 0) startCountdown(panel, state, data.expiresIn);
                check(panel, state);
            }
        } catch (error) {
            if (error.requestLimited) {
                showRequestLimit(panel);
                return;
            }
            panel.dataset.bakongError = '';
            status.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });

    const resume = section.querySelector('[data-bakong-resume]');
    if (resume) {
        resume.closest('form').elements.method.value = 'qr';
        resume.querySelector('[data-bakong-start]').click();
        resume.scrollIntoView({ block: 'center' });
    }
})();
