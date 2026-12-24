/* Admin: turn phone notifications on for this browser (Web Push). */
(() => {
    const box = document.querySelector('[data-push]');
    if (!box) return;
    const state = box.querySelector('[data-push-state]');
    const button = box.querySelector('[data-push-on]');
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';

    const keyBytes = (b64) => {
        const raw = atob((b64 + '='.repeat((4 - (b64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(raw, (c) => c.charCodeAt(0));
    };

    const save = (sub) => fetch(box.dataset.subscribe, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify({ endpoint: sub.endpoint }),
    });

    const show = (text, canTurnOn) => { state.textContent = text; button.hidden = !canTurnOn; };

    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
        show('This browser cannot get notifications. On iPhone, open Deep Shot from the Home Screen.', false);
        return;
    }

    navigator.serviceWorker.ready.then(async (reg) => {
        const sub = await reg.pushManager.getSubscription();
        if (sub && Notification.permission === 'granted') {
            await save(sub); // keep it linked to this admin
            show('Notifications are on for this phone.', false);
        } else if (Notification.permission === 'denied') {
            show('Notifications are blocked. Allow them in the browser or phone settings for this site.', false);
        } else {
            show('Notifications are off on this phone.', true);
        }

        button.addEventListener('click', async () => {
            button.disabled = true;
            try {
                const permission = await Notification.requestPermission();
                if (permission !== 'granted') throw new Error('Permission was not given.');
                const fresh = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(box.dataset.key) });
                const res = await save(fresh);
                if (!res.ok) throw new Error('Could not save. Reload and try again.');
                show('Notifications are on for this phone.', false);
                setTimeout(() => window.location.reload(), 800);
            } catch (err) {
                show(err.message || 'Could not turn notifications on.', true);
            } finally {
                button.disabled = false;
            }
        });
    });
})();
