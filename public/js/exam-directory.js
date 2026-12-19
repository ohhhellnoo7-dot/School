(() => {
    const page = document.querySelector('#exam-directory');
    if (!page) return;
    const cards = [...page.querySelectorAll('.ex-class')];
    const filters = [...page.querySelectorAll('[data-filter]')];
    const search = page.querySelector('[type=search]');
    const subject = page.querySelector('#ex-subject');
    const subjects = new Map(cards.map(card => [card, JSON.parse(card.dataset.subjects)]));
    const setup = page.querySelector('#ex-setup');
    const tabs = [...page.querySelectorAll('[data-mode-button]')];
    const empty = page.querySelector('#ex-empty');
    const scoreMonth = page.querySelector('.ex-year');
    const past = page.querySelector('#ex-past');
    const pastClasses = JSON.parse(past.dataset.classes);
    function selectMonth() {
        const selectedYear = scoreMonth.value.slice(0, 4);
        const rooms = pastClasses[selectedYear] && new Set(pastClasses[selectedYear]);
        past.hidden = !rooms;
        past.querySelector('strong').textContent = selectedYear;
        for (const card of cards) {
            card.toggleAttribute('data-outside-year', Boolean(rooms && !rooms.has(Number(card.dataset.room))));
            const url = new URL(card.href);
            url.searchParams.set('month', scoreMonth.value);
            card.href = url.href;
        }
        if (dialog) {
            const sampleMonth = dialog.querySelector('select[name=month]');
            for (const option of sampleMonth.options) {
                option.value = selectedYear + option.value.slice(4);
                option.textContent = option.textContent.trim().replace(/\d{4}$/, selectedYear);
            }
            sampleMonth.value = scoreMonth.value;
        }
        filter();
    }
    scoreMonth.addEventListener('change', () => {
        selectMonth();
        const url = new URL(location.href);
        url.searchParams.set('year', scoreMonth.value.slice(0, 4));
        url.searchParams.set('month', scoreMonth.value);
        history.replaceState(history.state, '', url);
    });
    window.addEventListener('pageshow', selectMonth);
    const dialog = page.querySelector('#ex-samples');
    if (dialog) {
        const form = dialog.querySelector('form');
        const {program, month, sample} = form.elements;
        const status = form.querySelector('[role=status]');
        const close = form.querySelector('[type=button]');
        const submit = form.querySelector('[type=submit]');
        const progress = dialog.querySelector('.sf-progress');
        const result = dialog.querySelector('.sf-result');
        const stopButton = progress.querySelector('button');
        const doneButton = result.querySelector('button');
        let timer, countFrame;
        function countTotals(classes, marks, done, filled) {
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
            const start = performance.now() + 400;
            function paint(now) {
                const t = Math.max(0, Math.min(1, (now - start) / 650));
                const fraction = 1 - (1 - t) ** 3;
                classes.textContent = Math.round(done * fraction);
                marks.textContent = Math.round(filled * fraction).toLocaleString();
                if (t < 1) countFrame = requestAnimationFrame(paint);
            }
            paint(start);
        }
        function stage(name) {
            clearTimeout(timer);
            cancelAnimationFrame(countFrame);
            dialog.dataset.stage = name;
            form.hidden = name !== 'setup';
            progress.hidden = name !== 'progress';
            result.hidden = name !== 'result';
            const heading = dialog.querySelector(':is(form,section):not([hidden]) h2');
            dialog.setAttribute('aria-labelledby', heading.id);
            if (dialog.open) heading.focus();
        }
        function drawPercent(percent) {
            progress.style.setProperty('--percent', percent + '%');
            progress.querySelector('progress').value = percent;
            progress.querySelector('b').textContent = Math.floor(percent) + '%';
        }
        function report(done, total, filled) {
            progress.querySelector('p').textContent = done === total ? 'Saved all ' + total + ' classes'
                : stop ? 'Stopping after this class…' : 'Saving class ' + (done + 1) + ' of ' + total;
            progress.querySelector('span').textContent = filled.toLocaleString() + ' marks added (50% – 100%)';
        }
        const targets = () => cards.filter(card => !card.hasAttribute('data-outside-year')
            && (program.value === '*' || card.dataset.program === program.value));
        let running = false;
        let stop = false;
        function preview() {
            sample.checked = false;
            const count = targets().length;
            status.textContent = count + ' classes · All grades and sessions, including hidden classes';
            submit.disabled = !count;
        }
        page.querySelector('#ex-fill').onclick = () => {
            stage('setup');
            program.value = page.querySelector('[data-filter="program"]')?.value || '*';
            preview();
            dialog.showModal();
        };
        program.onchange = month.onchange = preview;
        close.onclick = doneButton.onclick = () => dialog.close();
        dialog.onclose = () => {
            clearTimeout(timer);
            cancelAnimationFrame(countFrame);
        };
        stopButton.onclick = () => {
            stop = true;
            stopButton.querySelector('i').className = 'bi bi-check-square-fill';
            stopButton.disabled = true;
            progress.querySelector('p').textContent = 'Stopping after this class…';
        };
        dialog.oncancel = event => {
            if (running) { event.preventDefault(); stopButton.click(); }
        };
        form.onsubmit = async event => {
            event.preventDefault();
            if (running) return;
            const body = new FormData(form);
            const queue = targets();
            if (!queue.length) return;
            running = true;
            stop = false;
            stopButton.disabled = false;
            stopButton.querySelector('i').className = 'bi bi-square';
            stage('progress');
            program.disabled = month.disabled = sample.disabled = submit.disabled = true;
            let filled = 0, done = 0;
            let percent = 0, frame = 0, start = 0, from = 0, target = 0;
            const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
            let finish;
            const animationDone = new Promise(resolve => { finish = resolve; });
            drawPercent(0);
            // Keep requests independent of painting. Never advance beyond confirmed saves.
            function tick(now) {
                frame = 0;
                const duration = 180 + (target - from) * 6;
                const t = reduced.matches ? 1 : Math.min(1, Math.max(0, (now - start) / duration));
                percent = t === 1 ? target : from + (target - from) * (1 - (1 - t) ** 2);
                drawPercent(percent);
                if (t < 1) frame = requestAnimationFrame(tick);
                else if (target === 100) setTimeout(finish, 200);
            }
            try {
                report(done, queue.length, filled);
                for (const card of queue) {
                    if (stop) break;
                    const response = await fetch(card.dataset.fillUrl, {method:'POST', body, headers:{Accept:'application/json'}});
                    if (!response.ok) throw new Error();
                    filled += (await response.json()).filled;
                    done++;
                    report(done, queue.length, filled);
                    from = percent;
                    target = done * 100 / queue.length;
                    start = performance.now();
                    if (!frame) tick(start);
                }
                if (done === queue.length) {
                    stopButton.disabled = true;
                    await animationDone;
                    const [classes, marks, period] = result.querySelectorAll('b');
                    classes.textContent = done;
                    marks.textContent = filled.toLocaleString();
                    period.textContent = month.selectedOptions[0].text;
                    result.querySelector('span').textContent = program.selectedOptions[0].text;
                    result.querySelector('p').textContent = filled ? 'Sample marks have been added successfully.' : 'All scores were already filled. No marks changed.';
                    stage('result');
                    countTotals(classes, marks, done, filled);
                    timer = setTimeout(() => dialog.close(), 2400);
                } else {
                    stage('setup');
                    status.textContent = 'Stopped. ' + filled + ' marks added across ' + done + ' classes.';
                }
            } catch {
                stage('setup');
                status.textContent = 'Stopped after ' + done + ' confirmed classes. Retry to fill remaining blanks. Saved marks will be kept.';
            } finally {
                cancelAnimationFrame(frame);
                running = false;
                sample.checked = false;
                program.disabled = month.disabled = sample.disabled = submit.disabled = false;
            }
        };
    }

    function filter() {
        const words = search.value.toLowerCase().trim().split(/\s+/);
        let count = 0;
        for (const card of cards) {
            const text = card.dataset.name.toLowerCase();
            const names = subjects.get(card);
            const remaining = words.filter(word => !text.includes(word));
            const matches = names.filter(name => (!subject.value || name === subject.value)
                && remaining.every(word => name.toLowerCase().includes(word)));
            card.hidden = card.hasAttribute('data-outside-year')
                || filters.some(field => field.value && card.dataset[field.dataset.filter] !== field.value)
                || Boolean((subject.value || remaining.length) && !matches.length);
            const label = card.querySelector('.ex-subject');
            label.hidden = !subject.value && !remaining.length;
            label.querySelector('strong').textContent = label.hidden ? '' : matches.join(', ');
            if (!card.hidden) count++;
        }
        empty.hidden = count > 0;
        page.querySelector('#ex-count').textContent = count;
    }
    function reset() {
        filters.forEach(field => field.selectedIndex = Math.max(0, [...field.options].findIndex(option => option.defaultSelected)));
        search.value = '';
        subject.value = '';
        filter();
    }
    function mode(name) {
        page.dataset.mode = name;
        tabs.forEach(button => button.setAttribute('aria-pressed', button.dataset.modeButton === name));
        const adminSetup = setup && name === 'settings';
        if (setup) setup.hidden = !adminSetup;
        page.querySelector('#ex-browse').hidden = Boolean(adminSetup);
        for (const card of cards) {
            const detail = name === 'settings' || name === 'summary';
            card.hash = detail ? name : '';
            card.querySelector('.ex-open span').textContent = name === 'settings' ? 'Subject settings'
                : name === 'summary' ? 'View summary'
                : card.classList.contains('ex-home') ? 'Scores & attendance' : 'Open scores';
        }
        if (name === 'list') reset();
    }
    tabs.forEach(button => button.addEventListener('click', () => mode(button.dataset.modeButton)));
    filters.forEach(field => field.addEventListener('change', filter));
    search.addEventListener('input', filter);
    subject.addEventListener('change', filter);
    empty.querySelector('button')?.addEventListener('click', reset);
    const nav = document.querySelector('[data-school-nav-scroll]');
    const active = nav?.querySelector('a.active');
    if (active && page.dataset.admin === '0') {
        const first = active.previousElementSibling || active;
        nav.scrollTop += first.getBoundingClientRect().top - nav.getBoundingClientRect().top;
    }
    selectMonth();
})();
