<?php
/** @var ?string $direction @var array $payments @var array $clients @var array $openInvoices @var array $currencies @var array $categories @var string $base @var string $incomingCurrency */
$money = static fn ($n) => number_format((float) $n, 2);
// incoming money is measured in the incoming currency (AED), outgoing in the home currency (PKR)
$domCur = static fn (array $p) => ($p['direction'] ?? 'out') === 'in' ? $incomingCurrency : $base;
// Who the payment is with: the client's company, else their name, else the payee, else the counter/category.
$who = static function (array $p): string {
    foreach ([$p['client_company'] ?? '', $p['client_name'] ?? '', $p['payee_name'] ?? '', $p['counter'] ?? '', $p['category'] ?? ''] as $v) {
        if (trim((string) $v) !== '') {
            return (string) $v;
        }
    }
    return '—';
};
?>
<div class="page-head"><h1>Payments</h1></div>
<div class="tabs" style="margin-bottom:12px">
    <a class="tab <?= $direction === null ? 'active' : '' ?>" href="<?= e(url('/finance/payments')) ?>">All</a>
    <a class="tab <?= $direction === 'in' ? 'active' : '' ?>" href="<?= e(url('/finance/payments?direction=in')) ?>">Incoming</a>
    <a class="tab <?= $direction === 'out' ? 'active' : '' ?>" href="<?= e(url('/finance/payments?direction=out')) ?>">Outgoing</a>
</div>

<div style="display:grid;grid-template-columns:1fr 340px;gap:16px;align-items:start">
    <div class="card"><table class="table"><thead><tr><th>Date</th><th>Dir</th><th>Amount</th><th>Converted</th><th>For</th><th></th></tr></thead><tbody>
        <?php if (!$payments): ?><tr><td colspan="6" class="muted">No payments.</td></tr><?php endif; ?>
        <?php foreach ($payments as $p): ?>
            <tr>
                <td><?= e(format_date($p['paid_on'], 'd M Y')) ?></td>
                <td><?= $p['direction'] === 'in' ? '<span class="badge badge-green">IN</span>' : '<span class="badge badge-gray">OUT</span>' ?></td>
                <td><b><?= e($p['currency'] . ' ' . $money($p['amount'])) ?></b><?= (float) $p['rate_to_base'] != 1.0 ? '<div class="small muted">@ ' . e(rtrim(rtrim($p['rate_to_base'], '0'), '.')) . '</div>' : '' ?></td>
                <td><?= e($domCur($p) . ' ' . $money($p['base_amount'])) ?></td>
                <td class="small"><?= e($who($p)) ?><?= $p['direction'] === 'out' && $p['category'] ? '<div class="muted">' . e(ucwords(str_replace('_', ' ', (string) $p['category']))) . '</div>' : '' ?></td>
                <td style="text-align:right"><?php if (can('finance.manage')): ?><form class="inline-form" method="post" action="<?= e(url('/finance/payments/' . $p['id'] . '/delete')) ?>" data-confirm="Delete this payment?"><?= csrf_field() ?><button class="btn btn-xs"><?= icon('trash', 'icon icon-sm') ?></button></form><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody></table></div>

    <?php if (can('finance.manage')): ?>
    <div class="card card-body">
        <h2 style="margin-top:0">Record a payment</h2>
        <form method="post" action="<?= e(url('/finance/payments')) ?>"><?= csrf_field() ?>
            <div class="field"><label for="p-dir">Direction</label>
                <select id="p-dir" name="direction"><option value="in">Incoming (received)</option><option value="out">Outgoing (paid)</option></select></div>
            <div class="field"><label for="p-inv">Against invoice (incoming)</label>
                <select id="p-inv" name="invoice_id"><option value="">— none —</option>
                    <?php foreach ($openInvoices as $o): ?><option value="<?= (int) $o['id'] ?>" data-currency="<?= e($o['currency']) ?>"><?= e($o['invoice_number'] . ' · ' . $o['client_name'] . ' · ' . $o['currency'] . ' ' . $money($o['total'])) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="p-client">Client (optional)</label>
                <select id="p-client" name="client_id"><option value="">—</option><?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
            <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                <div class="field"><label for="p-cur">Currency</label><select id="p-cur" name="currency"><?php foreach ($currencies as $cc): ?><option value="<?= e($cc) ?>"><?= e($cc) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="p-amt">Amount</label><input id="p-amt" name="amount" type="number" step="0.01" min="0" required></div>
            </div>
            <div class="field"><label for="p-rate">Exchange rate <span class="muted small">(blank = auto; incoming → <?= e($incomingCurrency) ?>, outgoing → <?= e($base) ?>)</span></label><input id="p-rate" name="rate" type="number" step="0.00000001" min="0" placeholder="auto"></div>
            <div class="field"><label for="p-date">Date</label><input id="p-date" name="paid_on" type="date" value="<?= e(date('Y-m-d')) ?>" required></div>
            <div class="form-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
                <div class="field"><label for="p-method">Method</label><input id="p-method" name="method" maxlength="40" placeholder="Bank / Wise / cash"></div>
                <div class="field"><label for="p-counter">Counter</label><input id="p-counter" name="counter" maxlength="80" placeholder="Office / account"></div>
            </div>
            <div class="field" id="p-cat-wrap"><label for="p-cat">Category (outgoing)</label>
                <select id="p-cat" name="category"><?php foreach ($categories as $cat): ?><option value="<?= e($cat) ?>"><?= e(ucfirst($cat)) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="p-note">Note</label><input id="p-note" name="note" maxlength="500"></div>
            <button class="btn btn-primary btn-block" type="submit">Save payment</button>
        </form>
    </div>
    <?php endif; ?>
</div>
<script>
(function () {
    var inv = document.getElementById('p-inv'), cur = document.getElementById('p-cur');
    if (inv) inv.addEventListener('change', function () { var o = inv.options[inv.selectedIndex]; var c = o && o.getAttribute('data-currency'); if (c) cur.value = c; });
})();
</script>
