const roomTeacherDialog = document.querySelector('#room-teacher-switch');
const roomTeacherSubject = roomTeacherDialog.querySelector('select');
const roomTeacherStatus = roomTeacherDialog.querySelector('[role="status"]');
const roomTeacherCandidates = roomTeacherDialog.querySelector('ul');
let roomTeacherOptions = [];
let roomTeacherPreview;

async function roomTeacherRequest(url, options = {}) {
    const response = await fetch(url, {
        ...options,
        headers: { Accept: 'application/json', ...options.headers },
    });
    const data = await response.json();
    if (!response.ok) throw new Error(data.message || 'Could not load the teacher assignment.');
    return data;
}

async function loadRoomTeacherCandidates() {
    roomTeacherPreview?.abort();
    const preview = new AbortController();
    roomTeacherPreview = preview;
    const option = roomTeacherOptions[roomTeacherSubject.value];
    const scope = { academic_year: option.academic_year, class_days: option.class_days };
    roomTeacherCandidates.replaceChildren();
    roomTeacherStatus.textContent = 'Checking teacher availability…';

    try {
        const data = await roomTeacherRequest(option.preview + '?' + new URLSearchParams(scope), { signal: preview.signal });
        if (preview.signal.aborted) return;
        roomTeacherStatus.textContent = data.candidates.length ? '' : 'No active teachers are qualified for this subject.';

        for (const candidate of data.candidates) {
            const row = document.createElement('li');
            row.className = 'list-group-item';
            row.textContent = candidate.name + ' — ' + candidate.status;
            if (candidate.matches) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-sm btn-primary ms-2';
                button.textContent = 'Replace';
                button.addEventListener('click', async () => {
                    roomTeacherDialog.querySelectorAll('button, select').forEach(control => { control.disabled = true; });
                    roomTeacherStatus.textContent = 'Replacing teacher…';
                    try {
                        await roomTeacherRequest(option.replace, {
                            method: 'PUT',
                            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': roomTeacherDialog.dataset.csrf },
                            body: JSON.stringify({ ...scope, teacher: candidate.id, version: data.version }),
                        });
                        location.reload();
                    } catch (error) {
                        roomTeacherStatus.textContent = error.message;
                        roomTeacherDialog.querySelectorAll('button, select').forEach(control => { control.disabled = false; });
                    }
                });
                row.append(button);
            }
            roomTeacherCandidates.append(row);
        }
    } catch (error) {
        if (!preview.signal.aborted) roomTeacherStatus.textContent = error.message;
    }
}

function openRoomTeacherSwitch(trigger) {
    roomTeacherOptions = JSON.parse(trigger.closest('[data-room-teacher-switch]').dataset.roomTeacherSwitch);
    roomTeacherSubject.replaceChildren(...roomTeacherOptions.map((option, index) => new Option(option.label, index)));
    if (!roomTeacherDialog.open) roomTeacherDialog.showModal();
    loadRoomTeacherCandidates();
}

document.querySelectorAll('[data-room-teacher-switch] > summary').forEach(summary => {
    summary.addEventListener('dblclick', event => {
        event.preventDefault();
        openRoomTeacherSwitch(summary);
    });
});
document.querySelectorAll('[data-open-teacher-switch]').forEach(button => {
    button.addEventListener('click', () => openRoomTeacherSwitch(button));
});
roomTeacherSubject.addEventListener('change', loadRoomTeacherCandidates);
roomTeacherDialog.addEventListener('close', () => roomTeacherPreview?.abort());
