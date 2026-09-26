<?php
$types = [
    'Earnings' => ['allowance' => 'Allowance', 'bonus' => 'Bonus', 'commission' => 'Commission', 'overtime' => 'Overtime', 'other_earning' => 'Other earning'],
    'Deductions' => ['income_tax' => 'Income tax', 'loan' => 'Loan', 'penalty' => 'Penalty', 'other_deduction' => 'Other deduction'],
];
?>
<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/payroll', ['period' => $period->key()])) ?>">Payroll</a> / Earnings &amp; deductions</div>
        <h1>Earnings &amp; deductions — <?= e($period->label()) ?></h1><p>One-off amounts for this month. Salary advances are managed under Salary Advances.</p></div>
    <div class="page-actions"><?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/payroll/adjustments', 'query' => []]) ?></div>
</div>
<?php if ($locked): ?><div class="alert alert-warning"><?= icon('lock') ?><div>The <?= e($period->label()) ?> payroll is finalized — earnings and deductions are locked.</div></div><?php endif; ?>

<div class="grid grid-main">
    <div class="card">
        <?php if (!$rows): ?>
            <?= \App\Core\View::partial('partials/empty', ['icon' => 'sliders', 'title' => 'Nothing added for ' . $period->label(), 'text' => 'Add bonuses, overtime, income tax, loan or penalty deductions here before calculating payroll.']) ?>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Employee</th><th>Type</th><th>Reason</th><th class="num">Amount</th><th>Added by</th><th></th></tr></thead>
            <tbody><?php foreach ($rows as $r): ?>
                <tr><td><a class="strong" href="<?= e(url('/employees/' . $r['employee_id'])) ?>"><?= e($r['full_name']) ?></a><div class="small muted"><?= e($r['employee_code']) ?></div></td>
                    <td><?= $r['kind'] === 'earning' ? '<span class="badge badge-green">' : '<span class="badge badge-red">' ?><?= e(human_label($r['type'])) ?></span></td>
                    <td><?= e($r['reason']) ?><?php if ($r['notes']): ?><div class="small muted"><?= e($r['notes']) ?></div><?php endif; ?></td>
                    <td class="num strong"><?= $r['kind'] === 'deduction' ? '−' : '+' ?><?= e(money($r['amount'])) ?></td>
                    <td class="muted small"><?= e($r['created_by_name'] ?? '') ?><br><?= format_datetime($r['created_at']) ?></td>
                    <td class="actions"><?php if (!$locked && can('payroll.calculate')): ?><form class="inline-form" method="post" action="<?= e(url('/payroll/adjustments/' . $r['id'] . '/delete')) ?>" data-confirm="Remove this entry?"><?= csrf_field() ?><button class="btn btn-xs btn-danger" type="submit">Remove</button></form><?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
    </div>
    <?php if (!$locked && can('payroll.calculate')): ?>
    <form class="card" method="post" action="<?= e(url('/payroll/adjustments')) ?>">
        <?= csrf_field() ?><input type="hidden" name="period" value="<?= e($period->key()) ?>">
        <div class="card-head"><h2>Add entry</h2></div>
        <div class="card-body">
            <div class="field"><label for="employee_id">Employee</label><select id="employee_id" name="employee_id" required class="<?= has_error('employee_id') ?>"><option value="">— Select employee —</option>
                <?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($emp['id'], old('employee_id', $preselect)) ?>><?= e($emp['full_name'] . ' (' . $emp['employee_code'] . ')') ?></option><?php endforeach; ?></select><?= error_for('employee_id') ?></div>
            <div class="field"><label for="type">Type</label><select id="type" name="type">
                <?php foreach ($types as $group => $opts): ?><optgroup label="<?= e($group) ?>"><?php foreach ($opts as $k => $l): ?><option value="<?= $k ?>"<?= selected($k, old('type')) ?>><?= e($l) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div>
            <div class="field"><label for="amount">Amount</label><div class="input-prefix"><span><?= e(currency_symbol()) ?></span><input id="amount" name="amount" inputmode="decimal" required value="<?= e(old('amount')) ?>" class="<?= has_error('amount') ?>"></div><?= error_for('amount') ?></div>
            <div class="field"><label for="reason">Reason (shown on payslip)</label><input id="reason" name="reason" required maxlength="255" value="<?= e(old('reason')) ?>" placeholder="e.g. Performance bonus" class="<?= has_error('reason') ?>"><?= error_for('reason') ?></div>
            <div class="field"><label for="notes">Internal notes</label><textarea id="notes" name="notes" rows="2"><?= e(old('notes')) ?></textarea></div>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Add</button></div>
    </form>
    <?php endif; ?>
</div>
