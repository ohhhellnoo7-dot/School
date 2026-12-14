<button type="button" class="btn icon-button flex-shrink-0" id="school-undo" title="{{ __('Undo last save') }}" aria-label="{{ __('Undo last save') }}">
    <i class="bi bi-arrow-counterclockwise fs-5" aria-hidden="true"></i>
</button>
<script>
(() => {
    const button = document.getElementById('school-undo');
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const headers = {'Accept':'application/json'};
            const latest = await fetch(@json(route('undo.latest')), {headers, cache:'no-store'});
            if (!latest.ok) throw new Error();
            const {step} = await latest.json();
            if (!step) return alert('No saved changes available to undo.');
            if (!confirm('Undo your last saved change?\n\n' + step.label + ' (' + step.created_at + ')\n\nThe page will reload and unsaved edits will be lost.')) return;
            const response = await fetch(@json(route('undo.restore')), {
                method:'POST',
                headers:{...headers, 'X-CSRF-TOKEN':@json(csrf_token()), 'Content-Type':'application/json'},
                body: JSON.stringify({step:step.id})
            });
            const result = await response.json();
            if (response.ok && result.restored) location.reload();
            else alert(result.errors?.undo?.[0] || (response.status === 409 ? result.message : 'Could not undo this change.'));
        } catch {
            alert('Could not confirm Undo. Refresh the page to check the current records.');
        } finally {
            button.disabled = false;
        }
    });
})();
</script>
