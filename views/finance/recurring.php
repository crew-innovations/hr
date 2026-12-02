<?php
/** @var array $templates @var array|null $editing @var array $clients @var array $currencies */
$e = $editing ?? [];
$items = $e['items'] ?? [];
$val = static fn (string $k, $d = '') => e((string) ($e[$k] ?? $d));
$money = static fn ($n) => number_format((float) $n, 2);
?>
<div class="page-head"><h1>Recurring invoices</h1></div>
<div class="alert alert-info mt-2"><?= icon('info') ?><div>Set up a client and line items once; the system raises a fresh <b>draft</b> invoice automatically on the chosen day each month (or every few months) and notifies you to review and send it. Nothing is emailed to the customer automatically.</div></div>

<div class="card" style="margin:12px 0">
    <table class="table"><thead><tr><th>Template</th><th>Client</th><th>Amount</th><th>Every</th><th>Next invoice</th><th>Status</th><th></th></tr></thead><tbody>
        <?php if (!$templates): ?><tr><td colspan="7" class="muted">No recurring invoices yet. Add one below.</td></tr><?php endif; ?>
        <?php foreach ($templates as $t): ?>
            <tr>
                <td><b><?= e($t['title'] ?: ('#' . $t['id'])) ?></b></td>
                <td><?= e($t['client_name']) ?></td>
                <td><?= e($t['currency']) ?> <span class="small muted">(<?= (int) ($t['interval_months']) === 1 ? 'monthly' : 'per cycle' ?>)</span></td>
                <td class="small"><?= (int) $t['interval_months'] === 1 ? 'month' : (int) $t['interval_months'] . ' months' ?>, day <?= (int) $t['day_of_month'] ?><?= (int) $t['auto_send'] === 1 ? '<br><span class="badge badge-amber">auto-sent</span>' : '' ?></td>
                <td class="small"><?= e(format_date($t['next_run_on'], 'd M Y')) ?><?= $t['last_run_on'] ? '<div class="muted">last ' . e(format_date($t['last_run_on'], 'd M Y')) . '</div>' : '' ?></td>
                <td><?= (int) $t['active'] === 1 ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-gray">Paused</span>' ?></td>
                <td style="text-align:right;white-space:nowrap">
                    <a class="btn btn-xs" href="<?= e(url('/finance/recurring?edit=' . (int) $t['id'])) ?>">Edit</a>
                    <form class="inline-form" method="post" action="<?= e(url('/finance/recurring/' . (int) $t['id'] . '/toggle')) ?>"><?= csrf_field() ?><button class="btn btn-xs"><?= (int) $t['active'] === 1 ? 'Pause' : 'Resume' ?></button></form>
                    <form class="inline-form" method="post" action="<?= e(url('/finance/recurring/' . (int) $t['id'] . '/delete')) ?>" data-confirm="Delete this recurring invoice? (invoices already created stay.)"><?= csrf_field() ?><button class="btn btn-xs btn-danger">✕</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table>
</div>

