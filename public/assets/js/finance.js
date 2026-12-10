/* Crew HR — finance module behaviours. External file so it runs under the CSP (script-src 'self');
   inline <script> blocks are blocked. Everything is guarded, so it is a no-op on pages without these elements. */
(function () {
    'use strict';

    function itemsBody() {
        var t = document.getElementById('items');
        return t ? t.querySelector('tbody') : null;
    }

    function num(el) { return el ? (parseFloat(el.value) || 0) : 0; }

    function recalc() {
        var body = itemsBody();
        if (!body) { return; }
        var sub = 0;
        body.querySelectorAll('tr').forEach(function (tr) {
            var a = num(tr.querySelector('.qty')) * num(tr.querySelector('.price'));
            sub += a;
            var amt = tr.querySelector('.amount');
            if (amt) { amt.textContent = a.toFixed(2); }
        });
        var subEl = document.getElementById('subtotal');
        if (subEl) { subEl.textContent = sub.toFixed(2); }
        // discount + tax -> grand total (shown only where #grand-total exists)
        var totalEl = document.getElementById('grand-total');
        if (totalEl) {
            var disc = num(document.getElementById('discount_amount'));
            if (disc > sub) { disc = sub; }
            var taxable = sub - disc;
            var taxPct = num(document.getElementById('tax_percent'));
            var total = taxable + (taxable * taxPct / 100);
            totalEl.textContent = total.toFixed(2);
            var taxableEl = document.getElementById('taxable-amount');
            if (taxableEl) { taxableEl.textContent = taxable.toFixed(2); }
        }
    }

    function addLine() {
        var body = itemsBody();
        if (!body) { return; }
        var first = body.querySelector('tr');
        if (!first) { return; }
        var tr = first.cloneNode(true);
        tr.querySelectorAll('input').forEach(function (i) {
            i.value = (i.name === 'item_quantity[]') ? '1' : '';
        });
        var amt = tr.querySelector('.amount');
        if (amt) { amt.textContent = '0.00'; }
        body.appendChild(tr);
    }

    document.addEventListener('click', function (e) {
        if (e.target.closest('#add-row, [data-add-line]')) {
            e.preventDefault();
            addLine();
            return;
        }
        var rm = e.target.closest('.rm');
        if (rm) {
            var body = itemsBody();
            if (body && body.querySelectorAll('tr').length > 1) {
                rm.closest('tr').remove();
                recalc();
            }
            return;
        }
        var chip = e.target.closest('.quick-cat');
        if (chip) {
            var cat = document.getElementById('e-cat');
            if (cat) { cat.value = chip.getAttribute('data-cat'); }
            var amt = document.getElementById('e-amt');
            if (amt) { amt.focus(); }
        }
    });

    document.addEventListener('input', function (e) {
        var t = e.target;
        if (t.classList && (t.classList.contains('qty') || t.classList.contains('price'))) { recalc(); }
        else if (t.id === 'discount_amount' || t.id === 'tax_percent') { recalc(); }
    });

    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t.id === 'e-owner') {
            if (!t.value) { return; }
            var cat = document.getElementById('e-cat');
            if (cat) { cat.value = 'salary'; }
            var to = document.getElementById('e-to');
            if (to) { to.value = t.value; }
            var amt = document.getElementById('e-amt');
            if (amt) { amt.focus(); }
            return;
        }
        if (t.id === 'p-inv') {
            var o = t.options[t.selectedIndex];
            var c = o && o.getAttribute('data-currency');
            var pcur = document.getElementById('p-cur');
            if (c && pcur) { pcur.value = c; }
            // auto-select the invoice's client so HR doesn't have to pick it
            var cl = o && o.getAttribute('data-client');
            var pcl = document.getElementById('p-client');
            if (pcl) { pcl.value = (cl && cl !== '0') ? cl : ''; }
            // pre-fill the amount with what is still owed (handles partially-paid invoices)
            var due = o && o.getAttribute('data-due');
            var pamt = document.getElementById('p-amt');
            if (pamt && t.value && due) { pamt.value = due; }
            return;
        }
        if (t.id === 'client_id') {
            var map = {};
            try { map = JSON.parse(t.getAttribute('data-currencies') || '{}'); } catch (x) { /* ignore */ }
            var c = map[t.value];
            var curEl = document.getElementById('currency');
            if (c && curEl) { curEl.value = c; }
            var info = {};
            try { info = JSON.parse(t.getAttribute('data-info') || '{}'); } catch (x2) { /* ignore */ }
            var bt = document.getElementById('bill_to');
            var ci = info[t.value];
            if (bt && ci && bt.value.trim() === '') {
                var lines = [ci.name || ''];
                if (ci.company && ci.company !== ci.name) { lines.push(ci.company); }
                if (ci.address) { lines.push(ci.address); }
                bt.value = lines.join('\n');
            }
        }
    });

    function initQr() {
        var el = document.getElementById('qrcode');
        if (el && el.getAttribute('data-uri') && window.QRCode) {
            try {
                new QRCode(el, { text: el.getAttribute('data-uri'), width: 190, height: 190, correctLevel: QRCode.CorrectLevel.M });
            } catch (e) {
                el.innerHTML = '<div class="small muted">QR could not load — use the setup key below.</div>';
            }
        }
    }

    function init() { recalc(); initQr(); }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
