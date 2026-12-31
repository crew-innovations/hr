/* Crew HR — progressive enhancement. No dependencies, no inline scripts (CSP). */
(function () {
    'use strict';

    const $ = (sel, root = document) => root.querySelector(sel);
    const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
    const csrf = () => ($('meta[name="csrf-token"]') || {}).content || '';
    const store = {
        get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
        set(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* ignore */ } },
    };

    async function post(url, data) {
        const body = new FormData();
        Object.entries(data || {}).forEach(([k, v]) => {
            if (Array.isArray(v)) v.forEach((x) => body.append(k + '[]', x));
            else if (v !== undefined && v !== null) body.append(k, v);
        });
        body.append('_token', csrf());
        const res = await fetch(url, {
            method: 'POST', body, credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        });
        let json = {};
        try { json = await res.json(); } catch (e) { /* non-json */ }
        if (!res.ok) {
            const err = new Error(json.message || 'Request failed (' + res.status + ')');
            err.status = res.status;
            throw err;
        }
        return json;
    }

    function toast(message, type) {
        const el = document.createElement('div');
        el.className = 'alert alert-' + (type || 'success');
        el.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:100;max-width:420px;box-shadow:var(--shadow-lg)';
        el.textContent = message;
        document.body.appendChild(el);
        setTimeout(() => el.remove(), type === 'error' ? 7000 : 3500);
    }

    // ---- Sidebar -------------------------------------------------------
    if (store.get('sidebar') === 'collapsed' && window.innerWidth > 960) document.body.classList.add('sidebar-collapsed');
    document.addEventListener('click', (e) => {
        const t = e.target.closest('[data-action]');
        if (!t) return;
        const action = t.dataset.action;
        if (action === 'toggle-sidebar') {
            if (window.innerWidth <= 960) {
                document.body.classList.toggle('sidebar-open');
            } else {
                document.body.classList.toggle('sidebar-collapsed');
                store.set('sidebar', document.body.classList.contains('sidebar-collapsed') ? 'collapsed' : 'open');
            }
        } else if (action === 'close-sidebar') {
            document.body.classList.remove('sidebar-open');
        } else if (action === 'dismiss') {
            t.closest('.alert')?.remove();
        }
    });

    // ---- Dropdowns -------------------------------------------------------
    document.addEventListener('click', (e) => {
        const toggle = e.target.closest('[data-dropdown-toggle]');
        const open = $$('[data-dropdown].open');
        if (toggle) {
            const dd = toggle.closest('[data-dropdown]');
            open.forEach((d) => d !== dd && d.classList.remove('open'));
            dd.classList.toggle('open');
            e.stopPropagation();
            return;
        }
        if (!e.target.closest('.dropdown-menu')) open.forEach((d) => d.classList.remove('open'));
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            $$('[data-dropdown].open').forEach((d) => d.classList.remove('open'));
            closePopover();
        }
    });

    // ---- Confirmations ---------------------------------------------------
    document.addEventListener('submit', (e) => {
        const form = e.target;
        const msg = form.dataset.confirm || (e.submitter && e.submitter.dataset.confirm);
        if (msg && !window.confirm(msg)) {
            e.preventDefault();
            return;
        }
        const btn = e.submitter;
        if (btn && !btn.dataset.noDisable && !form.dataset.noDisable) {
            setTimeout(() => { btn.disabled = true; }, 0);
            setTimeout(() => { btn.disabled = false; }, 8000);
        }
    });

    // ---- Dialogs ---------------------------------------------------------
    document.addEventListener('click', (e) => {
        const opener = e.target.closest('[data-open-dialog]');
        if (opener) {
            const dlg = document.getElementById(opener.dataset.openDialog);
            if (dlg) {
                // pre-fill fields from data-fill-* attributes
                Object.entries(opener.dataset).forEach(([k, v]) => {
                    if (!k.startsWith('fill')) return;
                    const name = k.slice(4).replace(/^[A-Z]/, (c) => c.toLowerCase()).replace(/[A-Z]/g, (c) => '_' + c.toLowerCase());
                    const field = dlg.querySelector('[name="' + name + '"]');
                    if (field) field.value = v;
                    const text = dlg.querySelector('[data-text="' + name + '"]');
                    if (text) text.textContent = v;
                });
                if (opener.dataset.formAction && dlg.querySelector('form')) dlg.querySelector('form').action = opener.dataset.formAction;
                if (opener.dataset.checks) {
                    const checks = JSON.parse(opener.dataset.checks);
                    Object.keys(checks).forEach((n) => { const c = dlg.querySelector('input[type=checkbox][name="' + n + '"]'); if (c) c.checked = !!checks[n]; });
                }
                const rh = dlg.querySelector('#ap_reject_hint');
                if (rh) { rh.hidden = true; rh.textContent = ''; }
                dlg.showModal();
                const first = dlg.querySelector('input:not([type=hidden]),select,textarea');
                if (first) first.focus();
            }
        }
        if (e.target.closest('[data-close-dialog]')) e.target.closest('dialog')?.close();
    });

    // ---- Allowance approve: show how much is being rejected (approved < claimed) ----
    document.addEventListener('input', (e) => {
        if (!e.target || e.target.id !== 'ap_amount') return;
        const dlg = document.getElementById('approve-dialog');
        const hint = document.getElementById('ap_reject_hint');
        if (!dlg || !hint) return;
        const claimedMinor = parseInt(dlg.querySelector('input[name=claimed_minor]')?.value || '0', 10);
        const approved = parseFloat(String(e.target.value || '').replace(/[^0-9.]/g, ''));
        const approvedMinor = isNaN(approved) ? 0 : Math.round(approved * 100);
        const rejected = claimedMinor - approvedMinor;
        if (claimedMinor > 0 && rejected > 0) {
            hint.hidden = false;
            hint.textContent = 'Not approved: ' + (dlg.dataset.currency || '') + ' ' + (rejected / 100).toFixed(2) + ' — write the reason below.';
        } else {
            hint.hidden = true;
        }
    });

    // ---- Check all -------------------------------------------------------
    document.addEventListener('change', (e) => {
        const all = e.target.closest('[data-check-all]');
        if (all) {
            $$('input[type=checkbox][name="' + all.dataset.checkAll + '"]').forEach((c) => { if (!c.disabled) c.checked = all.checked; });
            updateSelectedCount(all.dataset.checkAll);
        } else if (e.target.matches('input[type=checkbox]')) {
            updateSelectedCount(e.target.name);
        }
        if (e.target.matches('[data-autosubmit]')) e.target.form.submit();
        if (e.target.matches('[data-reload-param]') && e.target.value) {
            const u = new URL(location.href); u.searchParams.set(e.target.dataset.reloadParam, e.target.value); location.href = u.toString();
        }
    });
    function updateSelectedCount(name) {
        const n = $$('input[type=checkbox][name="' + name + '"]:checked').length;
        $$('[data-selected-count="' + name + '"]').forEach((el) => { el.textContent = n; });
        $$('[data-requires-selection="' + name + '"]').forEach((el) => { el.disabled = n === 0; });
    }

    // ---- Show/hide dependent fields ----------------------------------------
    function syncDependents() {
        $$('[data-show-when]').forEach((el) => {
            const [field, values] = el.dataset.showWhen.split('=');
            // look only inside the same form/dialog: other forms on the page may use the same field name
            const scope = el.closest('form') || el.closest('dialog') || document;
            const input = scope.querySelector('[name="' + field + '"]:checked') || scope.querySelector('[name="' + field + '"]');
            if (!input) return;
            const val = input.type === 'checkbox' ? (input.checked ? '1' : '0') : input.value;
            el.classList.toggle('hidden', !values.split(',').includes(val));
        });
    }
    // ---- CNIC front / back: preview the chosen photo; camera and gallery replace each other ----
    document.addEventListener('change', (e) => {
        if (!e.target.matches('[data-cnic-input]')) return;
        const side = e.target.closest('[data-cnic-side]');
        const file = e.target.files && e.target.files[0];
        side.querySelectorAll('[data-cnic-input]').forEach((other) => { if (other !== e.target) other.value = ''; });
        const img = side.querySelector('[data-cnic-preview]');
        if (file && /^image\//.test(file.type)) { img.src = URL.createObjectURL(file); img.hidden = false; } else { img.hidden = true; }
        side.querySelector('[data-cnic-done]').hidden = !file;
        side.classList.toggle('done', !!file);
    });

    // ---- Salary form: a Correction starts when the current salary started ----
    document.addEventListener('change', (e) => {
        if (!e.target.matches('select[name="change_type"]')) return;
        const date = e.target.form && e.target.form.querySelector('[data-date-for-type]');
        if (!date) return;
        const map = JSON.parse(date.dataset.dateForType);
        const known = Object.values(map);
        // only move the date if the user has not typed their own
        if (!date.value || known.includes(date.value)) date.value = map[e.target.value] || map.default;
    });

    // ---- Allowance rows in salary forms --------------------------------
    document.addEventListener('change', (e) => {
        const row = e.target.closest('[data-allowance-row]');
        if (row && e.target.matches('[data-allowance-toggle]')) row.classList.toggle('on', e.target.checked);
    });
    document.addEventListener('input', (e) => {
        const row = e.target.closest('[data-allowance-row]');
        if (!row || e.target.tagName !== 'INPUT' || e.target.type !== 'text') return;
        const box = row.querySelector('[data-allowance-toggle]');
        if (box && e.target.value.trim() !== '' && !box.checked) { box.checked = true; row.classList.add('on'); }
    });
    document.addEventListener('change', syncDependents);
    syncDependents();

    // ---- Password visibility ---------------------------------------------
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-toggle-password]');
        if (!btn) return;
        const input = document.getElementById(btn.dataset.togglePassword);
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        const use = btn.querySelector('use');
        if (use) use.setAttribute('href', show ? '#i-eye-off' : '#i-eye');
    });

    // ---- Chart tooltips -----------------------------------------------------
    let tip;
    document.addEventListener('mousemove', (e) => {
        const mark = e.target.closest && e.target.closest('[data-tip]');
        if (!mark || !mark.closest('.svg-chart')) { if (tip) tip.hidden = true; return; }
        if (!tip) { tip = document.createElement('div'); tip.className = 'chart-tip'; document.body.appendChild(tip); }
        tip.textContent = mark.dataset.tip;
        tip.hidden = false;
        const x = Math.min(e.clientX + 14, window.innerWidth - tip.offsetWidth - 10);
        tip.style.left = x + 'px';
        tip.style.top = (e.clientY + 14) + 'px';
    });

    // ---- Attendance grid popover -------------------------------------------
    let pop = null;
    function closePopover() { if (pop) { pop.remove(); pop = null; } }
    const grid = $('[data-attendance-grid]');
    if (grid) {
        const cfg = JSON.parse($('#attendance-config').textContent);
        grid.addEventListener('click', (e) => {
            const cell = e.target.closest('button.cell');
            if (!cell || cell.disabled) return;
            e.stopPropagation();
            openPopover(cell, cfg);
        });
        document.addEventListener('click', (e) => { if (pop && !pop.contains(e.target)) closePopover(); });
    }

    function openPopover(cell, cfg) {
        closePopover();
        const current = cell.dataset.status || '';
        pop = document.createElement('div');
        pop.className = 'att-pop';
        pop.innerHTML = '<h4></h4><div class="muted"></div><div class="opts"></div>' +
            '<div class="lt hidden"><label>Leave type</label><select></select></div>' +
            '<div class="row"><input type="text" placeholder="Remarks (optional)" maxlength="255"></div>' +
            '<div class="row" style="justify-content:space-between"><button type="button" class="btn btn-sm btn-ghost clear">Clear</button><button type="button" class="btn btn-sm btn-primary save">Save</button></div>' +
            '<div class="help hint"></div>';
        pop.querySelector('h4').textContent = cell.dataset.name;
        pop.querySelector('.muted').textContent = cell.dataset.dateLabel;
        const opts = pop.querySelector('.opts');
        let selected = current;
        Object.entries(cfg.statuses).forEach(([status, meta]) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.dataset.status = status;
            b.title = meta.hint;
            b.innerHTML = '<span class="code code-' + meta.tone + '"></span><span></span>';
            b.firstChild.textContent = meta.code;
            b.lastChild.textContent = meta.short;
            if (status === current) b.classList.add('sel');
            b.addEventListener('click', () => {
                selected = status;
                $$('.opts button', pop).forEach((x) => x.classList.toggle('sel', x === b));
                pop.querySelector('.lt').classList.toggle('hidden', !meta.leave);
                pop.querySelector('.hint').textContent = meta.hint;
            });
            opts.appendChild(b);
        });
        const sel = pop.querySelector('select');
        cfg.leaveTypes.forEach((lt) => {
            const o = document.createElement('option');
            o.value = lt.id; o.textContent = lt.name + (lt.always_paid ? '' : (lt.uses_balance ? '' : ' (unpaid)'));
            o.dataset.exception = lt.always_paid ? '1' : '';
            if (String(lt.id) === cell.dataset.leaveType) o.selected = true;
            sel.appendChild(o);
        });
        // exception leave (paid, not from the balance) needs a reason
        const remarks = pop.querySelector('input');
        remarks.setAttribute('list', 'exception-reasons');
        const syncReason = () => {
            const ex = !pop.querySelector('.lt').classList.contains('hidden') && sel.selectedOptions[0] && sel.selectedOptions[0].dataset.exception === '1';
            remarks.placeholder = ex ? 'Reason (required) — e.g. Bad weather' : 'Remarks (optional)';
            remarks.classList.toggle('is-invalid', ex && !remarks.value.trim());
        };
        sel.addEventListener('change', syncReason);
        remarks.addEventListener('input', syncReason);
        opts.addEventListener('click', () => setTimeout(syncReason));
        if (!document.getElementById('exception-reasons')) {
            const dl = document.createElement('datalist');
            dl.id = 'exception-reasons';
            ['Bad weather', 'Personal matter', 'Family emergency', 'Extra leave approved by management', 'Medical — beyond monthly balance']
                .forEach((r) => { const o = document.createElement('option'); o.value = r; dl.appendChild(o); });
            document.body.appendChild(dl);
        }
        if (current && cfg.statuses[current] && cfg.statuses[current].leave) pop.querySelector('.lt').classList.remove('hidden');
        if (current) pop.querySelector('.hint').textContent = cfg.statuses[current].hint;
        pop.querySelector('input').value = cell.dataset.remarks || '';
        syncReason();

        const save = async (status) => {
            try {
                const res = await post(cfg.markUrl, {
                    employee_id: cell.dataset.employee, date: cell.dataset.date, status: status || '',
                    leave_type_id: status && cfg.statuses[status].leave ? sel.value : '',
                    remarks: pop.querySelector('input').value,
                });
                applyCell(cell, res.record, cfg);
                if (res.balance) updateBalance(cell.dataset.employee, res.balance);
                closePopover();
            } catch (err) {
                toast(err.message, 'error');
            }
        };
        pop.querySelector('.save').addEventListener('click', () => { if (selected) save(selected); });
        pop.querySelector('.clear').addEventListener('click', () => save(''));
        document.body.appendChild(pop);
        const r = cell.getBoundingClientRect();
        const left = Math.min(window.scrollX + r.left, window.scrollX + window.innerWidth - pop.offsetWidth - 12);
        let top = window.scrollY + r.bottom + 6;
        if (r.bottom + pop.offsetHeight + 12 > window.innerHeight) top = window.scrollY + r.top - pop.offsetHeight - 6;
        pop.style.left = Math.max(8, left) + 'px';
        pop.style.top = top + 'px';
    }

    function applyCell(cell, record, cfg) {
        cell.innerHTML = '';
        cell.dataset.status = record ? record.status : '';
        cell.dataset.leaveType = record && record.leave_type_id ? record.leave_type_id : '';
        cell.dataset.remarks = record && record.remarks ? record.remarks : '';
        if (!record) return;
        const meta = cfg.statuses[record.status];
        const span = document.createElement('span');
        span.className = 'code code-' + meta.tone;
        span.textContent = meta.code;
        if (record.split_note) { span.title = record.split_note; span.textContent += '*'; }
        cell.appendChild(span);
        cell.title = meta.label + (record.split_note ? ' — ' + record.split_note : '');
    }
    function updateBalance(employeeId, balance) {
        $$('[data-balance="' + employeeId + '"]').forEach((el) => { el.textContent = balance; });
    }

    // ---- Email batch progress ----------------------------------------------
    const batch = $('[data-email-batch]');
    if (batch) {
        const url = batch.dataset.processUrl;
        const bar = $('.progress > div', batch);
        const label = $('[data-progress-label]', batch);
        const summary = $('[data-progress-summary]', batch);
        let running = batch.dataset.autostart === '1';
        let failures = 0;
        const render = (p) => {
            const done = p.sent + p.failed;
            bar.style.width = (p.total ? Math.round(done / p.total * 100) : 100) + '%';
            label.textContent = p.pending + p.sending > 0 ? 'Sending ' + done + ' / ' + p.total : 'Finished';
            summary.textContent = 'Sent: ' + p.sent + '  ·  Failed: ' + p.failed + '  ·  Pending: ' + (p.pending + p.sending);
        };
        const tick = async () => {
            if (!running) return;
            try {
                const res = await post(url, {});
                render(res.progress);
                failures = 0;
                if (res.progress.pending > 0) setTimeout(tick, 600);
                else { running = false; if (res.progress.failed > 0) $('[data-retry]', batch)?.classList.remove('hidden'); $('[data-done]', batch)?.classList.remove('hidden'); }
            } catch (err) {
                failures++;
                if (failures < 4) setTimeout(tick, 2500);
                else { label.textContent = 'Paused: ' + err.message + ' (the cron job will continue in the background)'; }
            }
        };
        tick();
    }

    // ---- Copy to clipboard ----------------------------------------------------
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-copy]');
        if (!b) return;
        navigator.clipboard?.writeText(document.getElementById(b.dataset.copy).value).then(() => toast('Copied to clipboard'));
    });
})();

