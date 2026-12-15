(() => {
    const dialog = document.getElementById('aw-dialog');
    if (dialog) {
        const form = dialog.querySelector('form');
        const classes = form.querySelector('#aw-class');
        const subject = form.elements.subject_id;
        const options = [...subject.options];
        function filterSubjects() {
            const selected = subject.value;
            const available = options.filter(option => option.dataset.class === classes.value);
            available.forEach(option => option.disabled = false);
            subject.replaceChildren(...available);
            subject.value = available.find(option => option.value === selected)?.value ?? available[0].value;
        }
        if (classes) {
            classes.addEventListener('change', filterSubjects);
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

    document.querySelectorAll('.aw-profile').forEach(profile => {
        const target = document.getElementById(location.hash.slice(1));
        if (target && profile.contains(target)) profile.open = true;
        const badge = profile.querySelector('[data-count]');
        if (!badge) return;
        async function markRead() {
            if (!profile.open || !badge.isConnected) return;
            try {
                const response = await fetch(profile.closest('[data-read-url]').dataset.readUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json', Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                    },
                    body: JSON.stringify({ids: JSON.parse(profile.dataset.unread)})
                });
                if (response.status === 204) badge.remove();
            } catch {
                // Keep the badge so reopening the profile retries the acknowledgement.
            }
        }
        profile.addEventListener('toggle', markRead);
        if (profile.open) markRead();
    });
})();
