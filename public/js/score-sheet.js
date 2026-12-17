(function startScoreSheet(activeTab) {
    const book = document.querySelector('#scorebook');
    if (!book) return;
    const find = selector => book.querySelector(selector);
    const all = selector => [...book.querySelectorAll(selector)];
    const form = find('#sb-form');
    const holdStatus = find('#sb-hold-status');
    let holdRevision = 0;
    for (const box of all('[data-hold]')) {
        box.onchange = async () => {
            const hold = box.checked;
            box.disabled = true;
            holdRevision++;
            holdStatus.textContent = 'Saving promotion decision…';
            try {
                const response = await fetch(holdStatus.dataset.url, {
                    method: 'POST',
                    headers: {'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':form.elements._token.value},
                    body: JSON.stringify({student:box.dataset.hold, year:holdStatus.dataset.year, hold})
                });
                if (!response.ok || (await response.json()).held !== hold) throw new Error();
                box.defaultChecked = box.checked = hold;
                holdStatus.textContent = box.closest('tr').dataset.name + (hold ? ' will stay in this grade.' : ' is no longer on hold.');
            } catch {
                box.checked = box.defaultChecked;
                holdStatus.textContent = 'Could not confirm this decision. Refresh the page to check before auto pass.';
            } finally {
                holdRevision++;
                box.disabled = false;
            }
        };
    }
    const message = text => find('#sb-status').textContent = text;
    const headers = all('th[data-col][data-max]');
    const rows = all('tr[data-number]').map(tr => ({
        tr,
        cells: [...tr.querySelectorAll('td[data-col]')].map(td => ({td, input:td.querySelector('input')}))
    }));
    const monthly = headers.flatMap((th,i) => th.dataset.required === '1' ? [i] : []);
    const required = Number(book.dataset.required);
    const maximum = Number(book.dataset.maximum);
    const grades = Object.entries(JSON.parse(form.dataset.grades));
    // Amounts are in hundredths of a mark, so dividing by the maximum gives percent.
    const percentage = (points, max) => (Math.round(points * 100 / max) / 100).toFixed(2);
    const mark = ({td,input}) => input && input.value !== '' && input.validity.valid ? input.value : td.dataset.mark;
    const edited = new Set();
    let frame = 0;
    function update(partial = false) {
        if (frame) cancelAnimationFrame(frame);
        frame = 0;
        let done = 0, points = 0;
        const standings = [];
        const totals = headers.map(() => ({sum:0,count:0}));
        for (const row of rows) {
            const {tr,cells} = row;
            if (partial && !edited.has(tr) && row.summary) {
                const {sum, count, complete, rankCell, scores} = row.summary;
                if (complete) { done++; points += sum; }
                if (count) standings.push({sum, rankCell});
                for (const [i, value] of scores) {
                    totals[i].sum += value;
                    totals[i].count++;
                }
                continue;
            }
            const scores = [];
            let sum = 0, count = 0;
            for (const i of monthly) {
                if (cells[i].input && !cells[i].input.validity.valid) continue;
                const value = mark(cells[i]);
                if (value === '') continue;
                const hundredths = Math.round(Number(value) * 100);
                scores.push([i, hundredths]);
                sum += hundredths;
                count++;
                totals[i].sum += hundredths;
                totals[i].count++;
            }
            const complete = maximum > 0 && count === required;
            if (complete) {
                done++;
                points += sum;
            }
            const total = maximum && Number(book.dataset.totalMaximum) === 100 ? Number(percentage(sum, maximum)) : sum / 100;
            tr.querySelector('.sb-total').textContent = count ? total : '–';
            const mean = tr.querySelector('.sb-mean');
            mean.textContent = complete ? percentage(sum, maximum) : 'Pending';
            mean.toggleAttribute('data-pending', !complete);
            tr.querySelector('.sb-grade').textContent = complete
                ? grades.find(([,minimum]) => Number(mean.textContent) >= minimum)[0] : '–';
            const rankCell = tr.querySelector('.sb-rank');
            row.summary = {sum, count, complete, rankCell, scores};
            if (count) standings.push({sum, rankCell});
            else {
                rankCell.textContent = '–';
                rankCell.classList.remove('text-danger');
            }
        }
        edited.clear();
        let rank = 0;
        standings.sort((a,b) => b.sum - a.sum).forEach(({sum,rankCell}, i) => {
            if (!i || sum !== standings[i-1].sum) rank = i + 1;
            if (rankCell.textContent !== String(rank)) rankCell.textContent = rank;
            rankCell.classList.toggle('text-danger', rank <= 3);
        });
        find('#sb-provisional').hidden = done === rows.length;
        for (const i of monthly) {
            const {sum,count} = totals[i];
            find('[data-average="'+headers[i].dataset.col+'"]').textContent = count ? (sum/100/count).toFixed(2)+' / '+headers[i].dataset.max : '–';
        }
        const average = done ? percentage(points, maximum * done)+'%' : '0%';
        find('#sb-average').textContent = done ? average : '–';
        find('#sb-average').style.setProperty('--progress',average);
        find('#sb-done').textContent = done;
    }
    const scroll = form.querySelector('.sb-scroll');
    function fit() {
        if (!scroll.clientWidth) return;
        const visible = headers.filter(th => !th.hidden);
        const compact = scroll.clientWidth < 730;
        scroll.classList.toggle('compact', compact);
        // Keep desktop rows intact. Only the table scrolls when extra exams need more space.
        const minimum = compact ? 0 : Math.max(900, Math.ceil(visible.length * 55 / .64));
        scroll.style.setProperty('--sb-min-width', minimum + 'px');
        const width = Math.max(scroll.clientWidth, minimum) * .64 / Math.max(1, visible.length);
        scroll.classList.toggle('dense', !compact && width < 100);
        scroll.style.setProperty('--sb-heading', (width - 4) / 6.6 + 'px');
        // Give long single words more space without shrinking every heading.
        const weights = visible.map(th => {
            const words = th.querySelector('.sb-subject').textContent.trim().split(/\s+/);
            return Math.min(1.35, Math.max(1, ...words.map(word => word.length / 9)));
        });
        const totalWeight = weights.reduce((sum, weight) => sum + weight, 0);
        visible.forEach((th, i) => {
            const first = form.querySelector('thead th[data-col="'+th.dataset.col+'"]');
            first.style.width = (64 * weights[i] / totalWeight) + '%';
        });
    }
    const observer = new ResizeObserver(fit);
    observer.observe(scroll);
    document.fonts.ready.then(fit);
    function view(name) {
        form.hidden = name !== 'scores';
        find('#sb-summary').hidden = name !== 'summary';
        find('#sb-settings').hidden = name !== 'settings';
        all('[data-view]').forEach(button => {
            button.classList.toggle('sb-primary',button.dataset.view === name);
            button.setAttribute('aria-pressed',button.dataset.view === name);
        });
        fit();
    }
    all('[data-view]').forEach(button => button.onclick = () => view(button.dataset.view));
    all('[data-column]').forEach(box => box.onchange = () => {
        all('[data-col="'+box.dataset.column+'"]').forEach(cell => cell.hidden = !box.checked);
        fit();
    });
    function reveal() {
        all('[data-column]').forEach(box => { box.checked = true; box.onchange(); });
        view('scores');
        update();
    }
    const quickEntry = book.hasAttribute('data-quick-entry');
    const inputs = all('td[data-col] input');
    function advance(input) {
        for (let i = inputs.indexOf(input) + 1; i < inputs.length; i++) {
            const next = inputs[i];
            if (next.disabled || next.readOnly || next.closest('[hidden]')) continue;
            next.focus();
            next.select();
            break;
        }
    }
    form.addEventListener('keydown', event => {
        if (!quickEntry || event.key !== 'Enter' || event.isComposing || !inputs.includes(event.target)) return;
        event.preventDefault();
        if (!event.repeat && event.target.validity.valid) advance(event.target);
    });
    form.oninput = event => {
        const input = event.target;
        if (input.hasAttribute('data-hold')) return;
        if (quickEntry && input.matches('td[data-col] input') && !event.isComposing &&
            event.inputType === 'insertText' && input.validity.valid && input.value === input.max) {
            advance(input);
        }
        edited.add(input.closest('tr'));
        if (!frame) frame = requestAnimationFrame(() => update(true));
        const invalid = form.querySelector('td input:invalid');
        message(invalid ? invalid.getAttribute('aria-label')+' — enter 0 to '+invalid.max+' with up to two decimal places.' : '');
    };
    form.onreset = () => setTimeout(() => {
        all('td[data-col] input').forEach(input => input.value = input.closest('td').dataset.mark);
        message('');
        update();
    });
    form.addEventListener('invalid',reveal,true);

    const dialog = find('#sb-dialog');
    const detail = find('#sb-homework-detail');
    let report = JSON.parse(detail.dataset.report);
    function showHomework(tr) {
        const id = tr.dataset.student;
        const student = report.students[id];
        const score = report.marks[id];
        detail.dataset.student = id;
        detail.querySelector('h2').textContent = tr.dataset.name + ' · Homework';
        detail.querySelector('[data-progress]').textContent = report.assignments.length
            ? (score == null ? 'No grade yet' : score.toFixed(2) + ' / 10') + ' · ' + student.completed + '/' + report.assignments.length + ' submitted'
            : 'No homework due this month.';
        const list = detail.querySelector('[data-items]');
        list.replaceChildren();
        report.assignments.forEach((work, index) => {
            const item = student.items[index];
            const row = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = work.subject + ' · ' + work.title;
            const due = document.createElement('small');
            due.textContent = 'Due ' + work.due + (work.team ? ' · Team' : '') + (work.archived ? ' · Archived' : '');
            const status = document.createElement('b');
            status.textContent = typeof item === 'number' ? 'Graded · ' + item + '/10'
                : item === 'Missing' ? 'Missing · 0/10' : item;
            if (item === 'Missing') status.className = 'text-danger';
            row.append(title, due, status);
            list.append(row);
        });
    }
    function updateHomework() {
        for (const {tr} of rows) {
            const button = tr.querySelector('.sb-homework');
            const id = tr.dataset.student;
            const count = report.students[id]?.completed ?? 0;
            const total = report.assignments.length;
            button.querySelector('small').textContent = count + '/' + total;
            button.dataset.progress = !total ? '' : count === total ? 'complete' : count ? 'partial' : 'none';
            button.setAttribute('aria-label', tr.dataset.name + ' homework details, ' + (report.marks[id] ?? 'ungraded') + ', ' + count + ' of ' + total + ' submitted');
            button.onclick = () => {
                showHomework(tr);
                detail.showModal();
            };
            if (detail.open && detail.dataset.student === id) showHomework(tr);
        }
    }
    updateHomework();
    const select = dialog.querySelector('select');
    const score = dialog.querySelector('input');
    select.onchange = () => score.max = headers.find(th => th.dataset.col === select.value).dataset.max;
    if (find('#sb-bulk')) find('#sb-bulk').onclick = () => {
        select.onchange();
        score.value = '';
        dialog.returnValue = '';
        dialog.showModal();
    };
    dialog.onclose = () => {
        if (dialog.returnValue !== 'fill') return;
        let count = 0;
        const index = headers.findIndex(th => th.dataset.col === select.value);
        for (const {cells} of rows) {
            if (cells[index].input && mark(cells[index]) === '') {
                cells[index].input.value = score.value;
                count++;
            }
        }
        reveal();
        message(count+' blank scores filled. Review before saving.');
    };

    // Use the exported roster as a template. Only editable cells are accepted on import.
    const safe = value => /^\s*[=+\-@]/.test(value) ? "'"+value : value;
    const labels = ['Student number','Student',...headers.map(th => safe(th.dataset.label+' ['+th.dataset.col+']'))];
    const quote = value => '"'+value.replaceAll('"','""')+'"';
    find('#sb-export').onclick = () => {
        const records = rows.map(({tr,cells}) => [safe(tr.dataset.number),safe(tr.dataset.name),...cells.map(mark)]);
        const csv = [labels,...records].map(record => record.map(quote).join(',')).join('\r\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['\ufeff',csv],{type:'text/csv;charset=utf-8'}));
        a.download = 'scores-'+book.dataset.room+'-'+book.dataset.month+'.csv';
        a.click();
        setTimeout(()=>URL.revokeObjectURL(a.href),1000);
    };
    function parse(line) {
        const fields = [], field = /(?:"((?:[^"]|"")*)"|([^,"]*))(,|$)/y;
        while (true) {
            const match = field.exec(line);
            if (!match) throw Error('Invalid CSV format.');
            fields.push((match[1] ?? match[2]).replaceAll('""','"'));
            if (!match[3]) return fields;
        }
    }
    const file = find('#sb-file');
    if (file) {
        find('#sb-import').onclick = () => file.click();
        file.onchange = async () => {
            if (!file.files.length) return;
            try {
                const lines = (await file.files[0].text()).split(/\r?\n/).filter(Boolean);
                if (!lines.length || JSON.stringify(parse(lines.shift())) !== JSON.stringify(labels))
                    throw Error('Use the CSV exported from this class with its original headers.');
                const roster = new Map(rows.map(row => [safe(row.tr.dataset.number),row.cells]));
                const changes = [];
                for (const line of lines) {
                    const fields = parse(line);
                    const cells = roster.get(fields[0]);
                    if (!cells || fields.length !== labels.length) throw Error('Check student numbers, duplicate rows and column count.');
                    roster.delete(fields[0]);
                    cells.forEach(({input},i) => {
                        const value = fields[i+2].trim();
                        if (!input || !value) return;
                        if (!/^\d+(?:\.\d{1,2})?$/.test(value) || Number(value)>Number(input.max))
                            throw Error('Invalid score for '+fields[0]+' in '+labels[i+2]);
                        changes.push([input,value]);
                    });
                }
                changes.forEach(([input,value])=>input.value=value);
                reveal();
                message(changes.length+' editable scores imported for '+book.dataset.month+'. Review before saving.');
            } catch (error) {
                message(error.message);
            } finally { file.value = ''; }
        };
    }
    const syncStatus = find('#sb-sync');
    const historyPanel = find('#sb-history');
    let changedLayout = false;
    form.addEventListener('submit', event => {
        if (changedLayout) event.preventDefault();
    });
    const endpoint = new URL(location.pathname, location.origin);
    endpoint.searchParams.set('class', book.dataset.room);
    endpoint.searchParams.set('month', book.dataset.month);
    endpoint.searchParams.set('follow_month', historyPanel.dataset.follow);
    endpoint.searchParams.set('version', form.elements.namedItem('version').value);
    let syncing = false;
    const sameScore = (a,b) => a === b || (a !== '' && b !== '' && Number(a) === Number(b));

    function mergeScores({rows: snapshot, columns, homeworkReport}) {
        if (Object.keys(snapshot).length !== rows.length || rows.some(({tr}) => !snapshot[tr.dataset.student])
            || columns.length !== headers.length || headers.some(th => !columns.includes(th.dataset.col))) {
            syncStatus.textContent = 'The roster or subjects changed. Save your edits and reopen this class.';
            return;
        }
        if (homeworkReport && JSON.stringify(report) !== JSON.stringify(homeworkReport)) {
            report = homeworkReport;
            updateHomework();
        }
        let conflict = false;
        for (const {tr,cells} of rows) {
            const id = tr.dataset.student;
            const scores = snapshot[id];
            for (const {td,input} of cells) {
                const key = td.dataset.col;
                const value = String(scores[key] ?? '');
                if (input && (input === document.activeElement || !input.validity.valid || !sameScore(input.value, td.dataset.mark))) {
                    if (!sameScore(value, td.dataset.mark) && !sameScore(value, input.value)) conflict = true;
                    continue;
                }
                if (sameScore(value, td.dataset.mark)) continue;
                td.dataset.mark = value;
                if (input) input.value = input.defaultValue = value;
                else td.querySelector('.sb-locked').textContent = value === '' ? '–'
                    : td.dataset.col === 'homework' ? Number(value).toFixed(2) : value;
            }
        }
        update();
        syncStatus.textContent = conflict ? 'A score you are editing changed elsewhere. Review before saving.' : '';
    }

    async function syncScores() {
        const revision = holdRevision;
        if (syncing || document.hidden || !navigator.onLine) return;
        syncing = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 12000);
        try {
            endpoint.searchParams.set('history', historyPanel.open ? '1' : '0');
            const response = await fetch(endpoint, {
                headers: {Accept:'application/json'}, cache:'no-store', signal:controller.signal
            });
            if (response.status === 403) {
                syncStatus.textContent = 'You no longer have access to this class. Return to Examinations.';
                return;
            }
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (revision !== holdRevision || find('[data-hold]:disabled:not([data-processed])')) return;
            if (!data.sheet) {
                for (const box of all('[data-hold]')) {
                    const value = data.holds?.[box.dataset.hold];
                    box.disabled = typeof value !== 'boolean';
                    box.toggleAttribute('data-processed', box.disabled);
                    box.defaultChecked = box.checked = value === true;
                }
                changedLayout = false;
                if (data.history && historyPanel.open) {
                    const panel = historyPanel.querySelector('.sb-archive');
                    const template = document.createElement('template');
                    template.innerHTML = data.history;
                    const archive = template.content.querySelector('.sb-archive');
                    if (!panel.isEqualNode(archive)) panel.replaceWith(archive);
                }
                return mergeScores(data);
            }
            const dirty = rows.some(({cells}) => cells.some(({td,input}) =>
                input && (!input.validity.valid || !sameScore(input.value, td.dataset.mark))));
            if (dirty || dialog.open || detail.open || file?.files.length) {
                if (data.rollover) {
                    syncStatus.textContent = 'A new month has started. Save or cancel your previous month’s edits first.';
                    return;
                }
                changedLayout = true;
                syncStatus.textContent = 'Subject assignments changed. Copy unsaved marks and click Cancel to load the new sheet.';
                return;
            }
            const template = document.createElement('template');
            template.innerHTML = data.sheet;
            const next = template.content.querySelector('#scorebook');
            if (!next) throw new Error();
            next.querySelector('#sb-history').open = historyPanel.open;
            if (data.rollover) {
                const url = new URL(location.href);
                url.searchParams.delete('month');
                window.history.replaceState(window.history.state, '', url);
            }
            const top = scroll.scrollTop;
            const left = scroll.scrollLeft;
            const tab = find('[data-view][aria-pressed="true"]')?.dataset.view;
            clearInterval(timer);
            listeners.abort();
            observer.disconnect();
            book.replaceWith(next);
            startScoreSheet(tab);
            next.querySelector('#sb-form .sb-scroll').scrollTo(left, top);
        } catch {
            syncStatus.textContent = 'Live scores unavailable. Retrying automatically.';
        } finally {
            clearTimeout(timeout);
            syncing = false;
        }
    }
    const listeners = new AbortController();
    const options = {signal:listeners.signal};
    historyPanel.addEventListener('toggle', () => { if (historyPanel.open) syncScores(); }, options);
    document.addEventListener('visibilitychange', syncScores, options);
    window.addEventListener('online', syncScores, options);
    window.addEventListener('focus', syncScores, options);
    const timer = setInterval(syncScores, 4000);

    const initial = activeTab || location.hash.slice(1);
    view(['settings','summary'].includes(initial) ? initial : 'scores');
    update();
})();
