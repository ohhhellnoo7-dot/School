document.querySelector('[data-open-payroll-status]')?.showModal();

document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-payroll-status-dialog]');
    if (trigger) document.getElementById(trigger.getAttribute('aria-controls'))?.showModal();
});

let payrollStatusRequest;
async function loadPayrollStatus(url, trigger) {
    const dialog = document.getElementById('payroll-status-unrecorded');
    if (!dialog) return;

    payrollStatusRequest?.abort();
    const request = new AbortController();
    payrollStatusRequest = request;
    if (!dialog.open) dialog.showModal();

    const previousMessage = dialog.querySelector('[data-payroll-status-message]');
    previousMessage?.remove();
    const message = document.createElement('p');
    message.dataset.payrollStatusMessage = '';
    message.setAttribute('role', 'status');
    message.textContent = 'Loading salary?';
    dialog.querySelector('header').after(message);
    dialog.setAttribute('aria-busy', 'true');

    try {
        const response = await fetch(url, { signal: request.signal });
        if (!response.ok) throw new Error();
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const replacement = page.getElementById(dialog.id);
        if (!replacement) throw new Error();
        if (request.signal.aborted || !dialog.open || !dialog.isConnected) return;
        const focusSelector = trigger?.matches('[data-load-payroll-status]')
            ? '[data-load-payroll-status]' : '[data-payroll-status-month] button[type="submit"]';
        dialog.replaceChildren(...replacement.childNodes);
        (dialog.querySelector(focusSelector) ?? dialog.querySelector('.btn-close'))?.focus();
    } catch (error) {
        if (error.name !== 'AbortError') message.textContent = 'Could not load this salary month. Try again.';
    } finally {
        if (payrollStatusRequest === request) {
            dialog.removeAttribute('aria-busy');
            if (!dialog.open) message.remove();
        }
    }
}

document.addEventListener('click', event => {
    const link = event.target.closest('a[data-load-payroll-status]');
    if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    loadPayrollStatus(link.href, link);
});

document.addEventListener('submit', event => {
    const form = event.target.closest('[data-payroll-status-month]');
    if (!form) return;
    event.preventDefault();
    const url = new URL(form.action);
    url.search = new URLSearchParams(new FormData(form)).toString();
    loadPayrollStatus(url, event.submitter);
});

