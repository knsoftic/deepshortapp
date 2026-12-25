/* Deep Shot — template page (users)
   The user only fills inputs. The final image is rendered on the server, so the design
   itself never reaches the browser.
   1. Setup   2. Remember values   3. Changes   4. Photos   5. Generate */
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
    const stage = $('[data-stage]');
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
        $$('input[name^="values["], textarea[name^="values["], select[name^="values["], input[data-photo-token]', form).forEach((el) => { data[el.name] = el.value; });
        try { sessionStorage.setItem(cfg.remember, JSON.stringify(data)); } catch { /* private mode */ }
    };

    try {
        const saved = JSON.parse(sessionStorage.getItem(cfg.remember) || '{}');
        Object.entries(saved).forEach(([name, value]) => {
            const el = form.elements.namedItem(name);
            if (el && typeof value === 'string') el.value = value;
        });
    } catch { /* ignore */ }

    /* 3. Changes ------------------------------------------------------------------ */
    form.addEventListener('input', (event) => {
        const field = event.target.closest('[data-field]');
        if (field) setFieldError(field, '');
        showError('');
        remember();
    });

    /* Random inputs: roll a new value (number in its range, another name, another option) */
    const rand = (n) => (crypto.getRandomValues(new Uint32Array(1))[0] / 4294967296) * n;
    form.addEventListener('click', (event) => {
        const dice = event.target.closest('[data-dice]');
        if (!dice) return;
        const control = dice.closest('.field-control');
        const el = control.querySelector('input, select');
        if (dice.dataset.dice === 'number') {
            const from = parseFloat(dice.dataset.from), to = parseFloat(dice.dataset.to), dec = Math.max(0, parseInt(dice.dataset.decimals, 10) || 0);
            const scale = 10 ** dec;
            const lo = Math.ceil(from * scale), hi = Math.max(lo, Math.floor(to * scale));
            el.value = ((lo + Math.floor(rand(hi - lo + 1))) / scale).toFixed(dec);
        } else if (dice.dataset.dice === 'name') {
            const names = JSON.parse(dice.dataset.names || '[]').filter((n) => n !== el.value);
            if (names.length) el.value = names[Math.floor(rand(names.length))];
        } else if (dice.dataset.dice === 'pick') {
            const options = [...el.options].filter((o) => o.value !== '' && o.value !== el.value);
            if (options.length) el.value = options[Math.floor(rand(options.length))].value;
        }
        dice.classList.remove('is-rolling'); void dice.offsetWidth; dice.classList.add('is-rolling');
        el.dispatchEvent(new Event('input', { bubbles: true }));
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
                form.dispatchEvent(new CustomEvent('studio:photo'));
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
        if (!button) return; // locked template: no Generate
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

            // The finished image takes the place of the sample, and also shows below with Download
            form.dispatchEvent(new CustomEvent('studio:generated'));
            stage.src = data.image;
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

})();
