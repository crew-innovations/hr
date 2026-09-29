/*
 * Installable app support: registers the service worker, offers the install
 * prompt and, when employees must use the installed app, shows the install
 * screen instead of the portal in a normal browser tab.
 */
(function () {
    function installed() {
        try {
            return window.matchMedia('(display-mode: standalone)').matches
                || window.matchMedia('(display-mode: fullscreen)').matches
                || window.matchMedia('(display-mode: minimal-ui)').matches
                || window.matchMedia('(display-mode: window-controls-overlay)').matches
                || window.navigator.standalone === true
                || document.referrer.indexOf('android-app://') === 0;
        } catch (e) { return false; }
    }
    window.crewIsInstalledApp = installed;

    function platform() {
        var ua = navigator.userAgent || '';
        var ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
        if (/FBAN|FBAV|Instagram|WhatsApp|Line\/|Snapchat|LinkedInApp|GSA\/|; wv\)/.test(ua)) return 'inapp';
        if (ios) return /CriOS|FxiOS|EdgiOS|OPiOS/.test(ua) ? 'ios-other' : 'ios-safari';
        if (/Android/.test(ua)) return 'android';
        return 'desktop';
    }

    var gate = document.getElementById('app-gate');
    function showGate() {
        if (!gate || installed()) return;
        var p = platform();
        gate.querySelectorAll('.app-gate-steps').forEach(function (el) { el.hidden = el.getAttribute('data-platform') !== p; });
        gate.hidden = false;
        document.body.classList.add('gated');
    }
    function hideGate() {
        if (!gate) return;
        gate.hidden = true;
        document.body.classList.remove('gated');
    }
    if (document.body.getAttribute('data-require-app') === '1') {
        showGate();
        try { window.matchMedia('(display-mode: standalone)').addEventListener('change', function (e) { if (e.matches) hideGate(); }); } catch (e) { /* old browser */ }
    }
    window.addEventListener('appinstalled', function () {
        if (!gate) return;
        var lead = gate.querySelector('.app-gate-lead');
        if (lead) lead.textContent = 'Installed. Open Crew from your home screen or app list to continue.';
        gate.querySelectorAll('[data-install-app]').forEach(function (b) { b.hidden = true; });
    });
    document.addEventListener('click', function (e) {
        var c = e.target.closest('[data-copy-link]');
        if (!c) return;
        var link = location.origin + location.pathname.replace(/\/portal.*$/, '/portal');
        var done = function () { c.lastChild.textContent = ' Link copied'; };
        if (navigator.clipboard) navigator.clipboard.writeText(link).then(done, function () { window.prompt('Copy this link', link); });
        else window.prompt('Copy this link', link);
    });

    if (!('serviceWorker' in navigator) || location.protocol !== 'https:' && location.hostname !== '127.0.0.1' && location.hostname !== 'localhost') return;
    var base = (document.querySelector('meta[name="asset-base"]') || {}).content || '/assets';
    navigator.serviceWorker.register(base.replace(/assets$/, '') + 'sw.js').catch(function () {});
    var deferred = null;
    window.addEventListener('beforeinstallprompt', function (e) {
        e.preventDefault();
        deferred = e;
        document.querySelectorAll('[data-install-app]').forEach(function (b) { b.hidden = false; });
    });
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-install-app]');
        if (!b || !deferred) return;
        deferred.prompt();
        deferred.userChoice.finally(function () { deferred = null; b.hidden = true; });
    });

    // ---- Push notifications -------------------------------------------------------
    var pushKey = (document.querySelector('meta[name="push-key"]') || {}).content || '';
    var pushUrl = (document.querySelector('meta[name="push-url"]') || {}).content || '/push';
    var pushSupported = 'PushManager' in window && 'Notification' in window && pushKey !== '';
    var pgate = document.getElementById('push-gate');

    function keyBytes(b64) {
        var raw = atob((b64 + '==='.slice((b64.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
        return out;
    }
    function sameKey(a, b) {
        if (!a) return false;
        a = new Uint8Array(a);
        if (a.length !== b.length) return false;
        for (var i = 0; i < a.length; i++) if (a[i] !== b[i]) return false;
        return true;
    }
    function post(path, data) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        fd.append('_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
        return fetch(pushUrl + path, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
            .then(function (r) {
                return r.json().catch(function () { return {}; }).then(function (j) {
                    if (!r.ok) throw new Error(j.message || 'Could not save the notification setting. Please try again.');
                    return j;
                });
            });
    }
    function swReady() {
        return Promise.race([navigator.serviceWorker.ready, new Promise(function (_, reject) {
            setTimeout(function () { reject(new Error('The app is still loading. Please try again in a moment.')); }, 15000);
        })]);
    }
    // registers this device with the server (re-subscribes if the server key changed)
    // fresh = true (button pressed): replace this device's registration, in case the old one expired
    function subscribe(fresh) {
        var key = keyBytes(pushKey);
        return swReady().then(function (reg) {
            return reg.pushManager.getSubscription().then(function (sub) {
                if (sub && (fresh || !sameKey(sub.options && sub.options.applicationServerKey, key))) {
                    var old = sub.endpoint;
                    return sub.unsubscribe().then(function () { return post('/unsubscribe', { endpoint: old }).catch(function () {}); }).then(function () { return null; });
                }
                return sub;
            }).then(function (sub) {
                return sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
            });
        }).then(function (sub) {
            return post('/subscribe', { subscription: JSON.stringify(sub) });
        });
    }
    function enable() {
        if (!pushSupported) return Promise.reject(new Error('unsupported'));
        return Promise.resolve(Notification.requestPermission()).then(function (p) {
            if (p !== 'granted') throw new Error(p === 'denied' ? 'denied' : 'dismissed');
            return subscribe(true);
        });
    }
    function pushHelp(which) {
        if (!pgate) return;
        pgate.querySelectorAll('[data-push-help]').forEach(function (el) { el.hidden = el.getAttribute('data-push-help') !== which; });
        var btn = pgate.querySelector('[data-push-enable]');
        if (btn) btn.hidden = which === 'unsupported';
    }
    function pushStatus(text) {
        var el = pgate && pgate.querySelector('[data-push-status]');
        if (el) el.textContent = text || '';
    }
    function showPushGate() {
        if (!pgate || (gate && !gate.hidden)) return; // the install screen comes first
        pgate.hidden = false;
        document.body.classList.add('gated');
    }
    function hidePushGate() {
        if (!pgate) return;
        pgate.hidden = true;
        if (!gate || gate.hidden) document.body.classList.remove('gated');
    }

    var mustPush = document.body.getAttribute('data-require-push') === '1';
    var later = false;
    try { later = sessionStorage.getItem('crewPushLater') === '1'; } catch (e) { /* private mode */ }
    if (!pushSupported) {
        if (mustPush && !later) { pushHelp('unsupported'); showPushGate(); }
    } else if (Notification.permission === 'granted') {
        // already allowed: make sure the server knows this device (once per session)
        var synced = false;
        try { synced = sessionStorage.getItem('crewPushSynced') === '1'; } catch (e) { /* ignore */ }
        if (!synced) {
            subscribe().then(function () { try { sessionStorage.setItem('crewPushSynced', '1'); } catch (e) { /* ignore */ } })
                .catch(function (err) { if (mustPush) { pushStatus(err.message); showPushGate(); } });
        }
    } else if (mustPush) {
        if (Notification.permission === 'denied') pushHelp('denied');
        showPushGate();
    }

    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-push-later]')) {
            try { sessionStorage.setItem('crewPushLater', '1'); } catch (err) { /* ignore */ }
            hidePushGate();
            return;
        }
        var b = e.target.closest('[data-push-enable]');
        if (!b) return;
        var test = b.hasAttribute('data-push-test');
        pushStatus('Choose "Allow" when your phone asks…');
        b.disabled = true;
        enable().then(function () {
            try { sessionStorage.setItem('crewPushSynced', '1'); } catch (err) { /* ignore */ }
            pushStatus('');
            hidePushGate();
            if (test) return post('/test', {}).then(function (j) { window.alert(j.message); });
        }).catch(function (err) {
            var msg = err.message === 'denied' ? 'Notifications are blocked for Crew. Turn them on in the phone settings (steps below), then try again.'
                : err.message === 'dismissed' ? 'Please choose "Allow" to continue.'
                : err.message === 'unsupported' ? 'This phone or browser cannot receive notifications.'
                : /Registration failed|push service|AbortError/i.test(err.message + ' ' + err.name)
                    ? 'The phone could not register for notifications. Check the internet connection and try again. On Android use Google Chrome; on iPhone open Crew from the home screen.'
                    : err.message;
            if (err.message === 'denied') pushHelp('denied');
            if (pgate && !pgate.hidden) pushStatus(msg); else window.alert(msg);
        }).finally(function () { b.disabled = false; });
    });
})();
