<?php
$claimable = array_values(array_filter($allowances, fn ($a) => (int) $a['requires_receipt'] === 1));
$fixed = array_values(array_filter($allowances, fn ($a) => (int) $a['requires_receipt'] === 0));
?>
<?php if (!$allowances && !$claims): ?>
    <div class="card"><div class="card-body muted">You don't have any allowances. Please contact HR if you think this is wrong.</div></div>
<?php else: ?>

<div class="tiles">
    <?php foreach ($allowances as $a): ?>
        <div class="tile"><div class="t-label"><?= e($a['type_name']) ?></div>
            <?php if ((int) $a['requires_receipt'] === 1): ?>
                <div class="t-value" style="color:var(--primary)"><?= $a['left'] === null ? 'No limit' : e(\App\Support\Money::format($a['left'])) ?></div>
                <div class="t-sub"><?= $a['left'] === null ? 'paid from your receipts' : 'left for ' . e(period_label($payPeriod)) . ' of ' . e(money($a['monthly_amount'])) ?></div>
            <?php else: ?>
                <div class="t-value"><?= e(money($a['monthly_amount'])) ?></div><div class="t-sub">paid with salary every month</div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($claimable && !$window['open']): ?>
<div class="card mt-3"><div class="card-body receipt-closed">
    <span class="stat-icon tone-purple"><?= icon('calendar') ?></span>
    <div><div class="strong">Receipt uploads open on <?= e(format_date($window['opens'], 'd M')) ?></div>
    <div class="small muted">Keep your receipts safe. From <?= e(format_date($window['opens'], 'd M')) ?> to <?= e(format_date($window['closes'], 'd M')) ?> you can upload them here and they are added to your <?= e(period_label($payPeriod)) ?> salary. You will get a reminder.</div></div>
</div></div>
<?php elseif ($claimable): ?>
<div class="card mt-3">
    <div class="card-head"><h2><?= icon('receipt', 'icon') ?> Upload receipts</h2><?php if (!$window['always']): ?><span class="badge badge-green">Open until <?= e(format_date($window['closes'], 'd M')) ?></span><?php endif; ?></div>
    <form method="post" action="<?= e(url('/portal/allowances')) ?>" enctype="multipart/form-data" class="card-body">
        <?= csrf_field() ?>
        <div class="field"><label for="allowance_type_id">Allowance</label>
            <select id="allowance_type_id" name="allowance_type_id" required>
                <?php foreach ($claimable as $a): ?><option value="<?= (int) $a['allowance_type_id'] ?>"<?= selected($a['allowance_type_id'], old('allowance_type_id')) ?>><?= e($a['type_name']) ?></option><?php endforeach; ?>
            </select><?= error_for('allowance_type_id') ?></div>
        <div class="form-grid">
            <div class="field"><label for="expense_date">Date of expense</label><input type="date" id="expense_date" name="expense_date" required max="<?= e(date('Y-m-d')) ?>" value="<?= e(old('expense_date', date('Y-m-d'))) ?>" class="<?= has_error('expense_date') ?>"><?= error_for('expense_date') ?></div>
            <div class="field"><label for="amount">Amount (<?= e(setting('currency_symbol', 'Rs.')) ?>)</label><input id="amount" name="amount" inputmode="decimal" required value="<?= e(old('amount')) ?>" class="<?= has_error('amount') ?>" placeholder="e.g. 2500"><?= error_for('amount') ?></div>
        </div>
        <div class="field"><label for="description">What was it for?</label><textarea id="description" name="description" rows="2" required maxlength="500" class="<?= has_error('description') ?>" placeholder="e.g. Doctor visit and medicines / Fuel for client visit to Lahore"><?= e(old('description')) ?></textarea><?= error_for('description') ?></div>
        <div class="field"><label for="receipts">Receipts</label>
            <input type="file" id="receipts" name="receipts[]" multiple required data-resize="2000" accept="image/jpeg,image/png,image/webp,application/pdf" class="<?= has_error('receipts') ?>">
            <div class="help">Take a clear photo of each receipt or attach PDFs — up to <?= \App\Services\AllowanceService::MAX_RECEIPTS ?> files, 10 MB each (photos are resized automatically).</div><?= error_for('receipts') ?></div>
        <button class="btn btn-primary btn-block" type="submit"><?= icon('send', 'icon icon-sm') ?> <?= $auto ? 'Submit and add to salary' : 'Submit for approval' ?></button>
    </form>
</div>
<?php endif; ?>

<?php if ($fixed && !$claimable): ?>
    <p class="small muted mt-3">Your allowance is added to your salary automatically — no receipts needed.</p>
<?php endif; ?>

<div class="card mt-3">
    <div class="card-head"><h2>My receipts</h2></div>
    <?php if (!$claims): ?><div class="card-body muted">No receipts yet.</div><?php endif; ?>
    <?php foreach ($claims as $c): ?>
        <div class="list-item">
            <span class="li-main">
                <span class="li-title"><?= e($c['type_name']) ?> · <?= e(money($c['amount'])) ?></span>
                <span class="li-sub"><?= e(format_date($c['expense_date'], 'D, d M')) ?> · <?= e(mb_strimwidth($c['description'], 0, 70, '…')) ?>
                    <?php foreach ($receipts[$c['id']] ?? [] as $i => $r): ?> · <a href="<?= e(url('/portal/allowances/' . $c['id'] . '/receipts/' . $r['id'])) ?>" target="_blank" rel="noopener">receipt <?= $i + 1 ?></a><?php endforeach; ?>
                    <?php if ($c['status'] === 'approved'): ?><br><b><?= e(money($c['approved_amount'])) ?></b> added to your <?= e(period_label($c['pay_period'])) ?> salary<?php endif; ?>
                    <?php if ($c['status'] === 'conditional' && !empty($c['condition_note'])): ?><br><span style="color:var(--warning,#b45309)"><b>Action needed:</b> <?= e($c['condition_note']) ?> It will be paid once HR approves it.</span><?php endif; ?>
                    <?php if ($c['review_note']): ?><br>HR: <?= e($c['review_note']) ?><?php endif; ?></span>
            </span>
            <?php if ($c['status'] === 'conditional'): ?><span class="badge badge-amber">Bring bills</span><?php else: ?><?= status_badge($c['status'] === 'approved' ? 'completed' : ($c['status'] === 'rejected' ? 'failed' : $c['status']), $c['status'] === 'approved' ? 'Paid' : ucfirst($c['status'])) ?><?php endif; ?>
            <?php if ($c['status'] === 'pending'): ?><form method="post" action="<?= e(url('/portal/allowances/' . $c['id'] . '/cancel')) ?>" data-confirm="Cancel this claim?"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Cancel</button></form><?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
