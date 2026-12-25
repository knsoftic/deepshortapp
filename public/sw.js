/* Deep Shot service worker
   - Caches only public static files (CSS, JS, icons) and the offline page.
   - Never caches signed-in pages or API responses: those always come from the server. */

const CACHE = 'deepshot-static-v3';
const PRECACHE = ['/offline.html', '/icons/icon-192.png', '/icons/badge-96.png', '/manifest.webmanifest'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(PRECACHE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) return;

    // Pages: always network; show the offline page when there is no connection.
    if (request.mode === 'navigate') {
        event.respondWith(fetch(request).catch(() => caches.match('/offline.html')));
        return;
    }

    // Static files: serve from cache, refresh in the background.
    if (url.pathname.startsWith('/assets/') || url.pathname.startsWith('/icons/')) {
        event.respondWith(
            caches.open(CACHE).then(async (cache) => {
                const cached = await cache.match(request);
                const network = fetch(request).then((response) => {
                    if (response.ok) cache.put(request, response.clone());
                    return response;
                }).catch(() => cached);
                return cached || network;
            }),
        );
    }
});

/* Notifications: the push only wakes us; the text comes from our own server.
   We prove we are this browser with the subscription's private auth secret. */
self.addEventListener('push', (event) => {
    event.waitUntil((async () => {
        let items = [];
        try {
            const sub = await self.registration.pushManager.getSubscription();
            const json = sub ? sub.toJSON() : {};
            const res = await fetch('/push/pending', {
                method: 'POST',
                credentials: 'include',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ endpoint: json.endpoint || '', auth: (json.keys && json.keys.auth) || '' }),
            });
            if (res.ok && (res.headers.get('content-type') || '').includes('json')) items = (await res.json()).items || [];
        } catch (e) { /* offline: show the general note below */ }
        if (!items.length) items = [{ title: 'Deep Shot', body: 'You have something new. Tap to open.', url: '/notifications', tag: 'ds-generic' }];

        await Promise.all(items.map((n) => self.registration.showNotification(n.title, {
            body: n.body,
            tag: n.tag,
            image: n.image && n.image.startsWith("/") ? n.image : undefined,
            actions: n.button ? [{ action: "open", title: n.button }] : [],
            renotify: !n.again,
            silent: !!n.again,
            icon: '/icons/icon-192.png',
            badge: '/icons/badge-96.png',
            vibrate: [80, 40, 80],
            data: { url: n.url },
        })));

        // Number on the app icon (Android and installed apps that support it)
        try {
            const shown = await self.registration.getNotifications();
            if (self.navigator.setAppBadge) await self.navigator.setAppBadge(shown.length);
        } catch (e) { /* not supported */ }
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL((event.notification.data && event.notification.data.url) || '/', self.location.origin);
    if (url.origin !== self.location.origin) return; // only pages of this site
    event.waitUntil((async () => {
        try {
            const left = await self.registration.getNotifications();
            if (self.navigator.setAppBadge) await (left.length ? self.navigator.setAppBadge(left.length) : self.navigator.clearAppBadge());
        } catch (e) { /* not supported */ }
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windows) {
            if ('focus' in client) { await client.focus(); return client.navigate(url.href); }
        }
        return self.clients.openWindow(url.href);
    })());
});