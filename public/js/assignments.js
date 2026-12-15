(() => {
    const dialog = document.getElementById('aw-dialog');
    if (dialog) {
        const form = dialog.querySelector('form');
        const classes = form.querySelector('#aw-class');
        if (classes) {
            const subject = form.querySelector('#aw-subject');
            const program = form.querySelector('#aw-program');
            const subjects = [...subject.options];
            const options = [...classes.options];
            const all = options.find(option => option.value === 'all');
            let scoped;
            function filterSubjects() {
                scoped = options.filter(option => option !== all && (!program || option.dataset.program === program.value));
                if (program) {
                    const empty = scoped.length === 0;
                    const message = form.querySelector('#aw-unavailable');
                    message.hidden = !empty;
                    message.textContent = empty
                        ? 'No classes with assigned subjects are linked to you in ' + program.value + '. Ask your administrator to check your teaching assignments.'
                        : '';
                    form.querySelector('#aw-targets').hidden = empty;
                    form.querySelector('#aw-publish').disabled = empty;
                    subject.disabled = classes.disabled = empty;
                    if (empty) {
                        classes.replaceChildren();
                        subject.replaceChildren();
                        return;
                    }
                }
                const khmer = scoped[0].dataset.program === 'Khmer';
                form.querySelector('#aw-subject-label').hidden = subject.disabled = !khmer;
                const names = new Set(scoped.map(option => option.dataset.subject));
                const previous = subject.value;
                subject.replaceChildren(...subjects.filter(option => names.has(option.value)));
                if (names.has(previous)) subject.value = previous;
                filterClasses();
            }
            function filterClasses(reset = false) {
                const current = classes.selectedOptions[0];
                const available = subject.disabled ? scoped : scoped.filter(option => option.dataset.subject === subject.value);
                const selected = available.includes(current) ? current :
                    available.find(option => option.dataset.class === current?.dataset.class);
                available.forEach(option => option.disabled = false);
                if (all && available.length > 1) {
                    all.textContent = 'All classes (' + available.length + ')';
                    classes.replaceChildren(all, ...available);
                    if (!reset && current === all) {
                        classes.value = 'all';
                        return;
                    }
                } else {
                    classes.replaceChildren(...available);
                }
                classes.value = selected?.value ?? available[0].value;
                if (program) {
                    const single = new Set(scoped.map(option => option.dataset.class)).size === 1;
                    const label = form.querySelector('#aw-single-class');
                    classes.hidden = single;
                    label.hidden = !single;
                    label.textContent = single ? ' · ' + available[0].textContent : '';
                }
            }
            program?.addEventListener('change', () => {
                classes.selectedIndex = -1;
                filterSubjects();
            });
            subject.addEventListener('change', () => filterClasses(true));
            filterSubjects();
        }
        function format() {
            const team = form.elements.mode.value === 'team';
            form.querySelector('#aw-limit').hidden = !team;
            form.elements.team_size.disabled = !team;
        }
        form.addEventListener('change', format);
        format();
        document.getElementById('aw-create').addEventListener('click', () => dialog.showModal());
        dialog.querySelectorAll('[data-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
        dialog.addEventListener('close', () => {
            if (dialog.dataset.return) location.assign(dialog.dataset.return);
        });
        if (dialog.dataset.open === '1') dialog.showModal();
    }

    function initializeProfiles() {
        document.querySelectorAll('.aw-members img[data-avatar]').forEach(image => {
            const fallback = () => {
                if (image.getAttribute('src') !== image.dataset.avatar) image.src = image.dataset.avatar;
            };
            image.addEventListener('error', fallback, {once: true});
            if (image.complete && !image.naturalWidth) fallback();
        });
        document.querySelectorAll('.aw-profile').forEach(profile => {
            const target = document.getElementById(location.hash.slice(1));
            if (target && profile.contains(target)) profile.open = true;
            const badge = profile.querySelector('[data-count]');
            if (!badge) return;
            async function markRead() {
                if (!profile.open || !badge.isConnected || badge.dataset.pending) return;
                badge.dataset.pending = 'true';
                try {
                    const response = await fetch(profile.closest('[data-read-url]').dataset.readUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json', Accept: 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                        },
                        body: JSON.stringify({ids: JSON.parse(profile.dataset.unread)})
                    });
                    if (response.status === 204 && badge.isConnected) {
                        badge.remove();
                        document.dispatchEvent(new Event('assignments-read'));
                        const sidebar = document.querySelector('[data-assignment-count]');
                        if (!sidebar) return;
                        const remaining = [...document.querySelectorAll('.aw-profile [data-count]')]
                            .reduce((sum, item) => sum + Number(item.textContent), 0);
                        if (!remaining) return sidebar.remove();
                        sidebar.textContent = remaining;
                        sidebar.setAttribute('aria-label', remaining + ' unread assignments');
                    }
                } catch {
                    // Keep the badge so reopening the profile retries the acknowledgement.
                } finally {
                    delete badge.dataset.pending;
                }
            }
            profile.addEventListener('toggle', markRead);
            if (profile.open) markRead();
        });
    }
    initializeProfiles();
    const inbox = document.querySelector('[data-assignment-profiles]');
    inbox?.addEventListener('assignment-profiles-updated', initializeProfiles);
    inbox?.addEventListener('click', async event => {
        const button = event.target.closest('[data-copy-work]');
        if (!button) return;
        const url = new URL(location.href);
        url.hash = button.closest('article').id;
        try {
            await navigator.clipboard.writeText(url.href);
            button.querySelector('i').className = 'bi bi-check-lg';
            setTimeout(() => button.querySelector('i').className = 'bi bi-link-45deg', 1800);
        } catch {
            window.prompt('Copy assignment link', url.href);
        }
    });
    inbox?.addEventListener('change', event => {
        const input = event.target;
        if (!input.matches('input[name=pdf]')) return;
        input.setCustomValidity(input.files[0]?.size > 2 * 1024 * 1024 ? 'Choose a PDF of 2 MB or less.' : '');
        input.reportValidity();
    });
})();
