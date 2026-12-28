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
    const trimScore = value => value == null || value === '' ? value : String(Number(value));
    const displayMark = td => td.dataset.col === 'homework' && Number(td.dataset.mark) === 0 ? '' : trimScore(td.dataset.mark);
    const mark = ({td,input}) => input && input.value !== '' && input.validity.valid ? input.value : td.dataset.mark;
    function applyStandings(results, summary) {
        for (const {tr} of rows) {
            const result = results[tr.dataset.student];
            tr.querySelector('.sb-total').textContent = trimScore(result.total) ?? '–';
            const mean = tr.querySelector('.sb-mean');
            mean.textContent = result.average == null ? 'Pending' : trimScore(result.average);
            mean.toggleAttribute('data-pending', result.average == null);
            tr.querySelector('.sb-grade').textContent = result.grade ?? '–';
            const rank = tr.querySelector('.sb-rank');
            rank.textContent = result.rank ?? '–';
            rank.classList.toggle('text-danger', result.rank != null && result.rank <= 3);
        }
        find('#sb-provisional').hidden = !summary.provisional;
        for (const element of all('[data-average]')) {
            element.textContent = summary.averages[element.dataset.average];
        }
        find('#sb-average').textContent = summary.average == null ? '–' : summary.average + '%';
        find('#sb-average').style.setProperty('--progress', (summary.average ?? 0) + '%');
        find('#sb-done').textContent = summary.completed;
    }
    let savedStandings, previewTimer, previewRequest;
    function update() {
        clearTimeout(previewTimer);
        previewRequest?.abort();
        const notice = find('#sb-unsaved');
        const changes = inputs.filter(input => input.value !== '' &&
            !sameScore(input.value, input.closest('td').dataset.mark));
        notice.hidden = !changes.length;
        if (!changes.length || changes.some(input => !input.validity.valid)) {
            if (savedStandings) applyStandings(savedStandings.results, savedStandings.summary);
            else if (!notice.hidden || notice.dataset.preview) syncScores();
            delete notice.dataset.preview;
            return;
        }
        notice.textContent = 'Updating preview…';
        previewTimer = setTimeout(async () => {
            const body = new FormData();
            for (const key of ['_token','month','version']) body.set(key, form.elements.namedItem(key).value);
            for (const input of changes) body.set(input.name, input.value);
            const controller = previewRequest = new AbortController();
            try {
                const response = await fetch(form.dataset.preview, {
                    method:'POST', body, headers:{Accept:'application/json'}, signal:controller.signal
                });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (controller.signal.aborted || !book.isConnected) return;
                applyStandings(data.results, {...data.summary, provisional:true});
                notice.dataset.preview = 'true';
                notice.textContent = 'Preview of unsaved scores. Save to apply these results.';
            } catch {
                if (controller.signal.aborted) return;
                if (savedStandings) applyStandings(savedStandings.results, savedStandings.summary);
                notice.textContent = 'Preview unavailable. Check your marks and save to update results.';
            }
        }, 300);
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
            if (th.dataset.col === 'homework' || th.dataset.col === 'attendance') return 1.3;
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
        update();
        const invalid = form.querySelector('td input:invalid');
        message(invalid ? invalid.getAttribute('aria-label')+' — enter 0 to '+invalid.max+' with up to two decimal places.' : '');
    };
    form.onreset = () => setTimeout(() => {
        all('td[data-col] input').forEach(input => input.value = displayMark(input.closest('td')));
        message('');
        update();
    });
    form.addEventListener('invalid',reveal,true);

    const dialog = find('dialog');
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
    let syncing;
    const sameScore = (a,b) => a === b || (a !== '' && b !== '' && Number(a) === Number(b));
    const period = find('.sb-period .ex-year');
    const periodStatus = find('.sb-period small');
    const originalLabel = period.querySelector('span').textContent;
    const unsaved = () => rows.some(({cells}) => cells.some(({td,input}) =>
        input && (!input.validity.valid || !sameScore(input.value, displayMark(td)))))
        || dialog.open || file?.files.length || find('[data-hold]:disabled:not([data-processed])');
    period.addEventListener('change', () => {
        const month = period.value;
        period.value = book.dataset.month;
        period.querySelector('span').textContent = originalLabel;
        periodStatus.textContent = '';
        if (month === book.dataset.month) return;
        if (unsaved()) {
            periodStatus.textContent = 'Save or cancel your edits before switching months.';
            return;
        }
        syncing?.abort();
        periodStatus.textContent = 'Loading scores…';
        loadScores(month);
    });

    function mergeScores({rows: snapshot, columns, homeworkReport, results, summary}) {
        if (Object.keys(snapshot).length !== rows.length || rows.some(({tr}) => !snapshot[tr.dataset.student])
            || columns.length !== headers.length || headers.some(th => !columns.includes(th.dataset.col))) {
            syncStatus.textContent = 'The roster or subjects changed. Save your edits and reopen this class.';
            return;
        }
        let conflict = false;
        for (const {tr,cells} of rows) {
            const id = tr.dataset.student;
            const scores = snapshot[id];
            for (const {td,input} of cells) {
                const key = td.dataset.col;
                const value = String(scores[key] ?? '');
                if (key === 'homework' && !input && homeworkReport) {
                    td.dataset.mark = value;
                    window.updateHomeworkScore(td.querySelector('.hw-score'), homeworkReport, id);
                    continue;
                }
                if (input && (input === document.activeElement || !input.validity.valid || !sameScore(input.value, displayMark(td)))) {
                    if (!sameScore(value, td.dataset.mark) && !sameScore(value, input.value)) conflict = true;
                    continue;
                }
                if (sameScore(value, td.dataset.mark)) continue;
                td.dataset.mark = value;
                if (input) input.value = input.defaultValue = displayMark(td);
                else td.querySelector('.sb-locked').textContent = value === '' ? '–' : trimScore(value);
            }
        }
        savedStandings = {results, summary};
        update();
        syncStatus.textContent = conflict ? 'A score you are editing changed elsewhere. Review before saving.' : '';
    }

    function syncScores() {
        if (!syncing && !document.hidden && navigator.onLine) loadScores();
    }
    async function loadScores(month) {
        const revision = holdRevision;
        const controller = syncing = new AbortController();
        const url = new URL(endpoint);
        if (month) {
            url.searchParams.set('month', month);
            url.searchParams.set('follow_month', '0');
            url.searchParams.set('full_sheet', '1');
        }
        const timeout = setTimeout(() => controller.abort(), 12000);
        try {
            url.searchParams.set('history', historyPanel.open ? '1' : '0');
            const response = await fetch(url, {
                headers: {Accept:'application/json'}, cache:'no-store', signal:controller.signal
            });
            if (response.status === 403) {
                if (month) periodStatus.textContent = 'This class is no longer available.';
                syncStatus.textContent = 'You no longer have access to this class. Return to Examinations.';
                return;
            }
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (controller !== syncing || !book.isConnected) return;
            if (month && (revision !== holdRevision || unsaved())) {
                periodStatus.textContent = 'Finish your edits and select the month again.';
                return;
            }
            if (month && !data.sheet) throw new Error();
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
            if (unsaved()) {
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
            if (!next || (month && next.dataset.month !== month)) throw new Error();
            next.querySelector('#sb-history').open = historyPanel.open;
            if (data.rollover || month) {
                const url = new URL(location.href);
                if (month) url.searchParams.set('month', month);
                else url.searchParams.delete('month');
                window.history.replaceState(window.history.state, '', url);
            }
            const top = scroll.scrollTop;
            const left = scroll.scrollLeft;
            const tab = find('[data-view][aria-pressed="true"]')?.dataset.view;
            clearInterval(timer);
            clearTimeout(previewTimer);
            previewRequest?.abort();
            listeners.abort();
            observer.disconnect();
            book.replaceWith(next);
            next.dispatchEvent(new Event('score-sheet-loaded', {bubbles:true}));
            startScoreSheet(tab);
            if (month) next.querySelector('.ex-year').focus({preventScroll:true});
            next.querySelector('#sb-form .sb-scroll').scrollTo(left, top);
        } catch {
            if (controller !== syncing) return;
            if (month) periodStatus.textContent = 'Could not load that month. Please try again.';
            else syncStatus.textContent = 'Live scores unavailable. Retrying automatically.';
        } finally {
            clearTimeout(timeout);
            if (controller === syncing) syncing = null;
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
