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
        $$('input[name^="values["], textarea[name^="values["], select[name^="values["], input[name^="ranges["], select[name^="ranges["], input[data-photo-token]', form).forEach((el) => { data[el.name] = el.value; });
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
            // The user's own minimum, maximum and step (boxes under the field)
            const range = dice.closest('[data-field]').querySelector('[data-num-range]');
            const read = (sel, fallback) => { const v = parseFloat(String(range?.querySelector(sel)?.value ?? '').replace(/,/g, '')); return Number.isFinite(v) ? v : fallback; };
            const dec = Math.max(0, parseInt(dice.dataset.decimals, 10) || 0);
            let from = read('[data-range-from]', parseFloat(dice.dataset.from));
            let to = read('[data-range-to]', parseFloat(dice.dataset.to));
            if (from > to) [from, to] = [to, from];
            const step = Math.max(1 / 10 ** dec, read('[data-range-step]', parseFloat(dice.dataset.step) || 1));
            const count = Math.floor((to - from) / step + 1e-9);
            let k = Math.floor(rand(count + 1));
            if (count > 0 && Math.min(to, from + k * step).toFixed(dec) === el.value) k = (k + 1) % (count + 1);
            el.value = Math.min(to, from + k * step).toFixed(dec);
        } else if (dice.dataset.dice === 'name') {
            const names = JSON.parse(dice.dataset.names || '[]').filter((n) => n !== el.value);
            if (names.length) el.value = names[Math.floor(rand(names.length))];
        } else if (dice.dataset.dice === 'time') {
            // The user's own range (From / To under the field); "from" after "to" runs past midnight
            const mins = (t) => { const [hh, mm] = String(t || '').split(':').map(Number); return (hh || 0) * 60 + (mm || 0); };
            const range = dice.closest('[data-field]').querySelector('[data-time-range]');
            const lo = mins(range?.querySelector('[data-range-from]').value || dice.dataset.from);
            let hi = mins(range?.querySelector('[data-range-to]').value || dice.dataset.to);
            if (hi < lo) hi += 1440;
            const now = mins(el.value) < lo ? mins(el.value) + 1440 : mins(el.value);
            let m = lo + Math.floor(rand(hi - lo + 1));
            if (hi > lo && m === now) m = lo + ((m - lo + 1) % (hi - lo + 1));
            m %= 1440;
            el.value = `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
        } else if (dice.dataset.dice === 'phone') {
            // A network code (the chosen network, or any) and 7 random digits
            const net = dice.closest('[data-field]').querySelector('[data-range-network]');
            const codes = String(net?.selectedOptions[0]?.dataset.codes || dice.dataset.codes || '').split(',').filter(Boolean);
            if (codes.length) {
                let rest = String(1 + Math.floor(rand(9)));
                for (let i = 0; i < 6; i++) rest += String(Math.floor(rand(10)));
                el.value = codes[Math.floor(rand(codes.length))] + rest;
            }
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

    /* A new From / To range rolls a new time inside it */
    form.addEventListener('change', (event) => {
        if (!event.target.matches('[data-range-from], [data-range-to], [data-range-step], [data-range-network]')) return;
        const dice = event.target.closest('[data-field]').querySelector('[data-dice="time"], [data-dice="phone"], [data-dice="number"]');
        if (dice) dice.click();
    });

    /* 6. Show options: the design drawn 6 times with new random values.
       Tap the ones you like: use one in the form, or download the picked ones. Each download is a
       normal Generate (plan check, watermark rules, saved in My Designs), one after another. */
    const optionsBtn = $('[data-options]');
    const sheet = $('[data-options-sheet]');
    if (optionsBtn && sheet && cfg.options) {
        const grid = $('[data-options-grid]', sheet);
        const more = $('[data-options-more]', sheet);
        const allBtn = $('[data-options-all]', sheet);
        const useBtn = $('[data-options-use]', sheet);
        const getBtn = $('[data-options-download]', sheet);
        const status = $('[data-options-status]', sheet);
        const done = $('[data-options-done]', sheet);
        const isImage = (src) => /^data:image\/jpeg;base64,/.test(src || '');
        let items = [];
        let picked = new Set();
        let busy = false;

        const open = () => { if (!sheet.open) { if (sheet.showModal) sheet.showModal(); else sheet.setAttribute('open', ''); } };
        const close = () => { if (busy) return; if (sheet.close) sheet.close(); else sheet.removeAttribute('open'); };
        const say = (text) => { status.textContent = text || ''; };
        const placeholders = () => Array.from({ length: 6 }, () => {
            const tile = document.createElement('div');
            tile.className = 'option-tile is-loading';
            const spin = document.createElement('span');
            spin.className = 'spinner';
            tile.append(spin);
            return tile;
        });

        const refresh = () => {
            $$('.option-tile[data-index]', grid).forEach((tile) => {
                const on = picked.has(Number(tile.dataset.index));
                tile.classList.toggle('is-picked', on);
                tile.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            const n = picked.size;
            allBtn.textContent = items.length && n === items.length ? 'Clear' : 'Select all';
            allBtn.disabled = busy || !items.length;
            useBtn.disabled = busy || n !== 1;
            if (getBtn) {
                getBtn.disabled = busy || n === 0;
                $('span', getBtn).textContent = n ? `Download ${n}` : 'Download';
            }
            more.disabled = busy;
            if (!busy) say(n ? `${n} selected` : 'Tap the ones you like');
        };

        const fill = (option) => {
            Object.entries(option.values || {}).forEach(([key, value]) => {
                const el = form.elements.namedItem(`values[${key}]`);
                if (!el || typeof value !== 'string') return;
                el.value = value;
                el.dispatchEvent(new Event('input', { bubbles: true }));
            });
        };

        const use = () => {
            const option = items[[...picked][0]];
            if (!option) return;
            fill(option);
            // When the picture area is not live, show the chosen (watermarked) version there
            if (!$('[data-busy]') && stage && isImage(option.image)) {
                stage.src = option.image;
                const note = $('[data-sample-note]');
                if (note) note.hidden = true;
            }
            close();
            optionsBtn.focus();
        };

        const load = async () => {
            if (busy) return;
            busy = true;
            items = [];
            picked = new Set();
            done.hidden = true;
            done.replaceChildren();
            optionsBtn.disabled = true;
            showError('');
            grid.replaceChildren(...placeholders());
            refresh();
            say('Making 6 versions…');
            open();
            try {
                const response = await post(cfg.options, new FormData(form));
                const data = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(data.message || failText(response.status));
                items = (Array.isArray(data.options) ? data.options : []).filter((o) => isImage(o.image));
                grid.replaceChildren(...items.map((option, i) => {
                    const tile = document.createElement('button');
                    tile.type = 'button';
                    tile.className = 'option-tile';
                    tile.dataset.index = String(i);
                    tile.setAttribute('aria-label', `Option ${i + 1}`);
                    const img = document.createElement('img');
                    img.alt = `Option ${i + 1}`;
                    img.draggable = false;
                    img.src = option.image;
                    const num = document.createElement('span');
                    num.className = 'option-num';
                    num.textContent = String(i + 1);
                    const tick = document.createElement('span');
                    tick.className = 'option-tick';
                    tick.textContent = '✓';
                    tile.append(img, num, tick);
                    tile.addEventListener('click', () => {
                        if (busy) return;
                        if (picked.has(i)) picked.delete(i); else picked.add(i);
                        refresh();
                    });
                    tile.addEventListener('dblclick', () => { picked = new Set([i]); use(); });
                    return tile;
                }));
                busy = false;
                refresh();
            } catch (error) {
                busy = false;
                close();
                showError(error.message);
            } finally {
                busy = false;
                optionsBtn.disabled = false;
                refresh();
            }
        };

        const saveFile = (url) => {
            const a = document.createElement('a');
            a.href = url;
            a.download = '';
            a.rel = 'noopener';
            document.body.append(a);
            a.click();
            a.remove();
        };
        const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

        const download = async () => {
            if (busy || !getBtn || !picked.size) return;
            busy = true;
            refresh();
            const list = [...picked].sort((a, b) => a - b);
            const made = [];
            let problem = '';
            for (const [n, index] of list.entries()) {
                say(`Making ${n + 1} of ${list.length}…`);
                const body = new FormData(form);
                Object.entries(items[index].values || {}).forEach(([key, value]) => { if (typeof value === 'string') body.set(`values[${key}]`, value); });
                try {
                    const response = await post(cfg.generate, body);
                    const data = await response.json().catch(() => ({}));
                    if (!response.ok) {
                        problem = data.message || Object.values(data.errors || {})[0]?.[0] || failText(response.status);
                        break;
                    }
                    made.push({ index, ...data });
                    saveFile(data.download);
                    if (n < list.length - 1) await wait(900);
                } catch {
                    problem = 'Connection problem. Please try again.';
                    break;
                }
            }
            busy = false;
            refresh();
            // A list too, in case the browser held back some downloads
            if (made.length) {
                const title = document.createElement('p');
                title.className = 'options-done-title';
                title.textContent = `${made.length} image${made.length > 1 ? 's' : ''} ready — also saved in My Designs.`;
                const links = made.map((item) => {
                    const a = document.createElement('a');
                    a.className = 'btn btn-outline btn-sm';
                    a.href = item.download;
                    a.textContent = `Download ${item.index + 1}`;
                    return a;
                });
                const row = document.createElement('div');
                row.className = 'row wrap';
                row.append(...links);
                done.replaceChildren(title, row);
                done.hidden = false;
            }
            say(problem || `${made.length} downloaded`);
        };

        optionsBtn.addEventListener('click', load);
        more.addEventListener('click', load);
        allBtn.addEventListener('click', () => {
            picked = picked.size === items.length ? new Set() : new Set(items.map((_, i) => i));
            refresh();
        });
        useBtn.addEventListener('click', use);
        getBtn?.addEventListener('click', download);
        sheet.addEventListener('cancel', (event) => { if (busy) event.preventDefault(); });
        sheet.addEventListener('click', (event) => {
            if (event.target === sheet || event.target.closest('[data-options-close]')) close();
        });
    }
})();