document.querySelectorAll('[data-salary-search]').forEach((form) => {
    let timer;
    let controller;
    const paymentsInProgress = new Set();
    const results = document.getElementById('salary-search-results');
    const update = async (afterPayment = false) => {
        clearTimeout(timer);
        controller?.abort();
        controller = new AbortController();
        const signal = controller.signal;
        const url = new URL(form.action || window.location.href);
        url.search = new URLSearchParams(new FormData(form)).toString();
        if (afterPayment) {
            const current = new URL(window.location.href);
            if (current.searchParams.has('page') && ['month', 'search', 'withdrawal'].every(
                key => (current.searchParams.get(key) ?? form.elements.namedItem(key)?.defaultValue ?? '') === (url.searchParams.get(key) ?? ''),
            )) {
                url.searchParams.set('page', current.searchParams.get('page'));
            }
        } else {
            results.setAttribute('aria-busy', 'true');
        }
        try {
            const response = await fetch(url, { signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error('Search failed');
            const documentResult = new DOMParser().parseFromString(await response.text(), 'text/html');
            const replacement = documentResult.getElementById('salary-search-results');
            if (!replacement) throw new Error('Search results unavailable');
            if (signal.aborted) return;
            const scrollLeft = results.querySelector('.table-responsive')?.scrollLeft ?? 0;
            const scrollY = window.scrollY;
            results.innerHTML = replacement.innerHTML;
            results.querySelectorAll('form[data-payroll-pay]').forEach(paymentForm => {
                if (paymentsInProgress.has(paymentForm.action)) {
                    paymentForm.querySelector('button[type="submit"]').disabled = true;
                }
            });
            for (const id of ['salary-teacher-count', 'salary-payroll-month', 'salary-payroll-metrics', 'salary-payroll-overview', 'salary-monthly-attendance', 'salary-teacher-reports', 'salary-export', 'salary-weekend-calendar']) {
                const current = document.getElementById(id);
                const updated = documentResult.getElementById(id);
                if (current && updated) current.replaceWith(updated);
            }
            document.getElementById('salary-rate-weekend')?.dispatchEvent(new Event('input'));
            const automaticDays = document.querySelector('#weekend-estimate-days option[value="auto"]');
            const updatedDays = documentResult.querySelector('#weekend-estimate-days option[value="auto"]');
            if (automaticDays && updatedDays) {
                automaticDays.textContent = updatedDays.textContent;
                automaticDays.dataset.count = updatedDays.dataset.count;
                automaticDays.parentElement.dispatchEvent(new Event('input'));
            }
            window.history.replaceState({}, '', url);
            if (afterPayment) {
                results.querySelector('.table-responsive').scrollLeft = scrollLeft;
                window.scrollTo({top: scrollY, behavior: 'instant'});
            }
        } catch (error) {
            if (error.name !== 'AbortError' && !afterPayment) window.location.assign(url);
        } finally {
            if (!signal.aborted) results.removeAttribute('aria-busy');
        }
    };
    const refreshAfterPayment = () => update(true);
    document.addEventListener('toggle', async event => {
        const details = event.target;
        if (!details.matches('[data-previous-salary]')) return;
        const contentRow = details.closest('tr')?.nextElementSibling;
        const inlineContentRow = contentRow?.matches('.payroll-inline-payment-row') ? contentRow : null;
        if (inlineContentRow) inlineContentRow.hidden = !details.open;
        if (!details.open || details.dataset.loaded) return;
        details.dataset.loaded = 'true';
        const content = inlineContentRow?.querySelector('[data-previous-salary-content]')
            ?? details.querySelector('[data-previous-salary-content]');
        if (!content) return;
        content.textContent = 'Loading salary?';
        try {
            const response = await fetch(details.dataset.url);
            if (!response.ok) throw new Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const payment = page.getElementById('salary-payment');
            if (!payment || Number(payment.elements.expected_total_cents.value) <= 0) {
                content.textContent = 'No payable salary for this month.';
                return;
            }
            if (details.closest('#payroll-status-unrecorded')) {
                const confirmation = payment.querySelector('[name="confirm"]');
                if (confirmation) confirmation.checked = true;
            }
            const prefix = new URL(details.dataset.url).pathname.split('/').pop() + '-' + payment.elements.month.value;
            payment.removeAttribute('id');
            for (const input of payment.querySelectorAll('[id]')) {
                const label = payment.querySelector(`label[for="${input.id}"]`);
                input.id += '-' + prefix;
                if (label) label.htmlFor = input.id;
            }
            payment.setAttribute('data-payroll-pay', '');
            const button = payment.querySelector('button');
            button.type = 'submit';
            button.textContent = 'Pay';
            if (details.closest('#payroll-status-unrecorded')) {
                const progress = document.createElement('p');
                progress.className = 'mb-0';
                progress.dataset.payrollPaymentProgress = '';
                progress.setAttribute('role', 'status');
                progress.textContent = 'Recording payment…';
                payment.hidden = true;
                payment.dataset.payrollAutoPay = 'true';
                content.replaceChildren(progress, payment);
                payment.requestSubmit();
            } else {
                content.replaceChildren(payment);
            }
        } catch {
            delete details.dataset.loaded;
            content.textContent = 'Could not load the salary. Close and reopen to try again.';
        }
    }, true);

    document.addEventListener('submit', async event => {
        const paymentForm = event.target.closest('form[data-payroll-pay]');
        if (!paymentForm || event.defaultPrevented) return;
        event.preventDefault();
        const dialog = paymentForm.closest('#payroll-status-unrecorded');
        const paymentScope = dialog ?? results;
        const action = paymentForm.action;
        if (paymentsInProgress.has(action)) return;

        paymentsInProgress.add(action);
        paymentForm.querySelector('button[type="submit"]').disabled = true;
        paymentForm.querySelector('[role="alert"]')?.remove();
        const currentPaymentForm = () => [...paymentScope.querySelectorAll('form[data-payroll-pay]')].find(
            candidate => candidate.action === action && candidate.elements.month.value === paymentForm.elements.month.value,
        );
        try {
            const response = await fetch(action, {
                method: 'POST',
                body: new FormData(paymentForm),
                headers: {Accept: 'application/json'},
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || !data.status) {
                throw new Error(Object.values(data.errors ?? {}).flat()[0] ?? data.message ?? '');
            }
            const current = currentPaymentForm();
            const previousSalary = current?.closest('[data-previous-salary]');
            if (dialog) {
                current?.closest('tr')?.remove();
            } else if (previousSalary) {
                previousSalary.remove();
            } else if (current) {
                const badge = current.parentElement.querySelector('.status-badge');
                badge.textContent = data.status;
                badge.classList.replace('pending', 'paid');
                const row = current.closest('tr');
                const body = row.parentElement;
                const firstNumber = Number(body.querySelector('.payroll-row-number').textContent);
                current.remove();
                body.append(row);
                body.querySelectorAll('.payroll-row-number').forEach((number, index) => {
                    number.textContent = firstNumber + index;
                });
            }
            if ('BroadcastChannel' in window) {
                const channel = new BroadcastChannel('teacher-payroll-payments');
                channel.postMessage(paymentForm.elements.month.value);
                channel.close();
            }
            if (dialog?.open && dialog.isConnected) {
                const monthForm = dialog.querySelector('[data-payroll-status-month]');
                const url = new URL(monthForm.action);
                url.search = new URLSearchParams(new FormData(monthForm)).toString();
                dialog.addEventListener('close', refreshAfterPayment, {once: true});
                await loadPayrollStatus(url);
            } else {
                await update(true);
            }
        } catch (error) {
            const current = currentPaymentForm();
            if (current) {
                if (current.dataset.payrollAutoPay === 'true') {
                    current.hidden = false;
                    current.parentElement.querySelector('[data-payroll-payment-progress]')?.remove();
                    delete current.dataset.payrollAutoPay;
                }
                const message = document.createElement('small');
                message.className = 'd-block text-danger mt-1';
                message.setAttribute('role', 'alert');
                message.textContent = error.message || 'Could not record payment. Check the payment status before trying again.';
                current.append(message);
            }
        } finally {
            paymentsInProgress.delete(action);
            const button = currentPaymentForm()?.querySelector('button[type="submit"]');
            if (button) button.disabled = false;
        }
    });
    form.addEventListener('submit', (event) => { event.preventDefault(); update(); });
    form.querySelector('[name="search"]').addEventListener('input', () => {
        clearTimeout(timer);
        controller?.abort();
        timer = setTimeout(update, 300);
    });
    form.querySelectorAll('input[type="month"], input[type="date"]').forEach((input) => input.addEventListener('change', () => {
        form.querySelector('[name="withdrawal"]')?.remove();
        update();
    }));
});

document.querySelectorAll('#salary-rates-dialog').forEach((dialog) => {
    const views = [...dialog.querySelectorAll('[data-salary-view]')];
    const switchView = (active) => {
        views.forEach((button) => {
            const selected = button === active;
            button.setAttribute('aria-pressed', String(selected));
            button.classList.toggle('btn-primary', selected);
            button.classList.toggle('btn-outline-primary', !selected);
            document.getElementById(button.getAttribute('aria-controls')).hidden = !selected;
        });
    };
    views.forEach((button) => button.addEventListener('click', () => switchView(button)));
    dialog.addEventListener('invalid', (event) => {
        const panel = event.target.closest('#salary-weekday, #salary-weekend');
        if (panel?.hidden) switchView(views.find((button) => button.getAttribute('aria-controls') === panel.id));
    }, true);
    const weekendRate = dialog.querySelector('#salary-rate-weekend');
    const weekendCurrency = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });
    const updateWeekendPreview = () => {
        dialog.querySelectorAll('[data-weekend-pay-hours]').forEach((cell) => {
            cell.textContent = weekendRate.validity.valid
                ? weekendCurrency.format(weekendRate.valueAsNumber * Number(cell.dataset.weekendPayHours))
                : '—';
        });
    };
    weekendRate.addEventListener('input', updateWeekendPreview);
    updateWeekendPreview();
    if (weekendRate.classList.contains('is-invalid')) {
        switchView(views.find((button) => button.dataset.salaryView === 'weekend'));
    }
    const weekdayRate = dialog.querySelector('#salary-rate-weekday_hourly');
    const hours = dialog.querySelector('#weekday-preview-hours');
    const days = dialog.querySelector('#weekday-preview-days');
    const preview = dialog.querySelector('#weekday-pay-preview');
    const inputs = [weekdayRate, hours, days];
    const updatePreview = () => {
        if (inputs.some((input) => !input.validity.valid || !Number.isFinite(input.valueAsNumber))) {
            preview.value = '';
            return;
        }

        const rate = weekdayRate.valueAsNumber;
        const daily = rate * hours.valueAsNumber;
        preview.value = `${weekendCurrency.format(rate)}/h × ${hours.valueAsNumber} h = ${weekendCurrency.format(daily)}/day. ${weekendCurrency.format(daily)} × ${days.valueAsNumber} days = ${weekendCurrency.format(daily * days.valueAsNumber)}.`;
    };
    inputs.forEach((input) => input.addEventListener('input', updatePreview));
    updatePreview();
    document.querySelector('[data-edit-salary-rates]').addEventListener('click', () => dialog.showModal());
    dialog.querySelector('[data-cancel-salary-rates]').addEventListener('click', () => dialog.close());
    if (dialog.hasAttribute('data-reopen')) dialog.showModal();
});
