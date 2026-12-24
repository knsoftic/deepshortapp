/* Deep Shot — template page (users)
   The user only fills inputs. Every preview and the final image are rendered on
   the server, so the design itself never reaches the browser.
   1. Setup   2. Remember values   3. Live preview   4. Photos   5. Generate */
(() => {
    'use strict';

    /* 1. Setup ------------------------------------------------------------------ */
    const form = document.querySelector('[data-studio-form]');
    const configEl = document.getElementById('studio-config');
    if (!form || !configEl) return;

    const cfg = JSON.parse(configEl.textContent);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const preview = $('[data-preview]');
    const busy = $('[data-busy]');
    const button = $('[data-generate]');
    const formError = $('[data-form-error]');

    const post = (url, body) => fetch(url, {
        method: 'POST',
        body,
        credentials: 'same-origin',
        headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
    });

    const showError = (message) => {
        formError.textContent = message || '';
        formError.hidden = !message;
    };

    const failText = (status) => ({
        419: 'Your session expired. Please reload the page.',
        429: 'Too many requests — please wait a minute and try again.',
    }[status] || 'Something went wrong. Please try again.');

    /* 2. Remember values while switching styles / reloading ------------------- */
    const remember = () => {
        const data = {};
        $$('input[name^="values["], textarea[name^="values["], input[data-photo-token]', form).forEach((el) => { data[el.name] = el.value; });
        try { sessionStorage.setItem(cfg.remember, JSON.stringify(data)); } catch { /* private mode */ }
    };

    try {
        const saved = JSON.parse(sessionStorage.getItem(cfg.remember) || '{}');
        Object.entries(saved).forEach(([name, value]) => {
            const el = form.elements.namedItem(name);
            if (el && typeof value === 'string') el.value = value;
        });
    } catch { /* ignore */ }

    /* 3. Live preview ------------------------------------------------------------ */
    let timer = null;
    let sequence = 0;
    let objectUrl = null;

    const refresh = async () => {
        const mine = ++sequence;
        busy.hidden = false;
        try {
            const response = await post(cfg.preview, new FormData(form));
            if (mine !== sequence) return;
            if (!response.ok) throw new Error(failText(response.status));
            const blob = await response.blob();
            if (mine !== sequence) return;
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = URL.createObjectURL(blob);
            preview.src = objectUrl;
        } catch (error) {
            if (mine === sequence) showError(error.message);
        } finally {
            if (mine === sequence) busy.hidden = true;
        }
    };

    const schedule = (delay = 450) => {
        clearTimeout(timer);
        timer = setTimeout(refresh, delay);
    };

    form.addEventListener('input', (event) => {
        const field = event.target.closest('[data-field]');
        if (field) setFieldError(field, '');
        showError('');
        remember();
        if (cfg.preview && event.target.name?.startsWith('values[')) schedule();
    });

    /* 4. Photos: upload once, keep only a private token -------------------------- */
    $$('[data-photo-input]').forEach((input) => {
        const field = input.closest('[data-field]');
        const token = $('[data-photo-token]', field);
        const thumb = $('[data-photo-thumb]', field);
        const label = $('[data-photo-label]', field);

        input.addEventListener('change', async () => {
            const file = input.files[0];
            if (!file) return;
            if (file.size > 12 * 1024 * 1024) {
                setFieldError(field, 'This photo is larger than 12 MB.');
                return;
            }
            setFieldError(field, '');
            label.textContent = 'Uploading…';
            field.classList.add('is-busy');

            const body = new FormData();
            body.append('photo', file);
            try {
                const response = await post(cfg.photo, body);
                const data = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(data.errors?.photo?.[0] || data.message || failText(response.status));
                token.value = data.token;
                const img = document.createElement('img');
                img.alt = '';
                img.src = URL.createObjectURL(file);
                thumb.replaceChildren(img);
                label.textContent = 'Change photo';
                remember();
                if (cfg.preview) schedule(0);
            } catch (error) {
                label.textContent = 'Choose a photo';
                setFieldError(field, error.message);
            } finally {
                field.classList.remove('is-busy');
                input.value = '';
            }
        });
    });

    /* 5. Generate the final image ------------------------------------------------ */
    function setFieldError(field, message) {
        const p = $('[data-error]', field);
        p.textContent = message;
        p.hidden = !message;
        $('.field-control', field)?.classList.toggle('has-error', Boolean(message));
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!button) return; // locked template: preview only
        showError('');
        $$('[data-field]', form).forEach((field) => setFieldError(field, ''));

        const label = $('span', button);
        const idle = label.textContent;
        button.disabled = true;
        label.textContent = 'Creating your image…';

        try {
            const response = await post(cfg.generate, new FormData(form));
            const data = await response.json().catch(() => ({}));

            if (response.status === 422 && data.errors) {
                let first = null;
                Object.entries(data.errors).forEach(([key, messages]) => {
                    const name = key.replace(/^(values|photos)\.(.+)$/, '$1[$2]');
                    const field = form.querySelector(`[data-field="${CSS.escape(name)}"]`);
                    if (field) {
                        setFieldError(field, messages[0]);
                        first ??= field;
                    } else {
                        showError(messages[0]);
                    }
                });
                first?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            if (!response.ok) throw new Error(failText(response.status));

            // The finished image takes the place of the sample/preview, and also shows below with Download
            clearTimeout(timer);
            sequence++;
            preview.src = data.image;
            $('[data-sample-note]')?.remove();
            const result = $('[data-result]');
            $('[data-result-img]', result).src = data.image;
            $('[data-result-download]', result).href = data.download;
            result.hidden = false;
            result.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } catch (error) {
            showError(error.message);
        } finally {
            button.disabled = false;
            label.textContent = idle;
        }
    });

    if (cfg.preview) refresh(); // live preview off: the watermarked sample stays until Generate
})();
