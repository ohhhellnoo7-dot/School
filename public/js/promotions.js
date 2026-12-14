(() => {
    document.querySelectorAll('#promotion img[data-fallback]').forEach(image => {
        function fallback() {
            image.removeEventListener('error', fallback);
            if (image.src !== image.dataset.fallback) image.src = image.dataset.fallback;
        }
        image.addEventListener('error', fallback);
        if (image.complete && !image.naturalWidth) fallback();
    });
    const all = document.querySelector('#pr-all');
    const pass = document.querySelector('#pr-pass');
    if (!all || !pass) return;
    const boxes = [...all.form.querySelectorAll('tbody input[type=checkbox]:enabled')];
    const summary = document.querySelector('#pr-selection');
    const original = [summary.textContent, pass.textContent];
    function refresh() {
        const count = boxes.filter(box => box.checked).length;
        all.indeterminate = count > 0 && count < boxes.length;
        all.checked = count === boxes.length;
        summary.textContent = count ? count + ' selected' : original[0];
        pass.textContent = count ? 'Pass selected (' + count + ')' : original[1];
        pass.value = count ? 'selected' : 'all';
        if (all.form.elements.confirm) all.form.elements.confirm.checked = false;
    }
    all.onchange = () => {
        boxes.forEach(box => box.checked = all.checked);
        refresh();
    };
    boxes.forEach(box => box.onchange = refresh);
    window.addEventListener('pageshow', refresh);
    refresh();
})();
