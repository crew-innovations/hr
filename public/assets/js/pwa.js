/* Registers the service worker so the portal can be installed as an app. */
(function () {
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
