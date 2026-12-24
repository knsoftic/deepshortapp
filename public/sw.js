/* Deep Shot service worker
   - Caches only public static files (CSS, JS, icons) and the offline page.
   - Never caches signed-in pages or API responses: those always come from the server. */

const CACHE = 'deepshot-static-v2';
const PRECACHE = ['/offline.html', '/icons/icon-192.png', '/manifest.webmanifest'];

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

/* Admin phone notifications: the push only wakes us; the text comes from our own server. */
self.addEventListener('push', (event) => {
    event.waitUntil((async () => {
        const sub = await self.registration.pushManager.getSubscription();
        let alerts = [];
        try {
            const res = await fetch('/admin/notifications/pending?endpoint=' + encodeURIComponent(sub ? sub.endpoint : ''), { credentials: 'include', headers: { Accept: 'application/json' } });
            if (res.ok && (res.headers.get('content-type') || '').includes('json')) alerts = (await res.json()).alerts || [];
        } catch (e) { /* offline or signed out */ }
        if (!alerts.length) alerts = [{ title: 'Deep Shot', body: 'Something new needs your attention.', url: '/admin', tag: 'ds-generic' }];
        await Promise.all(alerts.map((a) => self.registration.showNotification(a.title, {
            body: a.body,
            tag: a.tag,
            icon: '/icons/icon-192.png',
            badge: '/icons/icon-192.png',
            data: { url: a.url },
        })));
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL((event.notification.data && event.notification.data.url) || '/admin', self.location.origin);
    if (url.origin !== self.location.origin) return;
    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windows) {
            if ('focus' in client) { await client.focus(); return client.navigate(url.href); }
        }
        return self.clients.openWindow(url.href);
    })());
});
