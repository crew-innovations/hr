<?php /** @var array $clients @var array $currencies */ ?>
<div class="page-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
    <h1>Clients</h1>
    <?php if (can('finance.manage')): ?><button class="btn btn-primary" type="button" id="new-client-btn"><?= icon('plus', 'icon icon-sm') ?> Add client</button><?php endif; ?>
</div>
<p class="small muted" style="margin:2px 2px 12px"><?= icon('shield', 'icon icon-sm') ?> Client details are stored <b>encrypted</b> in the database. You usually only need a <b>name</b> (and a company if different).</p>

<?php if (can('finance.manage')): ?>
<div class="card card-body" id="client-form-card" style="display:none;margin-bottom:14px;max-width:640px">
    <h2 style="margin-top:0" id="client-form-title">Add client</h2>
    <form method="post" action="<?= e(url('/finance/clients')) ?>"><?= csrf_field() ?>
        <input type="hidden" name="id" id="client-id" value="">
        <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
            <div class="field"><label for="c-name">Client name *</label><input id="c-name" name="name" required maxlength="190" placeholder="Person or company you bill" autocomplete="off"></div>
            <div class="field"><label for="c-company">Company <span class="muted small">(optional)</span></label><input id="c-company" name="company" maxlength="190" placeholder="Leave blank if same as name"></div>
            <div class="field"><label for="c-currency">They pay in</label>
                <select id="c-currency" name="currency"><option value="">— choose currency —</option><?php foreach ($currencies as $cc): ?><option value="<?= e($cc) ?>"><?= e($cc) ?></option><?php endforeach; ?></select></div>
        </div>
        <details id="more-details" style="margin:6px 0 10px">
            <summary class="small" style="cursor:pointer;color:var(--primary,#4f46e5)">+ More details (email, phone, address, tax no.)</summary>
            <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:10px">
                <div class="field"><label for="c-email">Email</label><input id="c-email" name="email" type="email" maxlength="190"></div>
                <div class="field"><label for="c-phone">Phone</label><input id="c-phone" name="phone" maxlength="40"></div>
                <div class="field"><label for="c-country">Country</label><input id="c-country" name="country" maxlength="80"></div>
                <div class="field"><label for="c-tax">Tax / registration no.</label><input id="c-tax" name="tax_number" maxlength="60"></div>
            </div>
            <div class="field"><label for="c-address">Address</label><textarea id="c-address" name="address" rows="2" maxlength="500"></textarea></div>
        </details>
        <div style="display:flex;gap:8px"><button class="btn btn-primary" type="submit">Save client</button>
            <button class="btn" type="button" id="cancel-client">Cancel</button></div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <table class="table"><thead><tr><th>Name / Company</th><th>Pays in</th><th>Contact</th><th></th></tr></thead><tbody>
        <?php if (!$clients): ?><tr><td colspan="4" class="muted">No clients yet<?= can('finance.manage') ? ' — click "Add client" above.' : '.' ?></td></tr><?php endif; ?>
        <?php foreach ($clients as $c): ?>
            <tr>
                <td><b><?= e($c['name']) ?></b><?= !empty($c['company']) && $c['company'] !== $c['name'] ? '<div class="small muted">' . e($c['company']) . '</div>' : '' ?><?= $c['country'] ? '<div class="small muted">' . e($c['country']) . ($c['tax_number'] ? ' · Tax ' . e($c['tax_number']) : '') . '</div>' : ($c['tax_number'] ? '<div class="small muted">Tax ' . e($c['tax_number']) . '</div>' : '') ?></td>
                <td><?= e($c['currency'] ?? '—') ?></td>
                <td class="small"><?= e($c['email'] ?? '') ?><?= $c['phone'] ? '<br>' . e($c['phone']) : '' ?></td>
                <td style="text-align:right;white-space:nowrap">
                    <?php if (can('finance.manage')): ?>
                    <button class="btn btn-xs" type="button" data-edit-client='<?= e(json_encode($c, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>'>Edit</button>
                    <form class="inline-form" method="post" action="<?= e(url('/finance/clients/' . $c['id'] . '/delete')) ?>" data-confirm="Remove this client?"><?= csrf_field() ?><button class="btn btn-xs" title="Remove"><?= icon('trash', 'icon icon-sm') ?></button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table>
</div>

<?php if (can('finance.manage')): ?>
<script>
(function () {
    var card = document.getElementById('client-form-card');
    var title = document.getElementById('client-form-title');
    var fields = {id:'client-id', name:'c-name', company:'c-company', email:'c-email', phone:'c-phone', country:'c-country', currency:'c-currency', tax_number:'c-tax', address:'c-address'};
    function reset() { Object.values(fields).forEach(function (id) { var el = document.getElementById(id); if (el) el.value = ''; }); }
    function show() { card.style.display = ''; card.scrollIntoView({behavior:'smooth', block:'center'}); document.getElementById('c-name').focus(); }
    document.getElementById('new-client-btn').addEventListener('click', function () { reset(); title.textContent = 'Add client'; document.getElementById('more-details').open = false; show(); });
    document.getElementById('cancel-client').addEventListener('click', function () { card.style.display = 'none'; });
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-edit-client]'); if (!b) return;
        var c = JSON.parse(b.getAttribute('data-edit-client'));
        reset();
        Object.keys(fields).forEach(function (k) { var el = document.getElementById(fields[k]); if (el) el.value = c[k] || ''; });
        title.textContent = 'Edit client';
        document.getElementById('more-details').open = !!(c.email || c.phone || c.country || c.tax_number || c.address);
        show();
    });
})();
</script>
<?php endif; ?>
