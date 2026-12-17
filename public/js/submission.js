(() => {
    const modal = document.getElementById('submission');
    if (!modal?.showModal || modal.dataset.ready) return;
    modal.dataset.ready = 'true';
    const get = selector => modal.querySelector(selector);
    const motion = matchMedia('(prefers-reduced-motion: reduce)');
    const bar = get('[role=progressbar]');
    const messages = {
        uploading: ['Submitting your file', 'Please wait while we upload your assignment.'],
        processing: ['Processing your submission', 'Please wait while we save your assignment.'],
        success: ['Successfully submitted!', 'Your assignment has been submitted successfully.'],
        failed: ['Submission failed!', "We couldnâ€™t upload your file. Please try again."]
    };
    let form, saved, request, finishTimer, started;

    function state(name) {
        modal.dataset.state = name;
        const busy = ['uploading', 'processing'].includes(name);
        get('.sub-close').disabled = busy;
        get('.sub-meter').hidden = !busy;
        get('.sub-receipt').hidden = name !== 'success';
        get('.sub-failure').hidden = name !== 'failed';
        get('.sub-steps span:nth-child(2) i').className = 'bi bi-' + (name === 'processing' ? 'check-lg' : 'cloud-arrow-up-fill');
        get('#sub-title').textContent = messages[name][0];
        get('#sub-note').textContent = messages[name][1];
        if (!busy) get(name === 'success' ? '.sub-receipt button' : '[data-retry]').focus({preventScroll:true});
    }

    function progress(value) {
        bar.setAttribute('aria-valuenow', value);
        bar.style.setProperty('--percent', value + '%');
        bar.querySelector('b').textContent = value + '%';
        bar.classList.toggle('filled', value >= 94);
    }

    function processing() {
        if (modal.dataset.state !== 'uploading') return;
        progress(100);
        state('processing');
    }

    function fail(message, network = false) {
        get('.sub-failure .sub-card i').className = network ? 'bi bi-wifi-off' : 'bi bi-exclamation-circle';
        get('.sub-failure span').textContent = message;
        state('failed');
    }

    function submit() {
        if (request || finishTimer || modal.classList.contains('closing')) return;
        state('uploading');
        progress(0);
        if (!modal.open) modal.showModal();
        modal.focus({preventScroll:true});
        started = performance.now();
        const file = form.elements.file.files[0];
        if (!file) return fail('Choose a file before submitting.');
        if (file.size > 2097152) return fail('Choose a file no larger than 2 MB.');

        const xhr = request = new XMLHttpRequest();
        xhr.open('POST', form.action);
        xhr.responseType = 'json';
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.timeout = 90000;
        xhr.upload.onprogress = event => {
            if (event.lengthComputable && event.total) progress(Math.floor(event.loaded * 100 / event.total));
        };
        xhr.upload.onload = processing;
        xhr.onerror = xhr.onabort = xhr.ontimeout = () => {
            request = null;
            fail('Upload interrupted. Check your connection and try again.', true);
        };
        xhr.onload = () => {
            request = null;
            const data = xhr.response;
            if (xhr.status !== 200 || !data?.download || !data.filename || !data.submittedAt || !Number.isInteger(data.size)) {
                const errors = {
                    401: 'Sign in again to submit your file.',
                    403: 'You do not have permission to submit this assignment.',
                    404: 'This assignment is no longer available.',
                    413: 'Choose a file no larger than 2 MB.',
                    419: 'Your session expired. Refresh the page and sign in again.',
                    429: 'Too many requests. Wait a moment before trying again.'
                };
                return fail(data?.errors?.file?.[0] || errors[xhr.status] || 'The server could not confirm your submission. Please try again.');
            }
            processing();
            saved = data;
            get('.sub-card strong').textContent = data.filename;
            get('.sub-card small').textContent = data.size >= 1048576 ? (data.size / 1048576).toFixed(2) + ' MB'
                : data.size >= 1024 ? (data.size / 1024).toFixed(1) + ' KB' : data.size + ' bytes';
            get('.sub-receipt span').textContent = data.submittedAt;
            // Let the entry and progress transitions finish even on a local connection.
            finishTimer = setTimeout(() => {
                finishTimer = null;
                state('success');
            }, motion.matches ? 0 : Math.max(400, 900 - (performance.now() - started)));
        };
        xhr.send(new FormData(form));
    }

    function updateWork() {
        const work = form.closest('.study-work');
        work.querySelector('.study-exit')?.remove();
        work.querySelector('.study-progress .study-pill').textContent = 'Submitted';
        work.querySelectorAll('.study-progress li').forEach(step => {
            step.classList.add('passed');
            step.removeAttribute('aria-current');
            if (!step.nextElementSibling) step.setAttribute('aria-current', 'step');
        });
        work.querySelector('.study-dates div:last-child dd').textContent = saved.submittedAt;
        const link = work.querySelector('.study-upload a[download]');
        link.href = saved.download;
        work.querySelector('[data-student-score]')?.remove();
        link.querySelector('b').textContent = saved.filename;
        link.closest('.study-receipt').hidden = false;
        work.querySelector('.study-withdraw')?.removeAttribute('open');
        form.querySelector('button').lastChild.textContent = ' Replace file';
        form.reset();
    }

    function close() {
        if (request || finishTimer || modal.classList.contains('closing')) return;
        modal.classList.add('closing');
        setTimeout(() => {
            if (saved) updateWork();
            saved = null;
            modal.close();
            modal.classList.remove('closing');
            const button = form.querySelector('button');
            button.disabled = false;
            button.focus({preventScroll:true});
            form = null;
        }, motion.matches ? 0 : 250);
    }

    for (let i = 0; i < 22; i++) {
        const spark = document.createElement('i');
        const angle = i * 2.4;
        spark.style.setProperty('--x', Math.cos(angle) * (95 + i % 4 * 15) + 'px');
        spark.style.setProperty('--y', Math.sin(angle) * 68 + 'px');
        spark.style.animationDelay = i * 32 + 'ms';
        get('.sub-sparks').append(spark);
    }
    modal.addEventListener('cancel', event => { event.preventDefault(); close(); });
    modal.querySelectorAll('[data-close]').forEach(button => button.addEventListener('click', close));
    get('[data-retry]').addEventListener('click', submit);
    const profiles = document.querySelector('[data-assignment-profiles]');
    profiles.addEventListener('click', event => {
        const details = event.target.closest('[data-cancel-withdraw]')?.closest('details');
        if (details) {
            details.open = false;
            details.querySelector('summary').focus();
        }
    });
    profiles.addEventListener('submit', event => {
        if (event.target.matches('[data-withdraw]')) return;
        if (!event.target.matches('.study-upload form')) return;
        event.preventDefault();
        if (form) return;
        form = event.target;
        form.querySelector('button').disabled = true;
        submit();
    });
})();
