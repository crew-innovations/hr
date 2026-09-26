<div class="page-head">
    <div><h1>Salary advances</h1><p>Advances are deducted automatically from payroll, in full or in monthly installments.</p></div>
    <div class="page-actions"><?php if (can('advances.manage')): ?><a class="btn btn-primary" href="<?= e(url('/advances/create')) ?>"><?= icon('plus', 'icon icon-sm') ?> New advance</a><?php endif; ?></div>
</div>
<div class="grid grid-3 mb-3">
    <div class="card stat"><div class="stat-label"><span class="stat-icon tone-amber"><?= icon('coins') ?></span> Outstanding balance</div><div class="stat-value"><?= e(money($totals['outstanding'])) ?></div><div class="stat-sub"><?= (int) $totals['count'] ?> active advance(s)</div></div>
</div>
<div class="card">
    <?php if (!$any): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'coins', 'title' => 'No salary advances yet', 'text' => 'Record an advance and it will be settled from the next payroll automatically.', 'actionUrl' => can('advances.manage') ? '/advances/create' : null, 'actionLabel' => 'New advance']) ?>
    <?php else: ?>
    <form class="filters" method="get" action="<?= e(url('/advances')) ?>">
        <div class="f"><label for="employee_id">Employee</label><select id="employee_id" name="employee_id" data-autosubmit><option value="">All employees</option>
            <?php foreach ($employees as $emp): ?><option value="<?= (int) $emp['id'] ?>"<?= selected($emp['id'], $filters['employee_id']) ?>><?= e($emp['full_name']) ?></option><?php endforeach; ?></select></div>
        <div class="f"><label for="status">Status</label><select id="status" name="status" data-autosubmit><option value="">All</option>
            <?php foreach (['active' => 'Active (outstanding)', 'settled' => 'Settled', 'cancelled' => 'Cancelled'] as $k => $l): ?><option value="<?= $k ?>"<?= selected($k, $filters['status']) ?>><?= $l ?></option><?php endforeach; ?></select></div>
    </form>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Date</th><th class="num">Advance</th><th class="num">Settled</th><th class="num">Remaining</th><th>Settlement</th><th class="num">Next deduction</th><th>Status</th><th></th></tr></thead>
        <tbody><?php foreach ($rows as $a): ?>
            <tr><td><a class="strong" href="<?= e(url('/employees/' . $a['employee_id'])) ?>"><?= e($a['full_name']) ?></a><div class="small muted"><?= e($a['employee_code']) ?></div></td>
                <td class="nowrap"><?= format_date($a['advance_date']) ?></td>
                <td class="num"><?= e(money($a['amount'])) ?></td><td class="num"><?= e(money($a['settled'])) ?></td><td class="num strong"><?= e(money($a['remaining'])) ?></td>
                <td class="small"><?= $a['installment_amount'] ? e(money($a['installment_amount'])) . '/month' : 'Full amount' ?><div class="muted">from <?= e(period_label($a['settlement_start'])) ?></div></td>
                <td class="num"><?= (float) $a['next_settlement'] > 0 ? e(money($a['next_settlement'])) : '—' ?></td>
                <td><?= status_badge($a['status']) ?></td>
                <td class="actions"><a class="btn btn-xs" href="<?= e(url('/advances/' . $a['id'])) ?>">View</a></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="9" class="muted" style="text-align:center;padding:30px">No advances match the filters.</td></tr><?php endif; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
