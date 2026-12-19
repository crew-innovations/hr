<?php
/** @var float $owed @var list<array<string,mixed>> $claims @var array<string,string> $categories */
$sym = setting('currency_symbol', 'Rs.');
$badge = [
    'pending' => ['badge-yellow', 'Waiting for HR'],
    'approved' => ['badge-green', 'Owed to you'],
    'paid' => ['badge-blue', 'Paid'],
    'rejected' => ['badge-red', 'Declined'],
    'cancelled' => ['badge-muted', 'Cancelled'],
];
?>
<div class="card">
    <div class="card-body" style="text-align:center">
        <div class="t-label">The company owes you</div>
        <div class="t-value" style="color:var(--primary);font-size:2rem"><?= e(money($owed)) ?></div>
        <div class="t-sub muted">Total of everything HR has approved and not yet paid.</div>
    </div>
</div>

<div class="card mt-3">
    <div class="card-head"><h2><?= icon('coins', 'icon') ?> Add what you spent</h2></div>
    <form method="post" action="<?= e(url('/portal/reimbursements')) ?>" enctype="multipart/form-data" class="card-body">
        <?= csrf_field() ?>
        <div class="form-grid">
            <div class="field"><label for="spent_on">Date</label>
                <input type="date" id="spent_on" name="spent_on" required max="<?= e(date('Y-m-d')) ?>" value="<?= e(old('spent_on', date('Y-m-d'))) ?>" class="<?= has_error('spent_on') ?>"><?= error_for('spent_on') ?></div>
            <div class="field"><label for="amount">Amount (<?= e($sym) ?>)</label>
                <input id="amount" name="amount" inputmode="decimal" required value="<?= e(old('amount')) ?>" class="<?= has_error('amount') ?>" placeholder="e.g. 500"><?= error_for('amount') ?></div>
        </div>
        <div class="field"><label for="category">What for?</label>
            <select id="category" name="category">
                <?php foreach ($categories as $code => $label): ?>
                    <option value="<?= e($code) ?>"<?= selected($code, old('category', 'food')) ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select><?= error_for('category') ?></div>
        <div class="field"><label for="note">Note (optional)</label>
            <textarea id="note" name="note" rows="2" maxlength="500" class="<?= has_error('note') ?>" placeholder="e.g. Tea for the team meeting / Lunch for 4 people"><?= e(old('note')) ?></textarea><?= error_for('note') ?></div>
        <div class="field"><label for="receipt">Receipt photo (optional)</label>
            <input type="file" id="receipt" name="receipt" data-resize="2000" accept="image/jpeg,image/png,image/webp,application/pdf" class="<?= has_error('receipt') ?>">
            <div class="help">A photo of the bill if you have one — not required. Max 10 MB (photos are resized automatically).</div><?= error_for('receipt') ?></div>
        <button class="btn btn-primary btn-block" type="submit"><?= icon('send', 'icon icon-sm') ?> Send to HR for approval</button>
    </form>
</div>

<div class="card mt-3">
    <div class="card-head"><h2>My entries</h2></div>
    <?php if (!$claims): ?><div class="card-body muted">Nothing yet. Add what you spent above and HR will review it.</div><?php endif; ?>
    <?php foreach ($claims as $c): [$cls, $text] = $badge[$c['status']] ?? ['badge-muted', ucfirst((string) $c['status'])]; ?>
        <div class="list-item">
            <span class="li-main">
                <span class="li-title"><?= e(money($c['amount'])) ?> · <?= e($categories[$c['category']] ?? ucfirst((string) $c['category'])) ?></span>
                <span class="li-sub">
                    <?= e(format_date($c['spent_on'], 'd M Y')) ?>
                    <?php if (!empty($c['note'])): ?> · <?= e($c['note']) ?><?php endif; ?>
                    <?php if (!empty($c['receipt_path'])): ?> · <a href="<?= e(url('/portal/reimbursements/' . $c['id'] . '/receipt')) ?>" target="_blank" rel="noopener">receipt</a><?php endif; ?>
                    <?php if ($c['status'] === 'rejected' && !empty($c['review_note'])): ?><br><span class="muted">HR note: <?= e($c['review_note']) ?></span><?php endif; ?>
                </span>
            </span>
            <span class="badge <?= e($cls) ?>"><?= e($text) ?></span>
            <?php if ($c['status'] === 'pending'): ?><form method="post" action="<?= e(url('/portal/reimbursements/' . $c['id'] . '/cancel')) ?>" data-confirm="Cancel this entry?"><?= csrf_field() ?><button class="btn btn-xs" type="submit">Cancel</button></form><?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
