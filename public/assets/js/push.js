/* Notifications (Web Push) for everyone signed in.
   - Asks when the app opens and keeps reminding while they are off (see push-prompt.blade.php).
   - Once allowed, keeps this phone linked to the account without asking again.
   - The "Turn on" boxes on the Notifications pages use the same code. */
(() => {
    const sheet = document.querySelector('[data-push-sheet]');
    if (!sheet) return;

    const key = sheet.dataset.key;
    const saveUrl = sheet.dataset.save;
    const user = sheet.dataset.user || '0';
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const HOUR = 3600 * 1000;

    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window && window.isSecureContext;
    const isIOS = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const isAndroid = /android/i.test(navigator.userAgent);
    const standalone = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

    const store = {
        get: (k) => { try { return Number(localStorage.getItem(`${k}-${user}`) || 0); } catch (e) { return 0; } },
        set: (k, v) => { try { localStorage.setItem(`${k}-${user}`, String(v)); } catch (e) { /* private mode */ } },
    };
    const due = (k, hours) => Date.now() - store.get(k) > hours * HOUR;

    const keyBytes = (b64) => {
        const raw = atob((b64 + '='.repeat((4 - (b64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(raw, (c) => c.charCodeAt(0));
    };
    const sameKey = (sub) => {
        const current = sub.options && sub.options.applicationServerKey;
        if (!current) return true;
        const a = new Uint8Array(current);
        const b = keyBytes(key);
        return a.length === b.length && a.every((v, i) => v === b[i]);
    };

    const save = async (sub) => {
        const json = sub.toJSON();
        const res = await fetch(saveUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify({ endpoint: json.endpoint, auth: json.keys && json.keys.auth }),
        });
        if (!res.ok) {
            const data = await res.json().catch(() => ({}));
            throw new Error((data.errors && Object.values(data.errors)[0]?.[0]) || 'Could not save. Reload and try again.');
        }
        store.set('ds-push-saved', Date.now());
    };

    // The browser's subscription for this site (made fresh if missing or made with old keys)
    const subscription = async () => {
        const reg = await navigator.serviceWorker.ready;
        let sub = await reg.pushManager.getSubscription();
        if (sub && !sameKey(sub)) { await sub.unsubscribe(); sub = null; }
        return sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(key) });
    };

    const turnOn = async () => {
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') return permission;
        await save(await subscription());
        return 'granted';
    };

    /* ---------- The popup ---------- */

    const title = sheet.querySelector('[data-push-title]');
    const text = sheet.querySelector('[data-push-text]');
    const steps = sheet.querySelector('[data-push-steps]');
    const error = sheet.querySelector('[data-push-error]');
    const allow = sheet.querySelector('[data-push-allow]');
    const later = sheet.querySelector('[data-push-later]');
    let mode = 'ask';

    const blockedSteps = () => {
        if (isIOS) return ['Open the iPhone <b>Settings</b> app.', 'Tap <b>Notifications</b>, then <b>Deep Shot</b>.', 'Turn on <b>Allow Notifications</b>.'];
        if (isAndroid && standalone) return ['Press and hold the Deep Shot app icon, tap <b>App info</b> (ⓘ).', 'Tap <b>Notifications</b>.', 'Turn on <b>All notifications</b>.'];
        if (isAndroid) return ['Tap the <b>⋮</b> menu or the icon left of the address bar.', 'Tap <b>Permissions</b> or <b>Site settings</b> → <b>Notifications</b>.', 'Choose <b>Allow</b>, then come back here.'];
        return ['Click the icon left of the address bar.', 'Set <b>Notifications</b> to <b>Allow</b>.', 'Come back here and reload the page.'];
    };

    const open = (next) => {
        mode = next;
        error.hidden = true;
        steps.replaceChildren();
        steps.hidden = true;
        later.textContent = 'Not now';
        if (mode === 'ask') {
            title.textContent = 'Turn on notifications';
            text.textContent = 'Get replies from support, payment updates and special offers straight away, even when the app is closed.';
            allow.textContent = 'Allow notifications';
        } else if (mode === 'blocked') {
            title.textContent = 'Notifications are blocked';
            text.textContent = 'You will miss replies, payment updates and offers. Turn them on in a few taps:';
            blockedSteps().forEach((html) => { const li = document.createElement('li'); li.innerHTML = html; steps.append(li); });
            steps.hidden = false;
            allow.textContent = 'I turned them on';
        } else if (mode === 'install') {
            title.textContent = 'Get notifications on your iPhone';
            text.textContent = 'iPhone sends notifications only to apps on the Home Screen. Add Deep Shot there first (iOS 16.4 or newer), then open it from the Home Screen.';
            allow.textContent = 'Show me how';
        }
        sheet.hidden = false;
    };
    const close = () => { sheet.hidden = true; };

    later.addEventListener('click', () => { store.set('ds-push-asked', Date.now()); close(); });
    sheet.addEventListener('click', (e) => { if (e.target === sheet) { store.set('ds-push-asked', Date.now()); close(); } });

    allow.addEventListener('click', async () => {
        if (mode === 'install') {
            store.set('ds-push-asked', Date.now());
            close();
            document.dispatchEvent(new Event('ds:install'));
            return;
        }
        if (mode === 'blocked' && Notification.permission === 'denied') {
            error.textContent = 'Still blocked. Follow the steps above, then tap again.';
            error.hidden = false;
            return;
        }
        allow.disabled = true;
        try {
            const result = await turnOn();
            if (result === 'granted') { close(); refreshBoxes(); }
            else if (result === 'denied') open('blocked');
            else { store.set('ds-push-asked', Date.now()); close(); }
        } catch (err) {
            error.textContent = err.message || 'Could not turn notifications on.';
            error.hidden = false;
        } finally {
            allow.disabled = false;
        }
    });

    /* ---------- "Turn on" boxes on the Notifications pages ---------- */

    const boxes = document.querySelectorAll('[data-push]');
    const refreshBoxes = () => boxes.forEach((box) => {
        const state = box.querySelector('[data-push-state]');
        const button = box.querySelector('[data-push-on]');
        const show = (msg, canTurnOn) => { state.textContent = msg; button.hidden = !canTurnOn; };
        if (!supported) {
            show(isIOS && !standalone ? 'Add Deep Shot to your Home Screen and open it from there to get notifications.' : 'This browser cannot get notifications.', isIOS && !standalone);
            button.textContent = 'Show me how';
            button.onclick = () => open('install');
            return;
        }
        button.textContent = 'Turn on';
        button.onclick = () => open(Notification.permission === 'denied' ? 'blocked' : 'ask');
        if (Notification.permission === 'granted') show('Notifications are on for this phone.', false);
        else if (Notification.permission === 'denied') show('Notifications are blocked on this phone.', true);
        else show('Notifications are off on this phone.', true);
    });
    refreshBoxes();

    /* ---------- When the app opens ---------- */

    try { if (navigator.clearAppBadge) navigator.clearAppBadge(); } catch (e) { /* not supported */ }

    // iPhone in Safari: the Install popup (install-sheet.blade.php) comes first; it tells them about notifications
    if (!supported) return;

    if (Notification.permission === 'granted') {
        // Allowed already: make sure this phone is linked to this account (quietly)
        subscription().then((sub) => (due('ds-push-saved', 12) ? save(sub) : null)).catch(() => {});
        return;
    }

    if (sheet.dataset.auto !== '1') return;
    // In the browser the Install popup goes first; never two popups at once (it asks again on a later page)
    const autoOpen = (next) => { if (!document.querySelector('.sheet-backdrop:not([hidden])')) open(next); };
    const wait = standalone ? 1200 : 3500;
    if (Notification.permission === 'default' && due('ds-push-asked', 3)) setTimeout(() => autoOpen('ask'), wait);
    if (Notification.permission === 'denied' && due('ds-push-asked', 24)) setTimeout(() => autoOpen('blocked'), wait);
})();
