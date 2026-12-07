<?php
/** @var array $invoice @var string $base @var float|null $suggested_rate */
$i = $invoice; $money = static fn ($n) => number_format((float) $n, 2);
$foreign = strtoupper((string) $i['currency']) !== strtoupper($base);
$cur = static fn ($n) => $i['currency'] . ' ' . number_format((float) $n, 2);
$balance = (float) $i['total'] - (float) $i['amount_paid'];
?>
<div class="page-head" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
    <h1>Invoice <?= e($i['invoice_number']) ?> <?= status_badge($i['status'] === 'paid' ? 'paid' : ($i['status'] === 'void' ? 'cancelled' : ($i['status'] === 'partial' ? 'processing' : ($i['status'] === 'sent' ? 'sent' : 'pending'))), ucfirst($i['status'])) ?></h1>
    <div>
        <a class="btn" href="<?= e(url('/finance/invoices/' . $i['id'] . '/pdf')) ?>" target="_blank"><?= icon('file', 'icon icon-sm') ?> PDF</a>
        <?php if ((can('finance.manage') || can('finance.invoices')) && !in_array($i['status'], ['paid', 'void'], true)): ?>
            <a class="btn" href="<?= e(url('/finance/invoices/' . $i['id'] . '/edit')) ?>">Edit</a>
            <?php if ($i['status'] === 'draft'): ?><form class="inline-form" method="post" action="<?= e(url('/finance/invoices/' . $i['id'] . '/sent')) ?>"><?= csrf_field() ?><button class="btn">Mark sent</button></form><?php endif; ?>
            <form class="inline-form" method="post" action="<?= e(url('/finance/invoices/' . $i['id'] . '/void')) ?>" data-confirm="Void this invoice?"><?= csrf_field() ?><button class="btn btn-danger">Void</button></form>
        <?php endif; ?>
    </div>
</div>

<div class="fin-split">
    <div class="card card-body">
        <div style="display:flex;justify-content:space-between"><div><b><?= e($i['client_name']) ?></b><div class="small muted"><?= nl2br(e((string) ($i['client_address'] ?? ''))) ?></div></div>
            <div class="small" style="text-align:right">Issued <?= e(format_date($i['issue_date'], 'd M Y')) ?><?= $i['due_date'] ? '<br>Due ' . e(format_date($i['due_date'], 'd M Y')) : '' ?></div></div>
        <table class="table" style="margin-top:12px"><thead><tr><th>Description</th><th>Qty</th><th>Unit</th><th style="text-align:right">Amount</th></tr></thead><tbody>
            <?php foreach ($i['items'] as $it): ?>
                <tr><td><?= e($it['description']) ?></td><td><?= e(rtrim(rtrim($it['quantity'], '0'), '.')) ?></td><td><?= e($money($it['unit_price'])) ?></td><td style="text-align:right"><?= e($money($it['amount'])) ?></td></tr>
            <?php endforeach; ?>
        </tbody><tfoot>
            <tr><td colspan="3" style="text-align:right">Subtotal</td><td style="text-align:right"><?= e($cur($i['subtotal'])) ?></td></tr>
            <?php if ((float) ($i['discount_amount'] ?? 0) > 0): ?><tr><td colspan="3" style="text-align:right">Discount</td><td style="text-align:right">− <?= e($cur($i['discount_amount'])) ?></td></tr><?php endif; ?>
            <?php if ((float) $i['tax_amount'] > 0): ?><tr><td colspan="3" style="text-align:right">Tax (<?= e(rtrim(rtrim($i['tax_percent'], '0'), '.')) ?>%)</td><td style="text-align:right"><?= e($cur($i['tax_amount'])) ?></td></tr><?php endif; ?>
            <tr><td colspan="3" style="text-align:right"><b>Total</b></td><td style="text-align:right"><b><?= e($cur($i['total'])) ?></b></td></tr>
            <tr><td colspan="3" style="text-align:right">Paid</td><td style="text-align:right"><?= e($cur($i['amount_paid'])) ?></td></tr>
            <tr><td colspan="3" style="text-align:right"><b>Balance</b></td><td style="text-align:right"><b><?= e($cur($balance)) ?></b></td></tr>
        </tfoot></table>
        <?php if (!empty($i['notes'])): ?><p class="small muted"><?= nl2br(e($i['notes'])) ?></p><?php endif; ?>
    </div>

    <div class="card card-body">
        <h2 style="margin-top:0">Payments</h2>
        <?php if (!$i['payments']): ?><p class="small muted">No payments recorded.</p><?php endif; ?>
        <?php foreach ($i['payments'] as $p): ?>
            <div class="small" style="display:flex;justify-content:space-between;align-items:center;gap:6px;border-bottom:1px solid var(--border,#eee);padding:6px 0">
                <span><?= e(format_date($p['paid_on'], 'd M')) ?> · <?= e($p['method'] ?? '') ?></span>
                <span><b><?= e($p['currency'] . ' ' . $money($p['amount'])) ?></b>
                <?php if (can('finance.manage') || can('finance.invoices')): ?><form class="inline-form" method="post" action="<?= e(url('/finance/payments/' . $p['id'] . '/delete')) ?>" data-confirm="Remove this payment (mark as not paid)?"><?= csrf_field() ?><button class="btn btn-xs" title="Remove">✕</button></form><?php endif; ?>
                </span></div>
        <?php endforeach; ?>
        <?php if ((can('finance.manage') || can('finance.invoices')) && $i['status'] !== 'void' && $balance > 0.001): ?>
            <form method="post" action="<?= e(url('/finance/payments')) ?>" style="margin-top:12px"><?= csrf_field() ?>
                <input type="hidden" name="direction" value="in"><input type="hidden" name="invoice_id" value="<?= (int) $i['id'] ?>"><input type="hidden" name="currency" value="<?= e($i['currency']) ?>">
                <div class="field"><label>Record payment (<?= e($i['currency']) ?>)</label><input name="amount" type="number" step="0.01" min="0" value="<?= e($money($balance)) ?>" required></div>
                <div class="field"><label>Date received</label><input name="paid_on" type="date" value="<?= e(date('Y-m-d')) ?>" required></div>
                <?php if ($foreign): ?>
                    <div class="field">
                        <label>Exchange rate <span class="muted small">(1 <?= e($i['currency']) ?> = ? <?= e($base) ?>)</span></label>
                        <input name="rate" type="number" step="0.00000001" min="0" value="<?= $suggested_rate !== null ? e(rtrim(rtrim(number_format((float) $suggested_rate, 8, '.', ''), '0'), '.')) : '' ?>"<?= $suggested_rate === null ? ' placeholder="type the rate, e.g. 75.5" required' : '' ?>>
                        <div class="small muted"><?= $suggested_rate !== null ? 'Suggested rate shown — change it to the rate you actually got.' : 'No automatic rate for ' . e($i['currency']) . '/' . e($base) . ' — enter the rate your bank gave.' ?></div>
                    </div>
                <?php endif; ?>
                <div class="field"><label>Method</label><input name="method" placeholder="Bank / Wise / cash" maxlength="40"></div>
                <div class="field"><label>Counter</label><input name="counter" placeholder="Office / account" maxlength="80"></div>
                <button class="btn btn-primary btn-block" type="submit">Add payment</button>
            </form>
        <?php endif; ?>
    </div>
</div>
