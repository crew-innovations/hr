/*
 * Live selfie capture + face descriptor (face-api, self-hosted).
 * Used by the profile enrolment and the attendance sign-in.
 *
 *   CrewCamera.capture({ needFace: true }) -> Promise<{ dataUrl, descriptor|null }>
 *
 * The descriptor (128 numbers) is compared with the enrolled face on the
 * server; the photo itself is stored for HR's audit.
 */
(function () {
    'use strict';

    const base = (document.querySelector('meta[name="asset-base"]') || {}).content || '/assets';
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
            })();
            modelsReady.catch(() => { modelsReady = null; });
        }
        return modelsReady;
    }

    function detectorOptions() {
        return new window.faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.5 });
    }

    function buildModal() {
        const wrap = document.createElement('div');
        wrap.className = 'cam-overlay';
        wrap.innerHTML =
            '<div class="cam-sheet" role="dialog" aria-modal="true" aria-label="Take a selfie">' +
            '  <div class="cam-head"><strong>Live selfie</strong><button type="button" class="cam-close" aria-label="Close">&times;</button></div>' +
            '  <div class="cam-stage"><video playsinline autoplay muted></video><div class="cam-ring"></div><img class="cam-shot" alt="" hidden></div>' +
            '  <div class="cam-status">Starting camera…</div>' +
            '  <div class="cam-actions"><button type="button" class="btn cam-retake" hidden>Retake</button><button type="button" class="btn btn-primary cam-take" disabled>Take photo</button></div>' +
            '</div>';
        document.body.appendChild(wrap);
        return wrap;
    }

    function capture(opts) {
        const needFace = !opts || opts.needFace !== false;
        return new Promise((resolve, reject) => {
            const modal = buildModal();
            const video = modal.querySelector('video');
            const status = modal.querySelector('.cam-status');
            const takeBtn = modal.querySelector('.cam-take');
            const retakeBtn = modal.querySelector('.cam-retake');
            const shot = modal.querySelector('.cam-shot');
            const ring = modal.querySelector('.cam-ring');
            let stream = null;
            let loopTimer = null;
            let result = null;
            let closed = false;

            const cleanup = () => {
                closed = true;
                clearTimeout(loopTimer);
                if (stream) stream.getTracks().forEach((t) => t.stop());
                modal.remove();
            };
            const fail = (msg) => { cleanup(); reject(new Error(msg)); };
            modal.querySelector('.cam-close').addEventListener('click', () => fail('cancelled'));

            const setStatus = (text, tone) => { status.textContent = text; status.dataset.tone = tone || ''; };

            async function start() {
                if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                    return fail('This browser cannot open the camera. Use Chrome or Safari on your phone or laptop (HTTPS required).');
                }
                try {
                    stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 480 } }, audio: false });
                } catch (e) {
                    return fail('Camera permission was denied. Allow camera access for this site and try again.');
                }
                video.srcObject = stream;
                await new Promise((r) => { if (video.readyState >= 2) r(); else video.onloadeddata = () => r(); });
                if (needFace) {
                    setStatus('Loading face recognition…');
                    try { await loadModels(); } catch (e) { return fail(e.message); }
                    if (closed) return;
                    setStatus('Look straight at the camera', '');
                    loop();
                } else {
                    setStatus('Look at the camera and take the photo');
                    takeBtn.disabled = false;
                }
            }

            async function loop() {
                if (closed || result) return;
                try {
                    const det = await window.faceapi.detectSingleFace(video, detectorOptions());
                    const ok = det && det.score > 0.6;
                    ring.dataset.ok = ok ? '1' : '0';
                    takeBtn.disabled = !ok;
                    setStatus(ok ? 'Face detected — tap “Take photo”' : 'No face detected — move closer, good light, no mask', ok ? 'ok' : 'warn');
                } catch (e) { /* keep trying */ }
                loopTimer = setTimeout(loop, 350);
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

            takeBtn.addEventListener('click', async () => {
                if (result) {
                    cleanup();
                    return resolve(result);
                }
                takeBtn.disabled = true;
                const canvas = snapshot();
                let descriptor = null;
                if (needFace) {
                    setStatus('Checking your face…');
                    const all = await window.faceapi.detectAllFaces(canvas, detectorOptions()).withFaceLandmarks(true).withFaceDescriptors();
                    if (all.length !== 1 || all[0].detection.score < 0.6) {
                        setStatus(all.length > 1 ? 'Only you should be in the photo. Try again.' : 'Face not clear. Try again in better light.', 'warn');
                        takeBtn.disabled = false;
                        return;
                    }
                    descriptor = Array.from(all[0].descriptor).map((v) => Math.round(v * 1e6) / 1e6);
                }
                result = { dataUrl: canvas.toDataURL('image/jpeg', 0.85), descriptor };
                shot.src = result.dataUrl;
                shot.hidden = false;
                video.hidden = true;
                ring.hidden = true;
                clearTimeout(loopTimer);
                setStatus('Photo taken', 'ok');
                takeBtn.textContent = 'Use this photo';
                takeBtn.disabled = false;
                retakeBtn.hidden = false;
            });
            retakeBtn.addEventListener('click', () => {
                result = null;
                shot.hidden = true;
                video.hidden = false;
                ring.hidden = false;
                retakeBtn.hidden = true;
                takeBtn.textContent = 'Take photo';
                if (needFace) loop(); else takeBtn.disabled = false;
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
            const r = await capture({ needFace: true });
            const form = btn.closest('form');
            form.querySelector('[name="selfie"]').value = r.dataUrl;
            form.querySelector('[name="face_descriptor"]').value = JSON.stringify(r.descriptor);
            const preview = document.getElementById(btn.dataset.enrollSelfie);
            if (preview) { preview.src = r.dataUrl; preview.hidden = false; }
            btn.textContent = 'Retake selfie';
        } catch (err) {
            if (err.message !== 'cancelled') alert(err.message);
        }
    });

    // ---- Attendance sign-in / sign-out -----------------------------------------
    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-punch]');
        if (!btn || btn.disabled) return;
        e.preventDefault();
        const needFace = btn.dataset.needFace === '1';
        const out = document.getElementById('punch-result');
        try {
            const r = await capture({ needFace });
            btn.disabled = true;
            const body = new FormData();
            body.append('type', btn.dataset.punch);
            body.append('selfie', r.dataUrl);
            if (r.descriptor) body.append('face_descriptor', JSON.stringify(r.descriptor));
            body.append('_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
            const res = await fetch(btn.dataset.url, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(json.message || 'Sign-in failed. Please try again.');
            if (out) { out.className = 'alert alert-success'; out.textContent = json.message; out.hidden = false; }
            setTimeout(() => window.location.reload(), 1800);
        } catch (err) {
            if (err.message === 'cancelled') return;
            if (out) { out.className = 'alert alert-error'; out.textContent = err.message; out.hidden = false; }
            btn.disabled = false;
        }
    });

    // warm up models on the sign-in screen so the camera is quick
    if (document.querySelector('[data-punch][data-need-face="1"]:not([disabled])') && 'requestIdleCallback' in window) {
        requestIdleCallback(() => loadModels().catch(() => {}));
    }
})();
