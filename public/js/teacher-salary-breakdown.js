(() => {
    const dialog = document.getElementById('teacher-salary-breakdown');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    document.addEventListener('click', (event) => {
        const link = event.target.closest('[data-salary-breakdown]');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

        event.preventDefault();
        const values = { ...link.dataset, formula: `${link.dataset.monthHours} × ${link.dataset.rate}` };
        dialog.querySelectorAll('[data-breakdown]').forEach((field) => {
            field.textContent = values[field.dataset.breakdown];
        });
        dialog.showModal();
    });
})();
