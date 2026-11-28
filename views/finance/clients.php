<?php /** @var array $clients @var array $currencies */ ?>
<div class="page-head"><h1>Clients</h1></div>
<div style="display:grid;grid-template-columns:1fr 320px;gap:16px;align-items:start">
    <div class="card">
        <div class="small muted" style="padding:8px 12px"><?= icon('shield', 'icon icon-sm') ?> Client details are stored <b>encrypted</b> in the database.</div>
        <table class="table"><thead><tr><th>Name / Company</th><th>Country</th><th>Currency</th><th>Contact</th><th></th></tr></thead><tbody>
            <?php if (!$clients): ?><tr><td colspan="5" class="muted">No clients yet — add one on the right.</td></tr><?php endif; ?>
            <?php foreach ($clients as $c): ?>
                <tr>
                    <td><b><?= e($c['name']) ?></b><?= !empty($c['company']) && $c['company'] !== $c['name'] ? '<div class="small muted">' . e($c['company']) . '</div>' : '' ?><?= $c['tax_number'] ? '<div class="small muted">Tax ' . e($c['tax_number']) . '</div>' : '' ?></td>
                    <td><?= e($c['country'] ?? '—') ?></td>
                    <td><?= e($c['currency'] ?? '—') ?></td>
                    <td class="small"><?= e($c['email'] ?? '') ?><?= $c['phone'] ? '<br>' . e($c['phone']) : '' ?></td>
                    <td style="text-align:right">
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
    <div class="card card-body">
        <h2 style="margin-top:0" id="client-form-title">Add client</h2>
        <form method="post" action="<?= e(url('/finance/clients')) ?>"><?= csrf_field() ?>
            <input type="hidden" name="id" id="client-id" value="">
            <div class="field"><label for="c-name">Name *</label><input id="c-name" name="name" required maxlength="190"></div>
            <div class="field"><label for="c-company">Company</label><input id="c-company" name="company" maxlength="190" placeholder="Leave empty if same as name"></div>
            <div class="field"><label for="c-email">Email</label><input id="c-email" name="email" type="email" maxlength="190"></div>
            <div class="field"><label for="c-phone">Phone</label><input id="c-phone" name="phone" maxlength="40"></div>
            <div class="field"><label for="c-country">Country</label><input id="c-country" name="country" maxlength="80"></div>
            <div class="field"><label for="c-currency">Default currency</label>
                <select id="c-currency" name="currency"><option value="">—</option><?php foreach ($currencies as $cc): ?><option value="<?= e($cc) ?>"><?= e($cc) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="c-tax">Tax / registration no.</label><input id="c-tax" name="tax_number" maxlength="60"></div>
            <div class="field"><label for="c-address">Address</label><textarea id="c-address" name="address" rows="2" maxlength="500"></textarea></div>
            <button class="btn btn-primary btn-block" type="submit">Save client</button>
            <button class="btn btn-block" type="reset" style="margin-top:6px" onclick="document.getElementById('client-id').value='';document.getElementById('client-form-title').textContent='Add client'">Clear</button>
        </form>
    </div>
    <?php endif; ?>
</div>
<script>
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-edit-client]'); if (!b) return;
    var c = JSON.parse(b.getAttribute('data-edit-client'));
    document.getElementById('client-id').value = c.id;
    document.getElementById('c-name').value = c.name || '';
    document.getElementById('c-company').value = c.company || '';
    document.getElementById('c-email').value = c.email || '';
    document.getElementById('c-phone').value = c.phone || '';
    document.getElementById('c-country').value = c.country || '';
    document.getElementById('c-currency').value = c.currency || '';
    document.getElementById('c-tax').value = c.tax_number || '';
    document.getElementById('c-address').value = c.address || '';
    document.getElementById('client-form-title').textContent = 'Edit client';
    window.scrollTo(0, 0);
});
</script>
