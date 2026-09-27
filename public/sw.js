/*
 * Crew HR service worker. Caches only static assets (CSS, JS, icons, face
 * models) for speed. Pages and payslips are NEVER cached — they are private
 * and must always come from the server.
 */
const CACHE = 'crew-hr-static-v1';
self.addEventListener('install', (e) => self.skipWaiting());
self.addEventListener('activate', (e) => {
    e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', (e) => {
    const url = new URL(e.request.url);
    if (e.request.method !== 'GET' || url.origin !== location.origin || !url.pathname.includes('/assets/')) {
        return; // network only
    }
    e.respondWith(caches.open(CACHE).then(async (cache) => {
        const hit = await cache.match(e.request);
        if (hit) return hit;
        const res = await fetch(e.request);
        if (res.ok) cache.put(e.request, res.clone());
        return res;
    }));
});
