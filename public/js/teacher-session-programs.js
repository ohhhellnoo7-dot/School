(() => {
    const sessions = document.querySelector('[data-teacher-session-programs]');
    if (!sessions) return;

    const role = sessions.form.elements.namedItem('role');
    const update = () => {
        sessions.hidden = sessions.disabled = role.value !== 'teacher';
    };
    role.addEventListener('change', update);
    sessions.addEventListener('change', event => {
        const tile = event.target.closest('.account-session');
        if (!tile) return;
        const label = tile.querySelector('[data-session-program-label]');
        const programs = Array.from(tile.querySelectorAll('select'), select =>
            JSON.parse(select.selectedOptions[0]?.dataset.programLabels || '[]')).flat();
        label.textContent = [...new Set(programs)].join(', ');
        label.hidden = programs.length === 0;
    });
    update();
})();
