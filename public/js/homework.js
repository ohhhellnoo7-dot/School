(() => {
    const dialog = document.createElement('dialog');
    dialog.className = 'hw-detail';
    dialog.setAttribute('aria-labelledby', 'hw-heading');
    dialog.innerHTML = '<header><div><h2 id="hw-heading"></h2><p></p></div><form method="dialog"><button class="btn btn-outline-secondary" aria-label="Close">×</button></form></header><p class="hw-counts"></p><div class="hw-subjects" tabindex="0" aria-label="Subjects"></div><small>Each eligible subject has equal weight. Missing work counts as zero after the deadline. Pending and upcoming work are excluded.</small>';
    document.body.append(dialog);
    let active;
    const node = (tag, text) => {
        const element = document.createElement(tag);
        element.textContent = text;
        return element;
    };
    function correction(item) {
        const form = document.createElement('form');
        form.className = 'd-flex gap-2 flex-wrap';
        form.innerHTML = '<input type="number" min="0" max="10" step=".01" required class="form-control form-control-sm w-50"><button class="btn btn-outline-primary btn-sm"></button><small role="status"></small>';
        const [input, save, message] = form.children;
        input.value = item.score ?? '';
        input.setAttribute('aria-label', item.title + ' score out of 10');
        save.textContent = item.team ? 'Save team score' : 'Save score';
        form.onsubmit = async event => {
            event.preventDefault();
            if (item.team && !window.confirm('Apply this score to all current team members?')) return;
            save.disabled = true;
            try {
                const response = await fetch(item.correction, {
                    method:'PATCH',
                    headers:{Accept:'application/json', 'Content-Type':'application/json',
                        'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
                    body:JSON.stringify({score:input.value, revision:item.revision})
                });
                if (!response.ok || response.redirected) throw new Error();
                item.revision = (await response.json()).revision;
                message.textContent = 'Saved. Updating scores…';
            } catch {
                message.textContent = 'Could not save. Check the latest submission and try again.';
            } finally {
                save.disabled = false;
            }
        };
        return form;
    }
    function render(button) {
        const {name, month, revision, hw} = button.dataset;
        const data = JSON.parse(hw);
        dialog.querySelector('h2').textContent = name + ' · ' + button.querySelector('strong').textContent;
        dialog.querySelector('header p').textContent = 'Homework · ' + month + (Number(revision) ? ' · Finalized' : '');
        dialog.querySelector('.hw-counts').textContent = data.eligible + ' eligible subjects · ' + data.graded +
            ' graded · ' + data.missing + ' missing · ' + data.pending + ' pending grades';
        const list = dialog.querySelector('.hw-subjects');
        const offset = list.scrollLeft;
        list.replaceChildren();
        for (const subject of Object.values(data.subjects)) {
            const card = document.createElement('section');
            card.append(node('h3', subject.name), node('strong', subject.average === null ? 'Not graded' : subject.average + '/10'));
            for (const item of subject.items) {
                const row = document.createElement('div');
                const label = {graded:'Graded', missing:'Missing', pending:'Pending grading', upcoming:'Not due yet'}[item.state];
                const status = node('b', label + (item.score === null ? '' : ' · ' + item.score + '/10'));
                if (item.state === 'missing') status.className = 'text-danger';
                row.append(node('span', item.title), node('small', (item.team ? 'Team · ' : '') + 'Due ' + item.due), status);
                if (item.correction) row.append(correction(item));
                card.append(row);
            }
            list.append(card);
        }
        if (!list.childElementCount) list.append(node('p', 'No homework recorded for this month.'));
        list.scrollLeft = offset;
    }
    document.addEventListener('click', event => {
        const button = event.target.closest('.hw-score');
        if (!button) return;
        active = button;
        render(button);
        dialog.showModal();
        dialog.querySelector('.hw-subjects').scrollLeft = 0;
    });
    dialog.onclose = () => { active = null; };
    window.updateHomeworkScore = (button, report, id) => {
        const data = report.students[id] ?? {eligible:0, graded:0, missing:0, pending:0, subjects:[]};
        const score = report.marks[id];
        const serialized = JSON.stringify(data);
        const display = score == null ? 'Not graded' : score.toFixed(2) + '/10';
        if (button.dataset.hw === serialized && button.dataset.revision === String(report.revision)
            && button.querySelector('strong').textContent === display) return;
        button.dataset.hw = serialized;
        button.dataset.revision = report.revision;
        button.title = data.graded + ' graded · ' + data.missing + ' missing · ' + data.pending + ' pending grades. View details for ' + button.dataset.name;
        button.querySelector('strong').textContent = display;
        const marks = Object.values(data.subjects).flatMap(subject => subject.items)
            .filter(item => item.state === 'graded').map(item => item.score);
        const line = button.querySelector('.hw-marks');
        line.hidden = !marks.length;
        line.replaceChildren('Marks', document.createElement('br'),
            marks.slice(0, 3).join(' · ') + (marks.length > 3 ? ' +' + (marks.length - 3) : ''));
        for (const key of ['missing', 'pending']) {
            const label = button.querySelector('.hw-' + key);
            label.hidden = !data[key];
            label.textContent = data[key] + ' ' + key;
        }
        if (button === active) render(button);
    };
})();