/* Daily sheet: set every unmarked row to a status */
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-fill-all]');
    if (!b) return;
    document.querySelectorAll('select[data-day-status]').forEach(function (s) {
        if (!s.value && !s.disabled) s.value = b.dataset.fillAll;
    });
});

/* Live clock on the portal home; leave-type rule hint */
(function () {
    var clock = document.querySelector('[data-clock]');
    if (clock) {
        // server local time (company timezone), advanced by the elapsed time
        var serverLocal = parseInt(clock.dataset.clock, 10) * 1000, started = Date.now();
        var tick = function () {
            var d = new Date(serverLocal + (Date.now() - started));
            var h = d.getUTCHours(), m = d.getUTCMinutes();
            clock.textContent = ((h % 12) || 12).toString().padStart(2, '0') + ':' + m.toString().padStart(2, '0') + (h < 12 ? ' AM' : ' PM');
        };
        tick(); setInterval(tick, 15000);
    }
    var sel = document.querySelector('select[data-hints]');
    if (sel) {
        var hints = JSON.parse(sel.dataset.hints || '{}');
        var out = document.querySelector('[data-type-hint]');
        var upd = function () { if (out) out.textContent = hints[sel.value] || ''; };
        sel.addEventListener('change', upd); upd();
    }
})();

/* Settings: add the current IP to the office list */
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-append-ip]');
    if (!b) return;
    var ta = document.getElementById('office_ips');
    ta.value = (ta.value.trim() ? ta.value.trim() + '\n' : '') + b.dataset.appendIp;
    b.remove();
});

