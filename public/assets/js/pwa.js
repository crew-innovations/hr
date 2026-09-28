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
})();
