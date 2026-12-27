// The app's service worker (scope "/"): it makes the app installable and shows the phone
// notifications the server sends (PushSender), opening their page when tapped. Every page comes
// from the network, as in the browser; the one thing kept is the "Pas de connexion" page
// (offline.html and its icon), shown when a page can't be loaded at all — instead of the
// browser's own error. The scan station has its own worker, scoped to /pointage/scan-station.

const CACHE = 'hors-ligne-v1';
const HORS_LIGNE = ['/offline.html', '/icons/icon-192.png'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(HORS_LIGNE)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', (event) => event.waitUntil((async () => {
    const noms = await caches.keys();
    await Promise.all(noms.filter((n) => n.startsWith('hors-ligne-') && n !== CACHE).map((n) => caches.delete(n)));
    await self.clients.claim();
})()));

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    if (request.mode === 'navigate') {
        // The page from the network; only when there is none at all, the offline page.
        event.respondWith(fetch(request).catch(() => caches.match('/offline.html')));
    } else if (url.pathname === '/icons/icon-192.png') {
        event.respondWith(fetch(request).catch(() => caches.match(request)));
    }
});

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { body: event.data ? event.data.text() : '' };
    }
    event.waitUntil(self.registration.showNotification(data.title || 'Manafie Agriculture', {
        body: data.body || '',
        icon: '/icons/icon-192.png',
        badge: '/icons/badge-96.png',
        tag: data.tag || undefined,
        renotify: !!data.tag,
        // The phone's own sound plays (Android: Chrome's notification settings for this site);
        // a page can't choose it, only ask for a vibration and not to be silent.
        silent: false,
        vibrate: [200, 100, 200],
        data: { url: data.url || '/notifications' },
    }));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    // Only a page of this app: the url is the server's, relative.
    const url = new URL(event.notification.data?.url || '/notifications', self.location.origin);
    if (url.origin !== self.location.origin) return;
    event.waitUntil((async () => {
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const open = windows.find((w) => new URL(w.url).origin === self.location.origin);
        if (open) {
            await open.focus();
            return open.navigate(url.href);
        }
        return self.clients.openWindow(url.href);
    })());
});
