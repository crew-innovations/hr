/*
 * Live selfie capture + face descriptor (face-api, self-hosted).
 * Used by the profile enrolment and the attendance sign-in.
 *
 *   CrewCamera.capture({ needFace, liveness, confirm })
 *     -> Promise<{ dataUrl, descriptor|null, liveness: bool|null, challenge }>
 *
 * Flow with a face check:
 *   1. find one face, well lit, centred and close enough;
 *   2. liveness: the person turns their head to a random side (a printed or
 *      on-screen photo cannot do this: its nose/eye geometry never changes);
 *   3. look straight again -> the photo is taken automatically and the face
 *      signature is averaged over 3 frames (they must agree with each other).
 * The descriptor (128 numbers) is compared with the enrolled face on the
 * server; the photo is stored for HR's audit.
 */
(function () {
    'use strict';

    const base = (document.querySelector('meta[name="asset-base"]') || {}).content || '/assets';
    const TURN_RATIO = 0.14;       // |nose offset| / eye distance that counts as a head turn
    const STRAIGHT_RATIO = 0.10;   // ... and as looking straight
    const FALLBACK_MS = 15000;     // offer a manual photo if the head turn is not detected
    const FRAMES = 3;              // frames averaged for the face signature
    const FRAME_AGREEMENT = 0.42;  // max distance between those frames
    let modelsReady = null;

    function loadScript(src) {
        return new Promise((resolve, reject) => {
            if (window.faceapi) return resolve();
            const s = document.createElement('script');
            s.src = src;
            s.onload = () => resolve();
            s.onerror = () => reject(new Error('Could not load face recognition. Check your connection.'));
            document.head.appendChild(s);
        });
    }

    async function loadModels() {
        if (!modelsReady) {
            modelsReady = (async () => {
                await loadScript(base + '/vendor/face-api/face-api.js');
                const fa = window.faceapi;
                let ok = false;
                try { ok = await fa.tf.setBackend('webgl'); } catch (e) { ok = false; }
                if (!ok) { await fa.tf.setBackend('cpu'); }
                await fa.tf.ready();
                const url = base + '/vendor/face-api/model';
                await Promise.all([
                    fa.nets.tinyFaceDetector.loadFromUri(url),
                    fa.nets.faceLandmark68TinyNet.loadFromUri(url),
                    fa.nets.faceRecognitionNet.loadFromUri(url),
                ]);
                // warm-up: the first run compiles the GPU programs; do it now, not while the user waits
                try {
                    const c = document.createElement('canvas');
                    c.width = 160; c.height = 160;
                    c.getContext('2d').fillRect(0, 0, 160, 160);
                    await fa.detectSingleFace(c, new fa.TinyFaceDetectorOptions({ inputSize: 224 }));
                    await fa.nets.faceLandmark68TinyNet.detectLandmarks(c);
                    await fa.nets.faceRecognitionNet.computeFaceDescriptor(c);
                } catch (e) { /* warm-up is optional */ }
            })();
            modelsReady.catch(() => { modelsReady = null; });
        }
        return modelsReady;
    }

    /** fast: live preview loop (224 px); otherwise: the captured frames (416 px, more precise). */
    function detectorOptions(fast) {
        return new window.faceapi.TinyFaceDetectorOptions({ inputSize: fast ? 224 : 416, scoreThreshold: 0.5 });
    }

    function euclid(a, b) {
        let s = 0;
        for (let i = 0; i < a.length; i++) { const d = a[i] - b[i]; s += d * d; }
        return Math.sqrt(s);
    }

    /** yaw > 0: the person turned to THEIR left (nose moves to +x in the raw, un-mirrored frame). */
    function yawOf(landmarks) {
        const p = landmarks.positions;
        const eyeA = p[36], eyeB = p[45], nose = p[30];
        const dist = Math.abs(eyeB.x - eyeA.x) || 1;
        return (nose.x - (eyeA.x + eyeB.x) / 2) / dist;
    }

    function buildModal(title) {
        const wrap = document.createElement('div');
        wrap.className = 'cam-overlay';
        wrap.innerHTML =
            '<div class="cam-sheet" role="dialog" aria-modal="true" aria-label="Take a selfie">' +
            '  <div class="cam-head"><strong></strong><button type="button" class="cam-close" aria-label="Close">&times;</button></div>' +
            '  <div class="cam-stage"><video playsinline autoplay muted></video><div class="cam-ring"></div><div class="cam-arrow" hidden></div><img class="cam-shot" alt="" hidden></div>' +
            '  <div class="cam-steps" hidden><span></span><span></span><span></span></div>' +
            '  <div class="cam-status" aria-live="polite">Starting camera…</div>' +
            '  <div class="cam-actions"><button type="button" class="btn cam-retake" hidden>Retake</button><button type="button" class="btn btn-primary cam-take" hidden disabled>Take photo</button></div>' +
            '</div>';
        wrap.querySelector('.cam-head strong').textContent = title;
        document.body.appendChild(wrap);
        return wrap;
    }

    function capture(opts) {
        opts = opts || {};
        const needFace = opts.needFace !== false;
        const liveness = needFace && opts.liveness !== false;
        const confirm = !!opts.confirm;
        const challenge = Math.random() < 0.5 ? 'left' : 'right';
        const frames = opts.frames || FRAMES;

        return new Promise((resolve, reject) => {
            const modal = buildModal(opts.title || 'Live selfie');
            const video = modal.querySelector('video');
            const status = modal.querySelector('.cam-status');
            const takeBtn = modal.querySelector('.cam-take');
            const retakeBtn = modal.querySelector('.cam-retake');
            const shot = modal.querySelector('.cam-shot');
            const ring = modal.querySelector('.cam-ring');
            const arrow = modal.querySelector('.cam-arrow');
            const steps = modal.querySelectorAll('.cam-steps span');
            let stream = null;
            let loopTimer = null;
            let fallbackTimer = null;
            let result = null;
            let closed = false;
            let busy = false;
            let state = 'find';          // find -> turn -> straight -> capturing -> done
            let passed = false;          // liveness passed
            let straightFrames = 0;
            let missed = 0;              // frames without a face (for coaching tips)

            const cleanup = () => {
                closed = true;
                clearTimeout(loopTimer);
                clearTimeout(fallbackTimer);
                if (stream) stream.getTracks().forEach((t) => t.stop());
                modal.remove();
            };
            const fail = (msg) => { cleanup(); reject(new Error(msg)); };
            modal.querySelector('.cam-close').addEventListener('click', () => fail('cancelled'));

            const setStatus = (text, tone) => { status.textContent = text; status.dataset.tone = tone || ''; };
            const step = (n) => steps.forEach((s, i) => { s.dataset.done = i < n ? '1' : '0'; });
            const showArrow = (dir) => {
                if (!dir) { arrow.hidden = true; return; }
                // the preview is mirrored, so "your left" is on the left of the screen
                arrow.className = 'cam-arrow ' + dir;
                arrow.textContent = dir === 'left' ? '←' : '→';
                arrow.hidden = false;
            };

            async function start() {
                const modelsLoading = needFace ? loadModels() : null; // in parallel with the camera
                if (modelsLoading) modelsLoading.catch(() => {});
                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    return fail('This browser cannot open the camera. Use Chrome or Safari on your phone or laptop (HTTPS required).');
                }
                try {
                    stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }, audio: false });
                } catch (e) {
                    return fail('Camera permission was denied. Allow camera access for this site and try again.');
                }
                video.srcObject = stream;
                // some phones (iPhone) only deliver frames after an explicit play()
                try { await video.play(); } catch (e) { /* autoplay attribute still applies */ }
                const started = await Promise.race([
                    new Promise((r) => { if (video.readyState >= 2 && video.videoWidth) r(true); else { video.onloadeddata = () => r(true); video.onplaying = () => r(true); } }),
                    new Promise((r) => setTimeout(() => r(false), 10000)),
                ]);
                if (closed) return;
                if (!started || !video.videoWidth) {
                    return fail('The camera did not start. Close other apps using the camera, then reload this page and try again. On iPhone use Safari; on Android use Chrome.');
                }
                if (!needFace) {
                    setStatus('Look at the camera and take the photo');
                    takeBtn.hidden = false;
                    takeBtn.disabled = false;
                    return;
                }
                setStatus('Getting face recognition ready… (only slow the very first time)');
                try {
                    await Promise.race([modelsLoading, new Promise((_, rej) => setTimeout(() => rej(new Error('Face recognition is taking too long to load. Check your internet connection (Wi-Fi is faster) and try again.')), 90000))]);
                } catch (e) { return fail(e.message); }
                if (closed) return;
                modal.querySelector('.cam-steps').hidden = false;
                step(0);
                setStatus('Look straight at the camera', '');
                loop();
            }

            function brightness(box) {
                const c = document.createElement('canvas');
                c.width = 24; c.height = 24;
                const ctx = c.getContext('2d', { willReadFrequently: true });
                ctx.drawImage(video, Math.max(0, box.x), Math.max(0, box.y), Math.max(1, box.width), Math.max(1, box.height), 0, 0, 24, 24);
                const d = ctx.getImageData(0, 0, 24, 24).data;
                let sum = 0;
                for (let i = 0; i < d.length; i += 4) sum += 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
                return sum / (d.length / 4);
            }

            /** null when the framing is good, otherwise what to fix */
            function framingProblem(det) {
                const box = det.detection.box;
                const vw = video.videoWidth || 640, vh = video.videoHeight || 480;
                const size = box.width / vw;
                const cx = (box.x + box.width / 2) / vw, cy = (box.y + box.height / 2) / vh;
                if (det.detection.score < 0.6) return 'Face not clear — hold still, good light, no mask';
                if (size < 0.2) return 'Move a little closer';
                if (size > 0.8) return 'Move back a little';
                if (Math.abs(cx - 0.5) > 0.2 || Math.abs(cy - 0.5) > 0.25) return 'Keep your face inside the oval';
                const light = brightness(box);
                if (light < 55) return 'Too dark — face a light or window';
                if (light > 235) return 'Too bright — avoid direct light behind the camera';
                return null;
            }

            function armFallback() {
                if (fallbackTimer || !liveness) return;
                fallbackTimer = setTimeout(() => {
                    if (closed || result || state === 'capturing') return;
                    if (opts.strict) {
                        // the head turn is mandatory: keep coaching instead of offering a plain photo
                        setStatus('Turn your head slowly to your ' + challenge.toUpperCase() + ' and back — keep your whole face in view', 'warn');
                        return;
                    }
                    takeBtn.hidden = false;
                    takeBtn.disabled = false;
                    takeBtn.textContent = 'Take photo without head turn';
                }, FALLBACK_MS);
            }

            async function loop() {
                if (closed || result || state === 'capturing') return;
                try {
                    const det = await window.faceapi.detectSingleFace(video, detectorOptions(true)).withFaceLandmarks(true);
                    if (closed || result || state === 'capturing') return;
                    if (!det) {
                        ring.dataset.ok = '0';
                        straightFrames = 0;
                        missed++;
                        if (state !== 'turn') {
                            setStatus(missed > 60
                                ? 'Still no face found. Wipe the camera lens, face a window or light, hold the phone at eye level, remove mask/sunglasses.'
                                : 'No face found — look at the camera in good light', 'warn');
                        }
                    } else {
                        missed = 0;
                        armFallback();
                        const problem = framingProblem(det);
                        const yaw = yawOf(det.landmarks);
                        ring.dataset.ok = problem ? '0' : '1';
                        if (state === 'find') {
                            if (problem) { setStatus(problem, 'warn'); straightFrames = 0; }
                            else if (Math.abs(yaw) > STRAIGHT_RATIO) { setStatus('Look straight at the camera', 'warn'); straightFrames = 0; }
                            else if (++straightFrames >= 2) {
                                step(1);
                                if (liveness) {
                                    state = 'turn';
                                    showArrow(challenge);
                                    setStatus('Now slowly turn your head to your ' + challenge.toUpperCase(), 'ok');
                                } else {
                                    state = 'straight';
                                }
                            }
                        } else if (state === 'turn') {
                            const wanted = challenge === 'left' ? 1 : -1;
                            if (yaw * wanted > TURN_RATIO) {
                                passed = true;
                                state = 'straight';
                                straightFrames = 0;
                                showArrow(null);
                                step(2);
                                setStatus('Good — now look straight at the camera', 'ok');
                            } else if (yaw * wanted < -TURN_RATIO) {
                                setStatus('Other way — turn to your ' + challenge.toUpperCase(), 'warn');
                            }
                        } else if (state === 'straight') {
                            if (problem) { setStatus(problem, 'warn'); straightFrames = 0; }
                            else if (Math.abs(yaw) > STRAIGHT_RATIO) { setStatus('Look straight at the camera', 'warn'); straightFrames = 0; }
                            else if (++straightFrames >= 2) {
                                await takeFrames();
                                return;
                            }
                        }
                    }
                } catch (e) { /* keep trying */ }
                loopTimer = setTimeout(loop, 60);
            }

            function snapshot() {
                const w = video.videoWidth, h = video.videoHeight;
                const scale = Math.min(1, 640 / w);
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(w * scale);
                canvas.height = Math.round(h * scale);
                canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                return canvas;
            }

            const wait = (ms) => new Promise((r) => setTimeout(r, ms));

            /** Takes FRAMES photos, checks they show the same single face, averages the signature. */
            async function takeFrames() {
                if (busy) return;
                busy = true;
                state = 'capturing';
                takeBtn.disabled = true;
                setStatus('Hold still…', 'ok');
                const canvases = [];
                const descriptors = [];
                let error = null;
                let multiple = false;
                for (let i = 0; i < frames && !closed; i++) {
                    const canvas = snapshot();
                    const all = await window.faceapi.detectAllFaces(canvas, detectorOptions()).withFaceLandmarks(true).withFaceDescriptors();
                    if (all.length > 1) { multiple = true; break; }
                    // only clear, frontal frames are used (a blink or head movement just skips that frame)
                    if (all.length === 1 && all[0].detection.score >= 0.6 && Math.abs(yawOf(all[0].landmarks)) <= STRAIGHT_RATIO * 1.5) {
                        canvases.push(canvas);
                        descriptors.push(Array.from(all[0].descriptor));
                    }
                    if (i < frames - 1) await wait(120);
                }
                if (closed) return;
                // keep the largest group of frames that agree with each other (around the most central frame)
                const need = Math.max(2, Math.ceil(frames / 2));
                let keep = [];
                if (multiple) {
                    error = 'Only you should be in the photo.';
                } else if (descriptors.length >= need) {
                    let best = 0, bestSum = Infinity;
                    descriptors.forEach((d, i) => { const sum = descriptors.reduce((acc, e) => acc + euclid(d, e), 0); if (sum < bestSum) { bestSum = sum; best = i; } });
                    keep = descriptors.map((d, i) => i).filter((i) => euclid(descriptors[i], descriptors[best]) <= FRAME_AGREEMENT);
                }
                if (!error && keep.length < need) {
                    error = descriptors.length < need ? 'Face not clear — look straight at the camera in good light.' : 'Hold still while the photo is taken.';
                }
                busy = false;
                if (error) {
                    state = 'straight';
                    straightFrames = 0;
                    setStatus(error + ' Trying again…', 'warn');
                    loopTimer = setTimeout(loop, 400);
                    return;
                }
                const used = keep.map((i) => descriptors[i]);
                const avg = used[0].map((_, k) => used.reduce((sum, d) => sum + d[k], 0) / used.length);
                const picked = canvases[keep[Math.floor(keep.length / 2)]];
                finish({
                    dataUrl: picked.toDataURL('image/jpeg', 0.85),
                    descriptor: avg.map((v) => Math.round(v * 1e6) / 1e6),
                    liveness: liveness ? passed : null,
                    challenge: liveness ? challenge : null,
                });
            }

            function finish(r) {
                step(3);
                clearTimeout(fallbackTimer);
                if (!confirm) {
                    setStatus('Photo taken ✓', 'ok');
                    result = r;
                    setTimeout(() => { cleanup(); resolve(r); }, 250);
                    return;
                }
                result = r;
                shot.src = r.dataUrl;
                shot.hidden = false;
                video.hidden = true;
                ring.hidden = true;
                showArrow(null);
                setStatus('Photo taken', 'ok');
                takeBtn.hidden = false;
                takeBtn.textContent = 'Use this photo';
                takeBtn.disabled = false;
                retakeBtn.hidden = false;
            }

            takeBtn.addEventListener('click', async () => {
                if (result) { cleanup(); return resolve(result); }
                if (!needFace) {
                    return finish({ dataUrl: snapshot().toDataURL('image/jpeg', 0.85), descriptor: null, liveness: null, challenge: null });
                }
                // manual fallback when the head turn was not detected
                clearTimeout(loopTimer);
                showArrow(null);
                takeBtn.hidden = true;
                await takeFrames();
            });
            retakeBtn.addEventListener('click', () => {
                result = null;
                passed = false;
                state = 'find';
                straightFrames = 0;
                shot.hidden = true;
                video.hidden = false;
                ring.hidden = false;
                retakeBtn.hidden = true;
                takeBtn.hidden = true;
                takeBtn.textContent = 'Take photo';
                clearTimeout(fallbackTimer);
                fallbackTimer = null;
                if (needFace) { step(0); loop(); } else { takeBtn.hidden = false; takeBtn.disabled = false; }
            });

            start();
        });
    }

    window.CrewCamera = { capture, preload: loadModels };

    // ---- Profile enrolment: fills hidden fields --------------------------------
    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-enroll-selfie]');
        if (!btn) return;
        e.preventDefault();
        try {
            const r = await capture({ needFace: true, liveness: true, confirm: true, frames: 5, title: 'Profile selfie' });
            const form = btn.closest('form');
            form.querySelector('[name="selfie"]').value = r.dataUrl;
            form.querySelector('[name="face_descriptor"]').value = JSON.stringify(r.descriptor);
            const preview = document.getElementById(btn.dataset.enrollSelfie);
            if (preview) { preview.src = r.dataUrl; preview.hidden = false; }
            btn.textContent = 'Retake selfie';
            if (btn.dataset.autosubmit) { btn.disabled = true; btn.textContent = 'Saving…'; form.submit(); }
        } catch (err) {
            if (err.message !== 'cancelled') alert(err.message);
        }
    });

    // ---- Attendance sign-in / sign-out -----------------------------------------
    const setNonce = (n) => { if (n) document.querySelectorAll('[data-punch]').forEach((b) => { b.dataset.nonce = n; }); };

    // Where the phone is: watches GPS for a few seconds and keeps the most precise reading.
    // Stops early once the reading is at least as precise as the office area (e.g. ±20 m).
    const getLocation = (target = 30) => new Promise((resolve, reject) => {
        if (!navigator.geolocation) { reject(new Error('This phone cannot share its location. Please tell HR.')); return; }
        let best = null;
        let done = false;
        const finish = () => {
            if (done) return;
            done = true;
            navigator.geolocation.clearWatch(id);
            clearTimeout(timer);
            if (best) resolve(best); else reject(new Error('Could not find your location. Turn on Location / GPS, step near a window and try again.'));
        };
        const id = navigator.geolocation.watchPosition((p) => {
            const fix = { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy };
            if (!best || fix.accuracy < best.accuracy) best = fix;
            if (best.accuracy <= Math.max(10, target)) finish();
        }, (err) => {
            if (err.code === 1) {
                done = true;
                navigator.geolocation.clearWatch(id);
                clearTimeout(timer);
                reject(new Error('Location is blocked for the Crew app. Allow it and try again — Android: Settings → Apps → Crew (or Chrome) → Permissions → Location → Allow. iPhone: Settings → Privacy → Location Services → Safari Websites → While Using the App.'));
            }
        }, { enableHighAccuracy: true, maximumAge: 0, timeout: 15000 });
        const timer = setTimeout(finish, 10000);
    });

    // A reliable in-app Yes/Cancel dialog. An installed PWA (especially on iPhone) can silently
    // suppress the native window.confirm(), which made an early Sign-out do nothing at all — the
    // button looked dead. This always works. Resolves true = go ahead, false = cancel.
    function confirmDialog(message, okLabel) {
        return new Promise((resolve) => {
            let done = false;
            const finish = (val) => { if (done) return; done = true; try { document.removeEventListener('keydown', onKey); wrap.remove(); } catch (e2) {} resolve(val); };
            const wrap = document.createElement('div');
            wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-modal', 'true');
            wrap.style.cssText = 'position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(0,0,0,.55)';
            const box = document.createElement('div');
            box.style.cssText = 'max-width:380px;width:100%;background:#fff;color:#111;border-radius:14px;padding:22px;box-shadow:0 12px 44px rgba(0,0,0,.35);font:15px/1.55 system-ui,-apple-system,Segoe UI,Roboto,sans-serif';
            const p = document.createElement('p'); p.textContent = message || 'Are you sure?'; p.style.cssText = 'margin:0 0 18px';
            const row = document.createElement('div'); row.style.cssText = 'display:flex;gap:10px;justify-content:flex-end;flex-wrap:wrap';
            const cancel = document.createElement('button'); cancel.type = 'button'; cancel.textContent = 'Cancel';
            cancel.style.cssText = 'padding:11px 16px;border-radius:9px;border:1px solid #cbd5e1;background:#fff;color:#111;font-weight:600;cursor:pointer';
            const ok = document.createElement('button'); ok.type = 'button'; ok.textContent = okLabel || 'Continue';
            ok.style.cssText = 'padding:11px 16px;border-radius:9px;border:0;background:#dc2626;color:#fff;font-weight:600;cursor:pointer';
            cancel.addEventListener('click', () => finish(false));
            ok.addEventListener('click', () => finish(true));
            wrap.addEventListener('click', (ev) => { if (ev.target === wrap) finish(false); });
            const onKey = (ev) => { if (ev.key === 'Escape') finish(false); else if (ev.key === 'Enter') finish(true); };
            document.addEventListener('keydown', onKey);
            row.append(cancel, ok); box.append(p, row); wrap.append(box); document.body.appendChild(wrap); ok.focus();
        });
    }

    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-punch]');
        if (!btn || btn.disabled) return;
        e.preventDefault();
        // signing out before the office ends: confirm first (it may become Half Day Leave / Absent)
        if (btn.dataset.earlyBefore && Date.now() / 1000 < parseInt(btn.dataset.earlyBefore, 10)) {
            if (!(await confirmDialog(btn.dataset.earlyMsg, 'Sign out'))) return;
        }
        const needFace = btn.dataset.needFace === '1';
        const out = document.getElementById('punch-result');
        const isIn = btn.dataset.punch === 'in';
        try {
            let where = null;
            if (btn.dataset.needLocation === '1') {
                btn.disabled = true;
                if (out) { out.className = 'alert alert-info'; out.textContent = 'Checking you are at the office…'; out.hidden = false; }
                try { where = await getLocation(parseInt(btn.dataset.locationTarget || '30', 10)); } finally { btn.disabled = false; }
                if (out) out.hidden = true;
            }
            const r = await capture({ needFace, liveness: needFace, strict: btn.dataset.livenessRequired === '1', title: isIn ? 'Sign in' : 'Sign out' });
            btn.disabled = true;
            if (out) { out.className = 'alert alert-info'; out.textContent = isIn ? 'Signing in…' : 'Signing out…'; out.hidden = false; }
            const body = new FormData();
            body.append('type', btn.dataset.punch);
            body.append('selfie', r.dataUrl);
            if (r.descriptor) body.append('face_descriptor', JSON.stringify(r.descriptor));
            if (r.liveness !== null && r.liveness !== undefined) body.append('liveness', r.liveness ? '1' : '0');
            if (r.challenge) body.append('challenge', r.challenge);
            body.append('punch_nonce', btn.dataset.nonce || '');
            body.append('app_mode', window.crewIsInstalledApp && window.crewIsInstalledApp() ? '1' : '0');
            if (where) { body.append('lat', String(where.lat)); body.append('lng', String(where.lng)); body.append('accuracy', String(Math.round(where.accuracy))); }
            body.append('_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
            const res = await fetch(btn.dataset.url, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
            const json = await res.json().catch(() => ({}));
            setNonce(json.nonce);
            if (json.reload) { window.location.reload(); return; }
            // face not recognised: a distinct, clearly-labelled card (the employee is also pushed + emailed)
            if (!res.ok && json.code === 'face_rejected') {
                if (out) {
                    out.className = 'alert alert-error';
                    out.textContent = '🚫 Your face was rejected. ' + (json.message || 'We could not confirm it is you. Try again in good light.');
                    out.hidden = false;
                }
                btn.disabled = false;
                return;
            }
            if (!res.ok) throw new Error(json.message || 'That did not work. Please try again.');
            if (out) { out.className = 'alert alert-success'; out.textContent = json.message; out.hidden = false; }
            setTimeout(() => window.location.reload(), 1800);
        } catch (err) {
            if (err.message === 'cancelled') return;
            if (out) { out.className = 'alert alert-error'; out.textContent = err.message; out.hidden = false; }
            btn.disabled = false;
        }
    });

    // ---- Countdown until sign-in opens (e.g. 08:50) ----------------------------
    const opens = document.querySelector('[data-opens-in]');
    if (opens) {
        const until = Date.now() + parseInt(opens.dataset.opensIn, 10) * 1000;
        const label = opens.querySelector('[data-countdown]');
        const tick = () => {
            const left = Math.max(0, Math.round((until - Date.now()) / 1000));
            if (left <= 0) { window.location.reload(); return; }
            const h = Math.floor(left / 3600), m = Math.floor((left % 3600) / 60), s = left % 60;
            label.textContent = 'in ' + (h ? h + 'h ' : '') + (h || m ? m + 'm ' : '') + s + 's';
            setTimeout(tick, 1000);
        };
        tick();
    }

    // warm up models on the sign-in screen so the camera is quick
    if (document.querySelector('[data-punch][data-need-face="1"]:not([disabled]), [data-enroll-selfie]')) {
        const go = () => loadModels().catch(() => {});
        if (document.readyState === 'complete') setTimeout(go, 300); else window.addEventListener('load', () => setTimeout(go, 300));
    }
})();
