(() => {
    const sessions = document.querySelector('[data-teacher-session-programs]');
    if (!sessions) return;

    const role = sessions.form.elements.namedItem('role');
    const update = () => {
        sessions.hidden = sessions.disabled = role.value !== 'teacher';
    };
    role.addEventListener('change', update);
    update();
})();
