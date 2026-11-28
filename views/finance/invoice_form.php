<?php
/** @var array|null $invoice @var array $clients @var array $currencies @var string $nextNumber */
$inv = $invoice ?? [];
$items = $inv['items'] ?? [];
$val = static fn (string $k, $d = '') => e((string) ($inv[$k] ?? $d));
?>
<div class="page-head"><h1><?= $invoice ? 'Edit invoice ' . e($invoice['invoice_number']) : 'New invoice' ?></h1></div>
<form method="post" action="<?= e(url('/finance/invoices')) ?>" class="card card-body" style="max-width:820px">
    <?= csrf_field() ?>
    <?php if ($invoice): ?><input type="hidden" name="id" value="<?= (int) $invoice['id'] ?>"><?php endif; ?>
    <div class="form-grid-3">
        <div class="field"><label for="invoice_number">Invoice number</label><input id="invoice_number" name="invoice_number" value="<?= e($nextNumber) ?>" maxlength="40"></div>
        <div class="field"><label for="client_id">Client *</label>
            <?php $clientInfo = []; foreach ($clients as $cc) { $clientInfo[(int) $cc['id']] = ['name' => $cc['name'], 'company' => $cc['company'] ?? '', 'address' => $cc['address'] ?? '']; } ?>
            <select id="client_id" name="client_id" required data-currencies='<?= e(json_encode(array_column($clients, 'currency', 'id'))) ?>' data-info='<?= e(json_encode($clientInfo, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>'>
                <option value="">— choose —</option>
                <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>"<?= (int) ($inv['client_id'] ?? 0) === (int) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="field"><label for="currency">Currency *</label>
            <select id="currency" name="currency" required>
                <?php foreach ($currencies as $cc): ?><option value="<?= e($cc) ?>"<?= ($inv['currency'] ?? '') === $cc ? ' selected' : '' ?>><?= e($cc) ?></option><?php endforeach; ?>
            </select></div>
        <div class="field"><label for="issue_date">Issue date *</label><input id="issue_date" name="issue_date" type="date" value="<?= $val('issue_date', date('Y-m-d')) ?>" required></div>
        <div class="field"><label for="due_date">Due date</label><input id="due_date" name="due_date" type="date" value="<?= $val('due_date') ?>"></div>
        <div class="field"><label for="payment_terms">Payment terms</label><input id="payment_terms" name="payment_terms" value="<?= $val('payment_terms') ?>" maxlength="60" placeholder="e.g. ACCOUNT, Net 7"></div>
        <div class="field"><label for="tax_percent">Tax %</label><input id="tax_percent" name="tax_percent" type="number" step="0.001" min="0" max="100" value="<?= $val('tax_percent', '0') ?>"></div>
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

    <h3 class="section">Bill To &amp; footer</h3>
    <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
        <div class="field"><label for="bill_to">Bill To (name &amp; address on the invoice)</label>
            <textarea id="bill_to" name="bill_to" rows="4" maxlength="500" placeholder="Leave empty to use the client's name/address"><?= $val('bill_to') ?></textarea>
            <div class="help">Overrides what's printed under "Bill To". Blank = the selected client's name and address.</div></div>
        <div class="field"><label for="bank_details">Bank / account details (invoice footer)</label>
            <textarea id="bank_details" name="bank_details" rows="4" maxlength="2000"><?= e((string) ($inv['bank_details'] ?? $defaultBank)) ?></textarea>
            <div class="help">Account No, IBAN, account holder, bank — one per line. Prefilled from Settings; edit per invoice if needed.</div></div>
    </div>
    <div class="field"><label for="notes">Notes (shown on the invoice)</label><textarea id="notes" name="notes" rows="2" maxlength="1000"><?= $val('notes') ?></textarea></div>
    <div><button class="btn btn-primary" type="submit">Save invoice</button>
        <a class="btn" href="<?= e(url($invoice ? '/finance/invoices/' . $invoice['id'] : '/finance/invoices')) ?>">Cancel</a></div>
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
    // when the client changes, default the currency to the client's
    var sel = document.getElementById('client_id');
    var info = {}; try { info = JSON.parse(sel.getAttribute('data-info') || '{}'); } catch (e) {}
    sel.addEventListener('change', function () {
        var map = JSON.parse(sel.getAttribute('data-currencies') || '{}'); var c = map[sel.value];
        if (c) document.getElementById('currency').value = c;
        // prefill Bill To from the client (only when it's still empty, so manual edits are kept)
        var bt = document.getElementById('bill_to'), ci = info[sel.value];
        if (bt && ci && bt.value.trim() === '') {
            var lines = [ci.name || ''];
            if (ci.company && ci.company !== ci.name) lines.push(ci.company);
            if (ci.address) lines.push(ci.address);
            bt.value = lines.join('\n');
        }
    });
    recalc();
})();
</script>
