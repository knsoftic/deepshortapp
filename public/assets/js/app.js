/* Deep Shot — app behaviour
   1. Service worker   2. Three-dot menu   3. Install app
   4. Password tools   5. Device fingerprint   6. Image protection */
(() => {
    'use strict';

    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));

    /* 1. Service worker (makes the site installable and gives an offline page) */
    const secure = location.protocol === 'https:' || ['localhost', '127.0.0.1'].includes(location.hostname);
    if ('serviceWorker' in navigator && secure) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw.js').catch(() => {});
        });
    }

    /* 2. Three-dot menu */
    $$('[data-menu]').forEach((menu) => {
        const button = menu.querySelector('[data-menu-toggle]');
        const panel = menu.querySelector('.menu-panel');
        const setOpen = (open) => {
            panel.hidden = !open;
            button.setAttribute('aria-expanded', String(open));
        };

        button.addEventListener('click', (event) => {
            event.stopPropagation();
            setOpen(panel.hidden);
        });
        document.addEventListener('click', (event) => {
            if (!menu.contains(event.target)) setOpen(false);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !panel.hidden) {
                setOpen(false);
                button.focus();
            }
        });
    });

    /* 3. Install app: one tap where the browser can install (Android, computers), short steps on iPhone.
          The popup opens by itself at most once a day until the app is installed (see install-sheet.blade.php). */
    const installSheet = document.querySelector('[data-install-sheet]');
    const installButtons = $$('[data-install]');
    const isStandalone = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const ua = navigator.userAgent;
    const isIOS = /iphone|ipad|ipod/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const isAndroid = /android/i.test(ua);
    const inAppBrowser = /FBAN|FBAV|FB_IAB|Instagram|Line\/|Snapchat|musical_ly|; wv\)/i.test(ua) || (isIOS && !/Safari\//.test(ua));
    let installPrompt = null;

    const installAsked = () => { try { return Number(localStorage.getItem('ds-install-asked') || 0); } catch (e) { return 0; } };
    const markInstallAsked = () => { try { localStorage.setItem('ds-install-asked', String(Date.now())); } catch (e) { /* private mode */ } };
    const showInstall = (show) => installButtons.forEach((b) => { b.hidden = !show; });
    const installMode = () => (installPrompt ? 'prompt' : inAppBrowser ? 'inapp' : isIOS ? 'ios' : isAndroid ? 'android' : null);

    const openInstall = () => {
        const mode = installMode();
        if (!installSheet || !mode || isStandalone) return;
        installSheet.querySelectorAll('[data-install-steps]').forEach((list) => { list.hidden = list.dataset.installSteps !== mode; });
        installSheet.querySelector('[data-install-go]').hidden = mode !== 'prompt';
        installSheet.querySelector('[data-install-later]').textContent = mode === 'prompt' ? 'Not now' : 'Got it';
        installSheet.hidden = false;
    };
    const closeInstall = () => { if (installSheet) installSheet.hidden = true; markInstallAsked(); };

    // Opens by itself: never over another popup, never inside the installed app, at most once a day
    const autoInstall = () => {
        if (!installSheet || installSheet.dataset.auto !== '1' || isStandalone) return;
        if (Date.now() - installAsked() < 24 * 3600 * 1000) return;
        if (document.querySelector('.sheet-backdrop:not([hidden])')) return;
        openInstall();
    };

    // The browser's own install box: one tap
    const runInstall = async () => {
        const prompt = installPrompt;
        if (!prompt) { openInstall(); return; }
        installPrompt = null;
        if (installSheet) installSheet.hidden = true;
        prompt.prompt();
        const choice = await prompt.userChoice.catch(() => null);
        if (choice && choice.outcome === 'accepted') showInstall(false);
        else { markInstallAsked(); showInstall(isIOS || isAndroid); }
    };

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        installPrompt = event;
        showInstall(true);
        setTimeout(autoInstall, 1200);
    });
    window.addEventListener('appinstalled', () => {
        installPrompt = null;
        showInstall(false);
        if (installSheet) installSheet.hidden = true;
    });

    if (!isStandalone && (isIOS || isAndroid)) {
        showInstall(true);
        // iPhone and in-app browsers never get the install box, so show the steps
        if (isIOS || inAppBrowser) setTimeout(autoInstall, 1500);
    }

    installButtons.forEach((button) => button.addEventListener('click', runInstall));
    installSheet?.querySelector('[data-install-go]').addEventListener('click', runInstall);
    installSheet?.querySelector('[data-install-later]').addEventListener('click', closeInstall);
    installSheet?.addEventListener('click', (event) => { if (event.target === installSheet) closeInstall(); });
    document.addEventListener('ds:install', openInstall);

    /* 4. Password tools: show/hide and strength meter */
    $$('[data-toggle-password]').forEach((button) => {
        const input = button.parentElement.querySelector('input');
        button.addEventListener('click', () => {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.classList.toggle('is-on', show);
            button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });
    });

    const strengthInput = document.querySelector('[data-strength]');
    const meter = document.querySelector('[data-strength-meter]');
    if (strengthInput && meter) {
        const bar = meter.querySelector('.strength-bar span');
        const text = meter.querySelector('.strength-text');
        const labels = ['Too weak', 'Weak', 'Fair', 'Good', 'Strong'];

        strengthInput.addEventListener('input', () => {
            const v = strengthInput.value;
            let score = 0;
            if (v.length >= 8) score++;
            if (/[a-z]/.test(v) && /[A-Z]/.test(v)) score++;
            if (/\d/.test(v)) score++;
            if (/[^A-Za-z0-9]/.test(v) || v.length >= 12) score++;

            meter.hidden = v.length === 0;
            meter.dataset.level = String(score);
            bar.style.width = `${(score / 4) * 100}%`;
            text.textContent = labels[score];
        });
    }

    /* 5. Device fingerprint: stable traits only (no version numbers, no window size).
          The server stores an HMAC of it and uses it to recognise the same device. */
    const fpInputs = $$('[data-fp]');
    if (fpInputs.length) {
        const value = fingerprint();
        fpInputs.forEach((input) => { input.value = value; });
    }

    function fingerprint() {
        const nav = navigator;
        const scr = screen;
        let gpu = '';
        try {
            const gl = document.createElement('canvas').getContext('webgl');
            const info = gl && gl.getExtension('WEBGL_debug_renderer_info');
            if (gl) gpu = info ? `${gl.getParameter(info.UNMASKED_VENDOR_WEBGL)}|${gl.getParameter(info.UNMASKED_RENDERER_WEBGL)}` : gl.getParameter(gl.RENDERER);
        } catch (e) { /* no WebGL */ }

        return JSON.stringify({
            ua: nav.userAgent.replace(/[\d._]+/g, ''),
            platform: nav.platform || '',
            lang: (nav.languages || [nav.language]).join(','),
            tz: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
            cores: nav.hardwareConcurrency || 0,
            memory: nav.deviceMemory || 0,
            touch: nav.maxTouchPoints || 0,
            screen: [Math.min(scr.width, scr.height), Math.max(scr.width, scr.height), scr.colorDepth].join('x'),
            gpu,
        });
    }

    /* 6. Light deterrent: no right-click / drag-save on design previews */
    document.addEventListener('contextmenu', (event) => {
        if (event.target.closest('img, .tpl-art, .tpl-thumb')) event.preventDefault();
    });

    /* 7. Forms: confirm before destructive actions, auto-submit filters */
    document.addEventListener('submit', (event) => {
        const form = event.target.closest('form[data-confirm]');
        if (form && !window.confirm(form.dataset.confirm)) event.preventDefault();
    }, true);

    // Duplicate: ask for the copy's name (left as suggested, the server picks a free one)
    $$('form[data-ask-name]').forEach((form) => form.addEventListener('submit', (event) => {
        const suggested = form.dataset.defaultName || '';
        const name = window.prompt(form.dataset.askName, suggested);
        if (name === null) { event.preventDefault(); return; }
        form.querySelector('input[name="name"]').value = name.trim() === suggested ? '' : name.trim();
    }));

    // Forms with unsaved changes (Template details): warn before leaving the page
    $$('form[data-unsaved]').forEach((form) => {
        let dirty = false;
        const mark = (event) => { if (!event.target.form || event.target.form === form) dirty = true; };
        form.addEventListener('input', mark);
        form.addEventListener('change', mark);
        form.addEventListener('submit', () => { dirty = false; });
        window.addEventListener('beforeunload', (event) => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    });

    // Categories: live preview of the card while the admin edits it
    $$('form[data-cat-form]').forEach((form) => {
        const tile = form.querySelector('[data-cat-preview]');
        if (!tile) return;
        const img = tile.querySelector('[data-cat-preview-img]');
        const iconBox = tile.querySelector('[data-cat-preview-icon]');
        const original = img.getAttribute('src');
        let objectUrl = null;
        const showImage = (src) => {
            if (src) { img.src = src; img.hidden = false; iconBox.hidden = true; tile.classList.add('has-image'); }
            else { img.hidden = true; img.removeAttribute('src'); iconBox.hidden = false; tile.classList.remove('has-image'); }
        };
        form.addEventListener('input', (event) => {
            const t = event.target;
            if (t.matches('[data-cat-name]')) tile.querySelector('[data-cat-preview-name]').textContent = t.value || 'New category';
            if (t.matches('[data-cat-sub]')) tile.querySelector('[data-cat-preview-sub]').textContent = t.value;
        });
        form.addEventListener('change', (event) => {
            const t = event.target;
            if (t.matches('[data-cat-tone]')) { tile.className = tile.className.replace(/\btone-[a-z]+\b/, `tone-${t.value}`); }
            if (t.matches('[data-cat-icon]')) { const svg = t.closest('label').querySelector('svg'); if (svg) { const copy = svg.cloneNode(true); copy.setAttribute('width', '30'); copy.setAttribute('height', '30'); iconBox.replaceChildren(copy); } }
            if (t.matches('[data-cat-file]')) {
                if (objectUrl) URL.revokeObjectURL(objectUrl);
                objectUrl = t.files[0] ? URL.createObjectURL(t.files[0]) : null;
                showImage(objectUrl || original);
                const remove = form.querySelector('[data-cat-remove]');
                if (remove && objectUrl) remove.checked = false;
            }
            if (t.matches('[data-cat-remove]')) showImage(t.checked ? null : (objectUrl || original));
        });
    });

    $$('[data-autosubmit]').forEach((input) => {
        input.addEventListener('change', () => input.form.requestSubmit());
    });

    /* Ticked items on a list (Templates): count them and enable the bulk buttons */
    $$('[data-bulk]').forEach((form) => {
        const items = () => $$(`[data-bulk-item][form="${form.id}"]`);
        const all = form.querySelector('[data-bulk-all]');
        const count = form.querySelector('[data-bulk-count]');
        const idle = count.textContent;
        const update = () => {
            const n = items().filter((i) => i.checked).length;
            count.textContent = n ? `${n} selected` : idle;
            form.querySelectorAll('[data-bulk-btn]').forEach((b) => { b.disabled = n === 0; });
            all.checked = n > 0 && n === items().length;
            all.indeterminate = n > 0 && n < items().length;
            items().forEach((i) => i.closest('.atpl, [data-bulk-row]')?.classList.toggle('is-picked', i.checked));
        };
        all.addEventListener('change', () => { items().forEach((i) => { i.checked = all.checked; }); update(); });
        items().forEach((i) => i.addEventListener('change', update));
        update();
    });

    /* 8. Upload drop zones: pick or drop files and they upload straight away */
    $$('[data-dropzone]').forEach((zone) => {
        const input = zone.querySelector('input[type="file"]');
        const send = () => { if (input.files.length) zone.closest('form').requestSubmit(); };

        input.addEventListener('change', send);
        ['dragenter', 'dragover'].forEach((type) => zone.addEventListener(type, (event) => {
            event.preventDefault();
            zone.classList.add('is-over');
        }));
        ['dragleave', 'drop'].forEach((type) => zone.addEventListener(type, () => zone.classList.remove('is-over')));
        zone.addEventListener('drop', (event) => {
            event.preventDefault();
            input.files = event.dataTransfer.files;
            send();
        });
    });

    /* 9. New template: size preset cards fill in width and height */
    const sizeW = document.querySelector('[data-size-w]');
    const sizeH = document.querySelector('[data-size-h]');
    $$('[data-size-preset]').forEach((radio) => radio.addEventListener('change', () => {
        const [w, h] = radio.value.split('x');
        sizeW.value = w;
        sizeH.value = h;
    }));

    /* 10. Template from an image: preview, name from the file, busy button while it works */
    const imageInput = document.querySelector('[data-image-input]');
    if (imageInput) {
        const preview = document.querySelector('[data-image-preview]');
        const nameInput = document.querySelector('[data-image-name]');
        imageInput.addEventListener('change', () => {
            const file = imageInput.files[0];
            if (!file) return;
            if (preview.src) URL.revokeObjectURL(preview.src);
            preview.src = URL.createObjectURL(file);
            preview.hidden = false;
            if (!nameInput.value) {
                nameInput.value = file.name.replace(/\.[a-z0-9]+$/i, '').replace(/[-_]+/g, ' ').slice(0, 120);
            }
        });
    }
    $$('form[data-busy-form]').forEach((form) => form.addEventListener('submit', () => {
        const button = form.querySelector('[data-busy-label]');
        if (!button) return;
        button.disabled = true;
        button.textContent = button.dataset.busyLabel;
    }));
    /* Payments: copy account numbers, preview the receipt, open the gateway page */
    $$("[data-copy]").forEach((button) => button.addEventListener("click", async (event) => {
        event.preventDefault();
        const label = button.lastChild;
        try {
            await navigator.clipboard.writeText(button.dataset.copy);
            const before = label.textContent;
            label.textContent = " Copied";
            setTimeout(() => { label.textContent = before; }, 1500);
        } catch (err) { /* clipboard blocked: the number is still on screen */ }
    }));
    $$("[data-proof-input]").forEach((input) => {
        const thumb = document.querySelector("[data-proof-thumb]");
        const label = document.querySelector("[data-proof-label]");
        input.addEventListener("change", () => {
            const file = input.files[0];
            if (!file) return;
            const img = document.createElement("img");
            img.alt = "";
            img.src = URL.createObjectURL(file);
            thumb.replaceChildren(img);
            label.textContent = file.name.slice(0, 40);
        });
    });
    const go = document.querySelector("[data-auto-go]");
    if (go) setTimeout(() => window.location.assign(go.href), 700);
    /* Admin plan editor: find, select all, clear, count */
    const pickList = document.querySelector("[data-pick-list]");
    if (pickList) {
        const boxes = () => Array.from(pickList.querySelectorAll("input[type=checkbox]"));
        const count = document.querySelector("[data-count]");
        const update = () => { if (count) count.textContent = boxes().filter((b) => b.checked).length; };
        pickList.addEventListener("change", update);
        document.querySelector("[data-filter-input]")?.addEventListener("input", (event) => {
            const q = event.target.value.trim().toLowerCase();
            pickList.querySelectorAll("[data-name]").forEach((el) => { el.hidden = q !== "" && !el.dataset.name.includes(q); });
        });
        const setAll = (on) => { boxes().forEach((b) => { if (!b.closest("[data-name]").hidden) b.checked = on; }); update(); };
        document.querySelector("[data-check-all]")?.addEventListener("click", () => setAll(true));
        document.querySelector("[data-check-none]")?.addEventListener("click", () => setAll(false));
    }

    /* Popups: a button with data-dialog-open="id" opens that <dialog>; the close button or a tap outside closes it */
    $$('[data-dialog-open]').forEach((button) => {
        const dialog = document.getElementById(button.dataset.dialogOpen);
        if (!dialog || typeof dialog.showModal !== 'function') return;
        button.addEventListener('click', () => dialog.showModal());
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog || event.target.closest('[data-dialog-close]')) dialog.close();
        });
    });

    /* Template previews and samples: no "Save image" menu or long-press (a deterrent only;
       they are watermarked on the server, and the clean image comes only from Generate). */
    const guarded = (el) => el instanceof HTMLImageElement && (el.matches('[data-stage]') || (el.getAttribute('src') || '').includes('/thumbs/'));
    document.addEventListener('contextmenu', (event) => { if (guarded(event.target)) event.preventDefault(); });
    document.addEventListener('dragstart', (event) => { if (guarded(event.target)) event.preventDefault(); });

    /* Admin notification form: show the page address box only for "Another page" */
    $$('[data-link-select]').forEach((select) => {
        const path = document.querySelector('[data-link-path]');
        if (!path) return;
        const sync = () => { path.hidden = select.value !== 'custom'; };
        select.addEventListener('change', sync);
        sync();
    });
    /* Admin notification form: live preview, "send to" extras, picture preview */
    const noticeForm = document.querySelector('[data-notice-form]');
    if (noticeForm) {
        const fallback = { title: 'Your title', body: 'Your short message', details: '', button: '' };
        const value = (name) => (noticeForm.querySelector(`[data-preview-input="${name}"]`)?.value || '').trim();
        const paint = () => {
            ['title', 'body', 'button'].forEach((name) => {
                $$(`[data-preview="${name}"]`, noticeForm).forEach((el) => {
                    el.textContent = value(name) || fallback[name];
                    if (name === 'button') el.hidden = !value('button');
                });
            });
            $$('[data-preview="details"]', noticeForm).forEach((el) => { el.textContent = value('details') || value('body') || fallback.body; });
            const style = noticeForm.querySelector('[data-style-input]:checked');
            const card = noticeForm.querySelector('[data-preview-card]');
            if (style && card) {
                card.className = card.className.replace(/\bstyle-\w+/, `style-${style.value}`);
                const chip = card.querySelector('[data-preview-style]');
                if (chip) chip.textContent = style.closest('label').textContent.trim();
            }
        };
        noticeForm.addEventListener('input', paint);
        noticeForm.addEventListener('change', paint);
        paint();

        const audience = noticeForm.querySelector('[data-audience-select]');
        const syncAudience = () => $$('[data-when-audience]', noticeForm).forEach((el) => { el.hidden = el.dataset.whenAudience !== audience.value; });
        audience?.addEventListener('change', syncAudience);

        let blobUrl = null;
        noticeForm.querySelector('[data-notice-image]')?.addEventListener('change', (event) => {
            const file = event.target.files && event.target.files[0];
            if (blobUrl) URL.revokeObjectURL(blobUrl);
            blobUrl = file && /^image\/(jpeg|png|webp)$/.test(file.type) ? URL.createObjectURL(file) : null;
            $$('[data-preview-image]', noticeForm).forEach((img) => { img.hidden = !blobUrl; if (blobUrl) img.src = blobUrl; else img.removeAttribute('src'); });
        });
    }

    /* Popup notification from an admin: shown once; "Close" saves that without leaving the page */
    const popup = document.querySelector('[data-notice-popup]');
    if (popup && typeof popup.showModal === 'function') {
        const form = popup.querySelector('[data-notice-dismiss]');
        setTimeout(() => popup.showModal(), 600);
        const closeQuietly = () => {
            fetch(form.action, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new FormData(form) }).catch(() => {});
            popup.close();
        };
        form.addEventListener('submit', (event) => {
            if (event.submitter && event.submitter.value === 'close') { event.preventDefault(); closeQuietly(); }
        });
        popup.addEventListener('cancel', (event) => { event.preventDefault(); closeQuietly(); });
    }

    /* A short, clear tune made in the browser (no sound file). Browsers allow sound only
       after the person has tapped or typed on the page once, so it is unlocked then. */
    const Tune = (() => {
        let ctx = null;
        const make = () => {
            const AC = window.AudioContext || window.webkitAudioContext;
            if (!ctx && AC) ctx = new AC();
            if (ctx && ctx.state === 'suspended') ctx.resume().catch(() => {});
            return ctx;
        };
        ['pointerdown', 'keydown', 'touchstart'].forEach((type) => document.addEventListener(type, make, { once: true, passive: true }));
        const note = (c, freq, start, length, volume) => {
            const osc = c.createOscillator();
            const shine = c.createOscillator();
            const gain = c.createGain();
            osc.type = 'sine';
            shine.type = 'triangle';
            osc.frequency.value = freq;
            shine.frequency.value = freq * 2;
            const t = c.currentTime + start;
            gain.gain.setValueAtTime(0.0001, t);
            gain.gain.exponentialRampToValueAtTime(volume, t + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, t + length);
            const soft = c.createGain();
            soft.gain.value = 0.18;
            osc.connect(gain);
            shine.connect(soft).connect(gain);
            gain.connect(c.destination);
            osc.start(t); shine.start(t);
            osc.stop(t + length + 0.05); shine.stop(t + length + 0.05);
        };
        return {
            play(kind) {
                const c = make();
                if (!c || c.state !== 'running') return false;
                if (kind === 'chat') {
                    [[659.25, 0], [783.99, 0.13], [1046.5, 0.26]].forEach(([f, s]) => note(c, f, s, 0.55, 0.32)); // E5 G5 C6: a bright "message" chime
                } else {
                    [[880, 0], [1318.5, 0.16]].forEach(([f, s]) => note(c, f, s, 0.5, 0.26)); // A5 E6: a soft "ping"
                }
                return true;
            },
        };
    })();

    /* Admins: new chats and alerts appear (and the tune plays) while any page of the site is open */
    const live = document.querySelector('[data-admin-live]');
    if (live) {
        const SOUND_KEY = 'ds-admin-sound';
        const HEARD_KEY = 'ds-alert-heard';
        const soundOn = () => { try { return localStorage.getItem(SOUND_KEY) !== '0'; } catch (e) { return true; } };
        const toasts = document.querySelector('[data-live-toasts]');
        const baseTitle = document.title;
        let last = parseInt(live.dataset.alertLast, 10) || 0;
        let timer = null;

        $$('[data-sound-toggle]').forEach((box) => {
            box.checked = soundOn();
            box.addEventListener('change', () => { try { localStorage.setItem(SOUND_KEY, box.checked ? '1' : '0'); } catch (e) { /* private mode */ } });
        });
        $$('[data-sound-test]').forEach((button) => button.addEventListener('click', () => { setTimeout(() => Tune.play('chat'), 30); }));

        const toast = (alert) => {
            if (!toasts) return;
            const link = document.createElement('a');
            link.className = `live-toast type-${alert.type}`;
            link.href = alert.url && alert.url.startsWith('/') ? alert.url : '/admin';
            const title = document.createElement('strong');
            title.textContent = alert.title;
            const body = document.createElement('small');
            body.textContent = alert.body;
            const close = document.createElement('button');
            close.type = 'button';
            close.className = 'live-toast-x';
            close.setAttribute('aria-label', 'Close');
            close.textContent = '×';
            close.addEventListener('click', (event) => { event.preventDefault(); link.remove(); });
            link.append(title, body, close);
            toasts.prepend(link);
            while (toasts.children.length > 3) toasts.lastElementChild.remove();
            setTimeout(() => link.classList.add('is-in'), 20);
            setTimeout(() => link.remove(), 15000);
        };

        const showCount = (count) => {
            $$('[data-chat-count]').forEach((badge) => { badge.textContent = count; badge.hidden = !count; });
            document.title = count ? `(${count}) ${baseTitle}` : baseTitle;
        };

        const poll = async () => {
            try {
                const res = await fetch(`${live.dataset.adminLive}?after=${last}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                if (!res.ok || !(res.headers.get('content-type') || '').includes('json')) return;
                const data = await res.json();
                showCount(data.chats || 0);
                const fresh = (data.alerts || []).filter((a) => a.id > last);
                last = Math.max(last, data.last || 0);
                if (!fresh.length || !soundOn()) return;
                fresh.forEach(toast);
                let heard = 0;
                try { heard = parseInt(localStorage.getItem(HEARD_KEY), 10) || 0; } catch (e) { /* ignore */ }
                const newest = Math.max(...fresh.map((a) => a.id));
                if (newest > heard) { // one tune even with several tabs open
                    try { localStorage.setItem(HEARD_KEY, String(newest)); } catch (e) { /* ignore */ }
                    Tune.play(fresh.some((a) => a.type === 'chat') ? 'chat' : 'other');
                }
            } catch (e) { /* offline: try again next time */ }
        };
        const start = () => { clearInterval(timer); timer = setInterval(poll, document.hidden ? 30000 : 12000); };
        document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); start(); });
        start();
    }
    /* Backups → Off-site copy: show the example address of the chosen storage company */
    const provider = document.querySelector('[data-offsite-provider]');
    if (provider) {
        const endpoint = document.querySelector('[data-offsite-endpoint]');
        const region = document.querySelector('[data-offsite-region]');
        const hint = () => {
            const option = provider.selectedOptions[0];
            if (endpoint) endpoint.placeholder = option.dataset.example || 'https://';
            if (region) region.placeholder = option.dataset.region || 'auto';
        };
        provider.addEventListener('change', hint);
        hint();
    }
    /* Admin → user: show "how many / of" only for a custom length */
    $$('[data-timed-form]').forEach((form) => {
        const length = form.querySelector('[data-timed-length]');
        const custom = form.querySelector('[data-timed-custom]');
        if (!length || !custom) return;
        const sync = () => { custom.hidden = length.value !== 'custom'; };
        length.addEventListener('change', sync);
        sync();
    });
})();
