<?php $a = $advance; ?>
<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/advances')) ?>">Salary advances</a> / #<?= (int) $a['id'] ?></div>
        <h1><?= e($a['full_name']) ?> — <?= e(money($a['amount'])) ?> <?= status_badge($a['status']) ?></h1>
        <p>Given <?= format_date($a['advance_date']) ?> · <?= e(human_label($a['payment_method'])) ?><?= $a['reference'] ? ' · Ref ' . e($a['reference']) : '' ?></p></div>
    <div class="page-actions">
        <?php if (can('advances.manage') && $a['status'] !== 'cancelled'): ?><a class="btn" href="<?= e(url('/advances/' . $a['id'] . '/edit')) ?>"><?= icon('edit', 'icon icon-sm') ?> Edit advance</a><?php endif; ?>
        <?php if (can('advances.manage') && $a['status'] === 'active'): ?>
            <button class="btn" type="button" data-open-dialog="settle-dialog">Record manual repayment</button>
            <?php if ((float) $a['settled'] == 0): ?><form class="inline-form" method="post" action="<?= e(url('/advances/' . $a['id'] . '/cancel')) ?>" data-confirm="Cancel this advance? It will no longer be deducted."><?= csrf_field() ?><button class="btn btn-danger" type="submit">Cancel advance</button></form><?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<div class="grid grid-4 mb-3">
    <div class="card stat"><div class="stat-label">Original advance</div><div class="stat-value"><?= e(money($a['amount'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Total settled</div><div class="stat-value"><?= e(money($a['settled'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Remaining balance</div><div class="stat-value" style="color:var(--primary)"><?= e(money($a['remaining'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Next settlement</div><div class="stat-value"><?= (float) $a['next_settlement'] > 0 ? e(money($a['next_settlement'])) : '—' ?></div><div class="stat-sub"><?= $a['installment_amount'] ? e(money($a['installment_amount'])) . ' per month' : 'Full remaining amount' ?> · from <?= e(period_label($a['settlement_start'])) ?></div></div>
</div>
<?php if ($planned): ?><div class="alert alert-info"><?= icon('info') ?><div>Planned in open payroll: <?php foreach ($planned as $p): ?><b><?= e(money($p['amount'])) ?></b> in <?= e(period_label($p['period'])) ?> (<?= e($p['status']) ?>) <?php endforeach; ?>— recorded as settled when that payroll is finalized.</div></div><?php endif; ?>
<div class="card">
    <div class="card-head"><h2>Settlement history</h2></div>
    <?php if (!$settlements): ?><div class="card-body muted">No settlements yet.</div><?php else: ?>
    <table class="table"><thead><tr><th>Payroll month</th><th>Method</th><th class="num">Amount</th><th>Notes</th><th>Recorded</th><th></th></tr></thead><tbody>
        <?php foreach ($settlements as $s): ?><tr><td><?= e(period_label($s['period'])) ?></td><td><?= $s['method'] === 'payroll' ? 'Payroll deduction' : 'Manual repayment' ?></td><td class="num strong"><?= e(money($s['amount'])) ?></td><td class="muted"><?= e($s['notes'] ?? '') ?></td><td class="muted small"><?= e($s['created_by_name'] ?? '') ?> · <?= format_datetime($s['created_at']) ?></td>
            <td class="actions nowrap"><?php if ($s['method'] === 'manual' && can('advances.manage')): ?>
                <button class="btn btn-xs" type="button" data-open-dialog="edit-settle-<?= (int) $s['id'] ?>"><?= icon('edit', 'icon icon-sm') ?> Edit</button>
                <form method="post" action="<?= e(url('/advances/settlements/' . $s['id'] . '/delete')) ?>" style="display:inline" data-confirm="Delete this repayment of <?= e(money($s['amount'])) ?>?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit"><?= icon('trash', 'icon icon-sm') ?></button></form>
            <?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <?php if ($a['reason'] || $a['notes']): ?><div class="card-body" style="border-top:1px solid var(--border)"><dl class="dl"><dt>Reason</dt><dd><?= e($a['reason'] ?? '—') ?></dd><dt>Notes</dt><dd><?= nl2br(e($a['notes'] ?? '—')) ?></dd></dl></div><?php endif; ?>
</div>
<dialog class="modal" id="settle-dialog">
    <form method="post" action="<?= e(url('/advances/' . $a['id'] . '/settle')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Manual repayment</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <p class="muted">Use when the employee repays in cash outside payroll. Remaining: <b><?= e(money($a['remaining'])) ?></b>.</p>
            <div class="field"><label for="s_amount">Amount</label><input id="s_amount" name="amount" inputmode="decimal" required></div>
            <div class="field"><label for="s_notes">Notes</label><input id="s_notes" name="notes" required maxlength="255" placeholder="e.g. Cash received, receipt #123"></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Record repayment</button></div>
    </form>
</dialog>
<?php foreach ($settlements as $s): if ($s['method'] !== 'manual' || !can('advances.manage')) { continue; } ?>
<dialog class="modal" id="edit-settle-<?= (int) $s['id'] ?>">
    <form method="post" action="<?= e(url('/advances/settlements/' . $s['id'] . '/update')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Edit repayment</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="field"><label for="es_amount_<?= (int) $s['id'] ?>">Amount received</label><input id="es_amount_<?= (int) $s['id'] ?>" name="amount" inputmode="decimal" required value="<?= e($s['amount']) ?>"></div>
            <div class="field"><label for="es_notes_<?= (int) $s['id'] ?>">Notes</label><input id="es_notes_<?= (int) $s['id'] ?>" name="notes" required maxlength="255" value="<?= e($s['notes'] ?? '') ?>"></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</dialog>
<?php endforeach; ?>
