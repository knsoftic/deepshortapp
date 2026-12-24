/* Deep Shot — live preview while typing (only included when the admin switched it on).
   Each preview is drawn on the server: small, compressed and watermarked with the user's ID. */
(() => {
    'use strict';

    const form = document.querySelector('[data-studio-form]');
    const configEl = document.getElementById('studio-config');
    if (!form || !configEl) return;
    const cfg = JSON.parse(configEl.textContent);
    if (!cfg.preview) return;

    const stage = document.querySelector('[data-stage]');
    const busy = document.querySelector('[data-busy]');
    const formError = document.querySelector('[data-form-error]');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    let timer = null;
    let sequence = 0;
    let objectUrl = null;

    const showError = (message) => { formError.textContent = message || ''; formError.hidden = !message; };

    const refresh = async () => {
        const mine = ++sequence;
        if (busy) busy.hidden = false;
        try {
            const response = await fetch(cfg.preview, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
            });
            if (mine !== sequence) return;
            if (!response.ok) {
                const data = await response.json().catch(() => ({}));
                throw new Error(data.message || (response.status === 419 ? 'Your session expired. Please reload the page.' : 'Preview is not available right now. You can still press Generate.'));
            }
            const blob = await response.blob();
            if (mine !== sequence) return;
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = URL.createObjectURL(blob);
            stage.src = objectUrl;
        } catch (error) {
            if (mine === sequence) showError(error.message);
        } finally {
            if (mine === sequence && busy) busy.hidden = true;
        }
    };

    const schedule = (delay = 450) => {
        clearTimeout(timer);
        timer = setTimeout(refresh, delay);
    };

    form.addEventListener('input', (event) => { if (event.target.name?.startsWith('values[')) schedule(); });
    form.addEventListener('studio:photo', () => schedule(0));
    form.addEventListener('studio:generated', () => { clearTimeout(timer); sequence++; if (busy) busy.hidden = true; });

    refresh();
})();