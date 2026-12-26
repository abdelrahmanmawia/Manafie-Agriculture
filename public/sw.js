// The app's service worker (scope "/"): it makes the app installable and shows the phone
// notifications the server sends (PushSender), opening their page when tapped. It caches
// nothing — every page comes from the network, as in the browser. The scan station has its
// own worker, scoped to /pointage/scan-station.

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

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