<form method="post" action="<?= e(url('/finance/recurring')) ?>" class="card card-body" style="max-width:820px">
    <h2 style="margin-top:0"><?= $editing ? 'Edit recurring invoice' : 'New recurring invoice' ?></h2>
    <?= csrf_field() ?>
    <?php if ($editing): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
    <div class="form-grid-3">
        <div class="field"><label for="title">Label</label><input id="title" name="title" value="<?= $val('title') ?>" maxlength="160" placeholder="e.g. Monthly retainer"></div>
        <div class="field"><label for="client_id">Client *</label>
            <select id="client_id" name="client_id" required data-currencies='<?= e(json_encode(array_column($clients, 'currency', 'id'))) ?>'>
                <option value="">— choose —</option>
                <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) ($e['client_id'] ?? 0) === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="field"><label for="currency">Currency *</label>
            <select id="currency" name="currency" required><?php foreach ($currencies as $cc): ?><option value="<?= e($cc) ?>"<?= ($e['currency'] ?? '') === $cc ? ' selected' : '' ?>><?= e($cc) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="day_of_month">Raise on day (1–28) *</label><input id="day_of_month" name="day_of_month" type="number" min="1" max="28" value="<?= $val('day_of_month', '1') ?>" required></div>
        <div class="field"><label for="interval_months">Every (months)</label>
            <select id="interval_months" name="interval_months">
                <?php foreach ([1 => 'Monthly', 2 => 'Every 2 months', 3 => 'Quarterly', 6 => 'Every 6 months', 12 => 'Yearly'] as $k => $lab): ?>
                    <option value="<?= $k ?>"<?= (int) ($e['interval_months'] ?? 1) === $k ? ' selected' : '' ?>><?= e($lab) ?></option>
                <?php endforeach; ?>
            </select></div>
        <div class="field"><label for="due_days">Due after (days)</label><input id="due_days" name="due_days" type="number" min="0" value="<?= $val('due_days') ?>" placeholder="e.g. 7"></div>
        <div class="field"><label for="tax_percent">Tax %</label><input id="tax_percent" name="tax_percent" type="number" step="0.001" min="0" max="100" value="<?= $val('tax_percent', '0') ?>"></div>
        <div class="field"><label for="payment_terms">Payment terms</label><input id="payment_terms" name="payment_terms" value="<?= $val('payment_terms') ?>" maxlength="60" placeholder="e.g. ACCOUNT, Net 7"></div>
    </div>

    <h3 class="section">Line items</h3>
    <table class="table" id="items"><thead><tr><th>Description</th><th style="width:90px">Qty</th><th style="width:130px">Unit price</th><th style="width:120px">Amount</th><th></th></tr></thead>
        <tbody>
        <?php $rows = $items ?: [['description' => '', 'quantity' => 1, 'unit_price' => 0]]; foreach ($rows as $it): ?>
            <tr>
                <td><input name="item_description[]" value="<?= e((string) ($it['description'] ?? '')) ?>" maxlength="500"></td>
                <td><input name="item_quantity[]" type="number" step="0.001" min="0" value="<?= e((string) ($it['quantity'] ?? 1)) ?>" class="qty"></td>
                <td><input name="item_unit_price[]" type="number" step="0.01" value="<?= e((string) ($it['unit_price'] ?? 0)) ?>" class="price"></td>
                <td class="amount small muted">0.00</td>
                <td><button type="button" class="btn btn-xs rm">✕</button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <button type="button" class="btn btn-xs" id="add-row"><?= icon('plus', 'icon icon-sm') ?> Add line</button>
    <div style="text-align:right;margin:10px 0"><b>Subtotal: <span id="subtotal">0.00</span></b></div>

    <h3 class="section">Footer &amp; options</h3>
    <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
        <div class="field"><label for="bill_to">Bill To (blank = client's name/address)</label>
            <textarea id="bill_to" name="bill_to" rows="3" maxlength="500"><?= $val('bill_to') ?></textarea></div>
        <div class="field"><label for="bank_details">Bank / account details</label>
            <textarea id="bank_details" name="bank_details" rows="3" maxlength="2000"><?= e((string) ($e['bank_details'] ?? '')) ?></textarea>
            <div class="help">Blank = your Settings default at the time each invoice is raised.</div></div>
    </div>
    <div class="field"><label for="notes">Notes (shown on the invoice)</label><textarea id="notes" name="notes" rows="2" maxlength="1000"><?= $val('notes') ?></textarea></div>
    <label class="check" style="margin:6px 0"><input type="checkbox" name="auto_send" value="1"<?= (int) ($e['auto_send'] ?? 0) === 1 ? ' checked' : '' ?>> Mark each new invoice as <b>Sent</b> automatically (otherwise it waits as a draft for you to review)</label>
    <input type="hidden" name="active" value="0">
    <label class="check" style="margin:6px 0"><input type="checkbox" name="active" value="1"<?= (int) ($e['active'] ?? 1) === 1 ? ' checked' : '' ?>> Active (uncheck to pause)</label>

    <div style="margin-top:12px"><button class="btn btn-primary" type="submit"><?= $editing ? 'Update' : 'Save recurring invoice' ?></button>
        <?php if ($editing): ?><a class="btn" href="<?= e(url('/finance/recurring')) ?>">Cancel</a><?php endif; ?></div>
</form>
<script>
(function () {
    var table = document.getElementById('items').querySelector('tbody');
    function recalc() {
        var sub = 0;
        table.querySelectorAll('tr').forEach(function (tr) {
            var q = parseFloat(tr.querySelector('.qty').value) || 0, p = parseFloat(tr.querySelector('.price').value) || 0;
            var a = q * p; sub += a; tr.querySelector('.amount').textContent = a.toFixed(2);
        });
        document.getElementById('subtotal').textContent = sub.toFixed(2);
    }
    document.getElementById('add-row').addEventListener('click', function () {
        var tr = table.querySelector('tr').cloneNode(true);
        tr.querySelectorAll('input').forEach(function (i) { if (i.name !== 'item_quantity[]') i.value = ''; else i.value = '1'; });
        tr.querySelector('.amount').textContent = '0.00';
        table.appendChild(tr);
    });
    document.addEventListener('click', function (e) { if (e.target.closest('.rm') && table.querySelectorAll('tr').length > 1) { e.target.closest('tr').remove(); recalc(); } });
    document.addEventListener('input', function (e) { if (e.target.classList.contains('qty') || e.target.classList.contains('price')) recalc(); });
    var sel = document.getElementById('client_id');
    sel.addEventListener('change', function () {
        var map = JSON.parse(sel.getAttribute('data-currencies') || '{}'); var c = map[sel.value];
        if (c) document.getElementById('currency').value = c;
    });
    recalc();
})();
</script>