// ---- Settings: fill the office location from this device's GPS ---------------
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-fill-location]');
    if (!b) return;
    var input = document.getElementById(b.dataset.fillLocation);
    var status = b.parentNode.querySelector('[data-location-status]');
    var say = function (t) { if (status) status.textContent = t; };
    if (!navigator.geolocation) { say('This browser cannot share its location.'); return; }
    b.disabled = true;
    say('Finding your location… stay still for a few seconds.');
    var best = null;
    var id = navigator.geolocation.watchPosition(function (p) {
        if (!best || p.coords.accuracy < best.coords.accuracy) best = p;
    }, function (err) {
        say(err.code === 1 ? 'Location is blocked for this site. Allow it in the browser and try again.' : 'Could not find your location.');
    }, { enableHighAccuracy: true, maximumAge: 0, timeout: 20000 });
    setTimeout(function () {
        navigator.geolocation.clearWatch(id);
        b.disabled = false;
        if (!best) return;
        input.value = best.coords.latitude.toFixed(6) + ', ' + best.coords.longitude.toFixed(6);
        say('Filled in (accurate to ±' + Math.round(best.coords.accuracy) + ' m). Press Save settings.');
    }, 10000);
});

// ---- Shrink large phone photos before upload ---------------------------------
// <input type="file" data-resize="1280">: images larger than ~1 MB or wider than the
// limit are re-encoded as JPEG in the browser (EXIF rotation applied). PDFs and small
// images are left alone; on any failure the original file is kept.
(function () {
    'use strict';
    if (typeof DataTransfer === 'undefined' || !HTMLCanvasElement.prototype.toBlob) return;

    function loadImage(file) {
        if (window.createImageBitmap) {
            return createImageBitmap(file, { imageOrientation: 'from-image' }).catch(() => createImageBitmap(file));
        }
        return new Promise((resolve, reject) => {
            const url = URL.createObjectURL(file);
            const img = new Image();
            img.onload = () => { URL.revokeObjectURL(url); resolve(img); };
            img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('decode')); };
            img.src = url;
        });
    }

    async function shrink(file, max) {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) return file;
        const img = await loadImage(file);
        const w = img.width, h = img.height;
        if (file.size < 1024 * 1024 && Math.max(w, h) <= max) return file;
        const scale = Math.min(1, max / Math.max(w, h));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(w * scale);
        canvas.height = Math.round(h * scale);
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((r) => canvas.toBlob(r, 'image/jpeg', 0.85));
        if (!blob || blob.size >= file.size) return file;
        return new File([blob], file.name.replace(/\.(png|webp|jpe?g)$/i, '') + '.jpg', { type: 'image/jpeg', lastModified: Date.now() });
    }

    document.addEventListener('change', async (e) => {
        const input = e.target;
        if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !input.dataset.resize || !input.files || !input.files.length) return;
        const form = input.form;
        const buttons = form ? Array.from(form.querySelectorAll('button[type=submit]')) : [];
        buttons.forEach((b) => { b.disabled = true; });
        try {
            const max = parseInt(input.dataset.resize, 10) || 1600;
            const dt = new DataTransfer();
            for (const f of Array.from(input.files)) {
                let out = f;
                try { out = await shrink(f, max); } catch (err) { out = f; }
                dt.items.add(out);
            }
            input.files = dt.files;
        } catch (err) { /* keep the original files */ }
        buttons.forEach((b) => { b.disabled = false; });
    });
})();

