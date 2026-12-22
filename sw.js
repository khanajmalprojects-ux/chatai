/* chataiopensource.com service worker.
   Conservative: network-first with a cache fallback for same-origin GET
   requests. API endpoints are never cached so battle data stays fresh, and any
   cache write only happens after a successful network response. */
'use strict';

const CACHE = 'chatai-shell-v2';

// Only cache static assets and the main shell. Never cache battle share pages,
// API responses, or anything that can hold per-session state.
function isCacheable(pathname) {
    return pathname.indexOf('/assets/') === 0
        || pathname === '/'
        || pathname === '/index.php'
        || pathname === '/manifest.webmanifest';
}

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') return;
    const url = new URL(req.url);
    if (url.origin !== location.origin) return;
    // Never intercept API calls; they must always hit the network.
    if (url.pathname.indexOf('/api/') === 0) return;

    const cacheable = isCacheable(url.pathname);
    event.respondWith(
        fetch(req)
            .then((res) => {
                if (res.ok && cacheable) {
                    const copy = res.clone();
                    caches.open(CACHE).then((cache) => cache.put(req, copy));
                }
                return res;
            })
            .catch(() => caches.match(req).then((hit) => hit || caches.match('./index.php')))
    );
});

/* ------------------------------------------------------------------ *
 * Push notifications.
 *
 * These use the native Web Push / Notification APIs only - no third-party
 * script, no ad-network tag. That is exactly why ad blockers cannot touch
 * them: a blocker removes injected <script> and <iframe> tags, but push
 * messages arrive through the browser's own push service and are shown by
 * the service worker, neither of which is an ad surface.
 * ------------------------------------------------------------------ */

self.addEventListener('push', (event) => {
    let payload = {};
    if (event.data) {
        try {
            payload = event.data.json();
        } catch (_) {
            payload = { body: event.data.text() };
        }
    }
    const title = typeof payload.title === 'string' && payload.title ? payload.title : 'chataiopensource';
    const options = {
        body: typeof payload.body === 'string' && payload.body ? payload.body : 'New activity in your arena.',
        icon: 'assets/favicon.svg',
        badge: 'assets/favicon.svg',
        data: {
            url: typeof payload.url === 'string' ? payload.url : './index.php',
            tag: typeof payload.tag === 'string' ? payload.tag : 'chatai'
        }
    };
    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = (event.notification.data && event.notification.data.url) || './index.php';
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
            for (const client of list) {
                if ('focus' in client) {
                    client.navigate(url);
                    return client.focus();
                }
            }
            return clients.openWindow(url);
        })
    );
});
