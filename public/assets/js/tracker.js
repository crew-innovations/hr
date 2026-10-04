/* Remote worker time tracker: entire-screen share, activity check (IdleDetector), random screenshots, heartbeats. */
(() => {
    'use strict';
    const root = document.getElementById('tracker');
    if (!root) return;
    const $ = (sel) => root.querySelector(sel);
    const csrf = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    const ui = {
        clock: $('[data-tracker-clock]'), state: $('[data-tracker-state]'), error: $('[data-tracker-error]'), message: $('[data-tracker-message]'),
        start: $('[data-tracker-start]'), activity: $('[data-tracker-activity]'), hint: $('[data-tracker-hint]'), running: $('[data-tracker-running]'),
        unsupported: $('[data-tracker-unsupported]'), last: $('[data-tracker-last]'), lastImg: $('[data-tracker-last-img]'), lastTime: $('[data-tracker-last-time]'),
        grid: document.querySelector('[data-tracker-grid]'), noShots: document.querySelector('[data-tracker-noshots]'),
    };
    const requireActivity = root.dataset.requireActivity === '1';
    let activeSeconds = parseInt(root.dataset.active || '0', 10);
    let session = null; // {token, shots_per_hour, idle_minutes, beat_seconds}
    let stream = null, track = null, video = null, idle = null, idleAbort = null;
    let state = 'active';
    let beatTimer = null, shotTimer = null, clockTimer = null, lastTick = 0;
    let localActivityAt = Date.now(); // last keyboard / mouse inside this tab
    let idleThresholdMs = 180000;
    ['mousemove', 'mousedown', 'keydown', 'wheel', 'scroll', 'touchstart'].forEach((ev) =>
        window.addEventListener(ev, () => { localActivityAt = Date.now(); }, { passive: true, capture: true }));

    const show = (el, text) => { if (!el) return; el.hidden = !text; if (text) el.textContent = text; };
    const fmt = (s) => Math.floor(s / 3600) + 'h ' + String(Math.floor((s % 3600) / 60)).padStart(2, '0') + 'm';
    const setState = (text, on) => { ui.state.textContent = text; ui.state.classList.toggle('on', !!on); };

    const supported = !!(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia) && !/Android|iPhone|iPad|Mobile/i.test(navigator.userAgent);
    const hasIdle = 'IdleDetector' in window;
    if (!supported || (requireActivity && !hasIdle)) {
        ui.unsupported.hidden = false;
        ui.start.disabled = true;
        ui.hint.hidden = true;
        return;
    }

    async function post(url, data, file) {
        const body = new FormData();
        body.append('_token', csrf());
        Object.entries(data || {}).forEach(([k, v]) => body.append(k, v));
        if (file) body.append('screenshot', file, 'screenshot.jpg');
        const res = await fetch(url, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
        let json = {};
        try { json = await res.json(); } catch (e) { json = { ok: false, message: 'Connection problem. Please check the internet.' }; }
        return json;
    }

    // ---- activity check (keyboard / mouse / screen lock, across the whole computer) ----
    async function idlePermission() {
        if (!hasIdle) return false;
        try {
            const p = await navigator.permissions.query({ name: 'idle-detection' });
            return p.state === 'granted';
        } catch (e) { return false; }
    }
    async function refreshActivityButton() {
        if (!hasIdle) return;
        const granted = await idlePermission();
        ui.activity.hidden = granted;
        if (!granted && requireActivity) ui.start.innerHTML = ui.start.innerHTML.replace('Start work', '2. Start work');
    }
    ui.activity.addEventListener('click', async () => {
        try {
            const r = await IdleDetector.requestPermission();
            if (r !== 'granted') { show(ui.error, 'The activity check was not allowed. Click the lock icon next to the address → Site settings → allow it, then reload.'); return; }
            ui.activity.hidden = true;
            show(ui.error, '');
        } catch (e) { show(ui.error, 'Could not ask for the activity check: ' + e.message); }
    });
    function computeState() {
        if (idle && idle.screenState === 'locked') return 'locked';
        const localActive = Date.now() - localActivityAt < idleThresholdMs;
        if (idle) return (idle.userState === 'active' || localActive) ? 'active' : 'idle';
        // no OS detector: fall back to this tab's keyboard / mouse only
        return localActive ? 'active' : 'idle';
    }
    async function startIdle(minutes) {
        idleThresholdMs = Math.max(60, minutes * 60) * 1000;
        if (!hasIdle || !(await idlePermission())) return false;
        idleAbort = new AbortController();
        idle = new IdleDetector();
        idle.addEventListener('change', () => { state = computeState(); paint(); });
        await idle.start({ threshold: idleThresholdMs, signal: idleAbort.signal });
        return true;
    }

    const inBreak = () => {
        if (!session || !session.break_from) return false;
        const now = Date.now();
        return now >= Date.parse(session.break_from) && now < Date.parse(session.break_to);
    };
    function paint() {
        if (!session) { setState('Not tracking', false); return; }
        if (inBreak()) { setState('Break — not tracking until ' + new Date(Date.parse(session.break_to)).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }), false); return; }
        setState(state === 'active' ? 'Tracking' : (state === 'locked' ? 'Paused — screen locked' : 'Paused — no activity'), state === 'active');
    }

    // ---- screenshots at random moments: one in each block of 60 / shots-per-hour minutes ----
    function scheduleShot() {
        clearTimeout(shotTimer);
        const block = 3600 / Math.max(1, session.shots_per_hour) * 1000;
        const now = Date.now();
        const blockStart = Math.floor(now / block) * block;
        let at = blockStart + Math.random() * block;
        if (at < now + 5000) at = blockStart + block + Math.random() * block; // this block's moment has passed: next block
        shotTimer = setTimeout(async () => { await takeShot(); if (session) scheduleShot(); }, at - now);
    }
    async function grab() {
        if (window.ImageCapture && track) {
            try { return await new ImageCapture(track).grabFrame(); } catch (e) { /* fall back to the video element */ }
        }
        if (!video) return null;
        return video;
    }
    async function takeShot() {
        if (!session || !track || track.readyState !== 'live' || inBreak()) return;
        const src = await grab();
        if (!src) return;
        const w = src.videoWidth || src.width, h = src.videoHeight || src.height;
        if (!w || !h) return;
        const scale = Math.min(1, 1600 / w);
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(w * scale); canvas.height = Math.round(h * scale);
        canvas.getContext('2d').drawImage(src, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((r) => canvas.toBlob(r, 'image/jpeg', 0.7));
        if (!blob) return;
        const res = await post(root.dataset.shotUrl, { token: session.token, activity: state }, blob);
        if (res.ok) {
            ui.last.hidden = false;
            ui.lastImg.src = URL.createObjectURL(blob);
            ui.lastTime.textContent = '(' + res.time + ')';
            if (ui.noShots) ui.noShots.hidden = true;
            if (ui.grid) {
                const fig = document.createElement('figure');
                fig.className = 'shot' + (state !== 'active' ? ' shot-idle' : '');
                fig.innerHTML = '<a target="_blank" rel="noopener"><img alt=""></a><figcaption></figcaption>';
                fig.querySelector('a').href = res.url; fig.querySelector('img').src = ui.lastImg.src;
                fig.querySelector('figcaption').textContent = res.time + (state !== 'active' ? ' · ' + state : '');
                ui.grid.prepend(fig);
            }
        }
    }

    // ---- heartbeat every minute ----
    async function beat() {
        if (!session) return;
        state = computeState();
        const res = await post(root.dataset.beatUrl, { token: session.token, state });
        if (res.today) activeSeconds = res.today.active_seconds;
        if (res.stop) end(res.reason || 'Tracking stopped.', false);
    }

    function tickClock() {
        const now = Date.now();
        if (session) state = computeState();
        if (session && state === 'active' && !inBreak() && lastTick) activeSeconds += Math.round((now - lastTick) / 1000);
        lastTick = now;
        if (session) paint();
        ui.clock.textContent = fmt(activeSeconds);
    }

    async function start() {
        show(ui.error, ''); show(ui.message, '');
        if (requireActivity && !(await idlePermission())) {
            show(ui.error, 'First click "Allow activity check".');
            ui.activity.hidden = false;
            return;
        }
        try {
            stream = await navigator.mediaDevices.getDisplayMedia({
                video: { displaySurface: 'monitor', frameRate: { ideal: 1, max: 5 } }, audio: false,
                monitorTypeSurfaces: 'include', selfBrowserSurface: 'exclude', surfaceSwitching: 'exclude',
            });
        } catch (e) {
            show(ui.error, 'Screen sharing was not allowed. Press Start work again, choose "Entire screen" and press Share.');
            return;
        }
        track = stream.getVideoTracks()[0];
        const surface = (track.getSettings && track.getSettings().displaySurface) || 'monitor';
        if (surface !== 'monitor') {
            stream.getTracks().forEach((t) => t.stop());
            show(ui.error, 'Please share your ENTIRE SCREEN (not a window or tab). Press Start work again and choose "Entire screen".');
            return;
        }
        video = document.createElement('video');
        video.muted = true; video.srcObject = stream;
        try { await video.play(); } catch (e) { /* ImageCapture is used where available */ }
        ui.start.disabled = true;
        const activityOn = requireActivity ? await startIdle(5) : await startIdle(5).catch(() => false);
        const res = await post(root.dataset.startUrl, { activity_check: activityOn ? '1' : '0' });
        if (!res.ok) {
            cleanup();
            ui.start.disabled = false;
            show(ui.error, res.message || 'Could not start.');
            return;
        }
        session = res;
        if (idle && res.idle_minutes !== 5) { idleAbort.abort(); await startIdle(res.idle_minutes); }
        track.addEventListener('ended', () => end('You stopped sharing the screen, so tracking stopped. Press Start work to continue.', true, 'share_stopped'));
        ui.start.hidden = true; ui.hint.hidden = true; if (ui.running) ui.running.hidden = false;
        show(ui.message, res.message);
        localActivityAt = Date.now();
        state = computeState();
        paint();
        lastTick = Date.now();
        clockTimer = setInterval(tickClock, 1000);
        beatTimer = setInterval(beat, (res.beat_seconds || 60) * 1000);
        // the first screenshot comes soon after starting, then randomly
        shotTimer = setTimeout(async () => { await takeShot(); if (session) scheduleShot(); }, 20000 + Math.random() * 60000);
    }

    function cleanup() {
        clearInterval(beatTimer); clearInterval(clockTimer); clearTimeout(shotTimer);
        if (idleAbort) idleAbort.abort();
        idle = null; idleAbort = null;
        if (stream) stream.getTracks().forEach((t) => t.stop());
        stream = null; track = null; video = null;
    }

    async function end(message, tellServer, reason) {
        const s = session;
        session = null;
        cleanup();
        if (tellServer && s) {
            const res = await post(root.dataset.stopUrl, { token: s.token, reason: reason || 'stopped' });
            if (res.today) activeSeconds = res.today.active_seconds;
        }
        ui.clock.textContent = fmt(activeSeconds);
        ui.start.hidden = false; ui.start.disabled = false; ui.hint.hidden = false; if (ui.running) ui.running.hidden = true;
        paint();
        show(ui.message, message);
    }

    ui.start.addEventListener('click', start);
    window.addEventListener('pagehide', () => {
        if (!session) return;
        const body = new FormData();
        body.append('_token', csrf()); body.append('token', session.token); body.append('reason', 'closed');
        navigator.sendBeacon(root.dataset.stopUrl, body);
    });
    window.addEventListener('beforeunload', (e) => { if (session) { e.preventDefault(); e.returnValue = ''; } });
    refreshActivityButton();
})();
