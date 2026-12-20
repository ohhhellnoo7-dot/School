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
                    const draft = form.querySelector('[name=publication_state]');
                    if (draft) draft.disabled = empty;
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

    const inbox = document.querySelector('[data-assignment-profiles]');
    const periodPicker = document.querySelector('.study-periods .ex-period');
    const periodButton = periodPicker?.querySelector('.ex-year');
    const notices = document.querySelector('[data-month-notices]');
    const choosePeriod = period => periodPicker.dispatchEvent(new CustomEvent('choose-period', {detail: period}));
    function updatePeriods() {
        if (!periodPicker) return;
        const year = periodPicker.querySelector('select');
        const counts = new Map();
        const groups = [...inbox.querySelectorAll('[data-study-month]')];
        periodPicker.hidden = !groups.length;
        document.querySelector('[data-month-empty]').hidden = groups.length > 0;
        const periods = groups.map(group => group.dataset.studyMonth);
        if (periods.length && !periods.includes(periodButton.value)) {
            periodButton.value = periods.includes(inbox.dataset.current) ? inbox.dataset.current : periods[0];
            periodButton.querySelector('span').textContent = periodLabel(periodButton.value);
        }
        const years = [...new Set(periods.map(period => period.slice(0, 4)))];
        if (years.join() !== [...year.options].map(option => option.value).join()) {
            const previous = year.value;
            year.replaceChildren(...years.map(start => new Option(start, start)));
            year.value = years.includes(previous) ? previous : periodButton.value.slice(0, 4);
            periodPicker.dispatchEvent(new Event('calendar-years-updated'));
        }
        for (const group of groups) {
            const period = group.dataset.studyMonth;
            group.hidden = period !== periodButton.value;
            const unread = [...group.querySelectorAll('[data-count]')]
                .reduce((sum, badge) => sum + Number(badge.textContent), 0);
            counts.set(period, unread);
        }
        const selectedUnread = counts.get(periodButton.value);
        if (selectedUnread) periodButton.dataset.new = selectedUnread;
        else delete periodButton.dataset.new;
        for (const button of periodPicker.querySelectorAll('.ex-months button')) {
            const count = counts.get(year.value + '-' + button.value);
            button.hidden = count === undefined;
            if (count) button.dataset.new = count;
            else delete button.dataset.new;
            button.setAttribute('aria-description', count ? count + ' unread assignments' : count === 0 ? 'Assignments available' : 'No assignments');
        }
        const signature = JSON.stringify([periodButton.value, ...counts]);
        if (notices.dataset.signature === signature) return;
        notices.dataset.signature = signature;
        notices.replaceChildren();
        for (const [period, count] of counts) {
            if (period === periodButton.value) continue;
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = periodLabel(period) + (count ? ' · ' + count + ' new' : '');
            button.onclick = () => choosePeriod(period);
            notices.append(button);
        }
    }
    function periodLabel(period) {
        return new Date(period + '-01T12:00:00').toLocaleDateString('en', {month:'long', year:'numeric'});
    }
    periodPicker?.addEventListener('calendar-painted', updatePeriods);
    periodButton?.addEventListener('change', updatePeriods);
    inbox?.addEventListener('assignment-month-changed', event => {
        periodPicker.querySelector('select').dataset.initialYear = inbox.dataset.current.slice(0, 4);
        if (periodButton.value === event.detail && inbox.querySelector('[data-study-month="' + inbox.dataset.current + '"]')) {
            choosePeriod(inbox.dataset.current);
        }
    });
    const picker = document.getElementById('study-picker');
    const exitDialog = document.getElementById('study-exit-dialog');
    async function changeTeam(form, submitter) {
        if (inbox.dataset.changingTeam) return;
        const body = new FormData(form);
        if (submitter) body.set('team', submitter.value);
        const teams = form.closest('.aw-teams');
        teams.querySelector('[role="alert"]')?.remove();
        inbox.dataset.changingTeam = 'true';
        const buttons = teams.querySelectorAll('button:enabled');
        buttons.forEach(button => button.disabled = true);
        try {
            const response = await fetch(form.action, {
                method: 'POST', body, headers: {Accept: 'application/json'},
                signal: AbortSignal.timeout(15000)
            });
            if (response.status !== 204) {
                const data = await response.json().catch(() => null);
                throw new Error(data?.errors?.team?.[0] || 'Could not update your team. Please try again.');
            }
        } catch (error) {
            const notice = document.createElement('p');
            notice.setAttribute('role', 'alert');
            notice.className = 'text-danger';
            notice.textContent = error.message;
            teams.prepend(notice);
        } finally {
            delete inbox.dataset.changingTeam;
            buttons.forEach(button => button.disabled = false);
            document.dispatchEvent(new Event('assignment-team-changed'));
        }
    }
    inbox?.addEventListener('submit', event => {
        if (!event.target.matches('.study-join')) return;
        event.preventDefault();
        changeTeam(event.target, event.submitter || event.target.querySelector('button'));
    });
    if (inbox && exitDialog?.showModal) {
        let leaving;
        inbox.addEventListener('submit', event => {
            if (!event.target.matches('.study-exit')) return;
            event.preventDefault();
            event.stopPropagation();
            leaving = event.target;
            exitDialog.returnValue = '';
            exitDialog.querySelector('h2').textContent = 'Leave Team ' + leaving.dataset.team + '?';
            exitDialog.showModal();
        });
        exitDialog.addEventListener('close', () => {
            if (exitDialog.returnValue === 'leave' && leaving?.isConnected) {
                changeTeam(leaving);
            }
            leaving = null;
        });
    }
    function selectProfile(profile) {
        if (!profile) return;
        profile.open = true;
    }
    function populatePicker() {
        const list = picker.querySelector('[data-profile-list]');
        list.replaceChildren();
        inbox.querySelectorAll('[data-study-month]:not([hidden]) .aw-profile').forEach(profile => {
            const option = document.createElement('button');
            option.type = 'button';
            option.setAttribute('aria-pressed', profile.dataset.teacher === picker.dataset.current);
            option.innerHTML = profile.querySelector('summary').innerHTML;
            option.querySelector('[data-count]')?.removeAttribute('data-count');
            option.onclick = () => {
                picker.close();
                selectProfile(profile);
                history.replaceState(null, '', '#' + profile.querySelector('article').id);
                const tile = profile.querySelector('[data-pick-teacher]');
                tile.focus({preventScroll:true});
                profile.querySelector('article').scrollIntoView({block:'start'});
            };
            list.append(option);
        });
    }
    inbox?.addEventListener('click', event => {
        if (!event.target.closest('[data-pick-teacher]') || !picker?.showModal) return;
        event.preventDefault();
        picker.dataset.current = event.target.closest('.aw-profile').dataset.teacher;
        populatePicker();
        picker.showModal();
    });
    const visibleWork = new IntersectionObserver(entries => {
        for (const entry of entries) {
            if (entry.isIntersecting && !document.hidden) entry.target.dispatchEvent(new Event('work-visible'));
        }
    });
    function initializeProfiles() {
        visibleWork.disconnect();
        updatePeriods();
        if (picker?.open) populatePicker();
        document.querySelectorAll('.aw-members img[data-avatar]').forEach(image => {
            const fallback = () => {
                if (image.getAttribute('src') !== image.dataset.avatar) image.src = image.dataset.avatar;
            };
            image.addEventListener('error', fallback, {once: true});
            if (image.complete && !image.naturalWidth) fallback();
        });
        document.querySelectorAll('.aw-profile').forEach(profile => {
            const badge = profile.querySelector('[data-count]');
            if (!badge) return;
            const unread = new Set(JSON.parse(profile.dataset.unread));
            async function markRead(event) {
                const article = event.currentTarget;
                const id = Number(article.id.slice('assignment-'.length));
                if (!profile.open || !badge.isConnected || article.dataset.pending || article.closest('[hidden]') || !unread.has(id)) return;
                article.dataset.pending = 'true';
                try {
                    const response = await fetch(profile.closest('[data-read-url]').dataset.readUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json', Accept: 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
                        },
                        body: JSON.stringify({ids: [id]})
                    });
                    if (response.status === 204 && badge.isConnected) {
                        unread.delete(id);
                        profile.dataset.unread = JSON.stringify([...unread]);
                        if (unread.size) {
                            badge.textContent = unread.size;
                            badge.setAttribute('aria-label', unread.size + ' unread');
                        } else badge.remove();
                        visibleWork.unobserve(article);
                        updatePeriods();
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
                    delete article.dataset.pending;
                }
            }
            for (const article of profile.querySelectorAll('article.study-work')) {
                if (!unread.has(Number(article.id.slice('assignment-'.length)))) continue;
                article.addEventListener('work-visible', markRead);
                visibleWork.observe(article);
            }
        });
    }
    initializeProfiles();
    function openLinkedWork() {
        const target = document.getElementById(location.hash.slice(1));
        const group = target?.closest('[data-study-month]');
        if (!group) return;
        if (group.hidden) choosePeriod(group.dataset.studyMonth);
        selectProfile(target.closest('.aw-profile'));
        target.scrollIntoView({block:'start'});
    }
    if (inbox) {
        document.addEventListener('visibilitychange', () => {
            if (document.hidden || !inbox.isConnected) return;
            for (const article of inbox.querySelectorAll('[data-study-month]:not([hidden]) .study-work')) {
                visibleWork.unobserve(article);
                visibleWork.observe(article);
            }
        });
        window.addEventListener('hashchange', openLinkedWork);
        if (document.readyState === 'complete') openLinkedWork();
        else window.addEventListener('load', openLinkedWork, {once:true});
    }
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
})();
