// Service worker for the offline gate page: keeps a copy of gate_offline.php
// so the security PC can reload the page even when the network is down.
const CACHE = 'grace-gate-offline-v1';
const PAGE = 'gate_offline.php';

self.addEventListener('install', (e) => {
    self.skipWaiting();
    // Cache the page right away so it works offline even after a single visit.
    // Skip redirects (e.g. to the login page when the session has expired).
    e.waitUntil(
        fetch(PAGE, { credentials: 'same-origin', cache: 'no-store' })
            .then((res) => (res.ok && !res.redirected ? caches.open(CACHE).then((c) => c.put(PAGE, res)) : null))
            .catch(() => null)
    );
});

self.addEventListener('activate', (e) => {
    e.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (e) => {
    const url = new URL(e.request.url);
    if (e.request.method !== 'GET' || !url.pathname.endsWith('/' + PAGE)) return;

    // Network first; fall back to the last good copy when offline.
    e.respondWith(
        fetch(e.request)
            .then((res) => {
                if (res.ok && !res.redirected) {
                    const copy = res.clone();
                    caches.open(CACHE).then((c) => c.put(PAGE, copy));
                }
                return res;
            })
            .catch(() => caches.open(CACHE).then((c) => c.match(PAGE)).then((r) => r || Response.error()))
    );
});