// ---- Temporary password generator (Add employee / Users) ----------------------
document.addEventListener('click', (e) => {
    const b = e.target.closest('[data-new-password]');
    if (!b) return;
    const letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ', digits = '23456789';
    const pick = (set, n) => Array.from(crypto.getRandomValues(new Uint32Array(n)), (x) => set[x % set.length]).join('');
    const p = pick(letters, 8) + pick(digits, 4);
    const input = b.closest('.field').querySelector('input');
    input.value = p.slice(0, 4) + '-' + p.slice(4);
    input.dispatchEvent(new Event('input', { bubbles: true }));
});

// Tracker: preview screenshots in a viewer (prev / next), nothing is saved; broken images show a note
(function () {
    const dlg = document.getElementById('shot-viewer');
    document.querySelectorAll('a[data-shot-preview] img').forEach((im) => {
        const gone = () => { const d = document.createElement('div'); d.className = 'shot-gone'; d.textContent = 'Preview not available'; im.parentNode.replaceWith(d); };
        if (im.complete && im.naturalWidth === 0) gone(); else im.addEventListener('error', gone);
    });
    if (!dlg || !dlg.showModal) return;
    const img = dlg.querySelector('img'); const cap = dlg.querySelector('[data-cap]'); let i = 0;
    const links = () => Array.from(document.querySelectorAll('a[data-shot-preview]'));
    const show = (n) => {
        const l = links(); if (!l.length) { dlg.close(); return; }
        i = (n + l.length) % l.length; img.src = l[i].href;
        const f = l[i].closest('figure');
        cap.textContent = (i + 1) + ' / ' + l.length + (f ? ' · ' + f.querySelector('figcaption').textContent : '');
    };
    document.addEventListener('click', (ev) => {
        const a = ev.target.closest('a[data-shot-preview]');
        if (!a) return;
        ev.preventDefault(); show(links().indexOf(a)); dlg.showModal();
    });
    dlg.addEventListener('click', (ev) => {
        const b = ev.target.closest('[data-step]');
        if (b) show(i + Number(b.dataset.step));
        if (ev.target.closest('[data-close]') || ev.target === dlg) dlg.close();
    });
    document.addEventListener('keydown', (ev) => { if (dlg.open && (ev.key === 'ArrowRight' || ev.key === 'ArrowLeft')) show(i + (ev.key === 'ArrowRight' ? 1 : -1)); });
    dlg.addEventListener('close', () => img.removeAttribute('src'));
})();
