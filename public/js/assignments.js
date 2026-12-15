(() => {
    const dialog = document.getElementById('aw-dialog');
    if (dialog) {
        const form = dialog.querySelector('form');
        const classes = form.querySelector('#aw-class');
        if (classes) {
            const subject = form.querySelector('#aw-subject');
            const options = [...classes.options];
            const all = options.find(option => option.value === 'all');
            function filterClasses() {
                const current = classes.selectedOptions[0];
                const available = options.filter(option => option.dataset.subject === subject.value);
                const selected = available.includes(current) ? current :
                    available.find(option => option.dataset.class === current?.dataset.class);
                available.forEach(option => option.disabled = false);
                if (all && available.length > 1) {
                    all.textContent = 'All classes (' + available.length + ')';
                    classes.replaceChildren(all, ...available);
                    if (current === all) {
                        classes.value = 'all';
                        return;
                    }
                } else {
                    classes.replaceChildren(...available);
                }
                classes.value = selected?.value ?? available[0].value;
            }
            subject.addEventListener('change', filterClasses);
            filterClasses();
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
