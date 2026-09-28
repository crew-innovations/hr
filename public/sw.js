/*
 * Crew HR service worker. Caches only static assets (CSS, JS, icons, face
 * models) for speed. Pages and payslips are NEVER cached — they are private
 * and must always come from the server.
 */
const CACHE = 'crew-hr-static-v4';
// face recognition files, fetched in the background once so sign-in is fast even the first time
const MODELS = ['face-api.js', 'model/tiny_face_detector_model-weights_manifest.json', 'model/tiny_face_detector_model.bin',
    'model/face_landmark_68_tiny_model-weights_manifest.json', 'model/face_landmark_68_tiny_model.bin',
    'model/face_recognition_model-weights_manifest.json', 'model/face_recognition_model.bin']
    .map((f) => new URL('assets/vendor/face-api/' + f, self.registration.scope).toString());
self.addEventListener('install', (e) => self.skipWaiting());
self.addEventListener('activate', (e) => {
    e.waitUntil(caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim()));
    // not awaited: never delays the app
    caches.open(CACHE).then(async (cache) => {
        for (const url of MODELS) {
            if (!(await cache.match(url))) { try { const r = await fetch(url); if (r.ok) await cache.put(url, r); } catch (err) { /* try again next time */ } }
        }
    });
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
