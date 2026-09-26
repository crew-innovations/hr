<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/payroll')) ?>">Payroll</a> / History</div><h1>Payroll history</h1><p>All payroll months.</p></div></div>
<div class="card">
    <?php if (!$runs): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'history', 'title' => 'No payroll yet', 'text' => 'Calculated payroll months appear here.', 'actionUrl' => '/payroll', 'actionLabel' => 'Calculate Payroll']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Month</th><th class="num">Employees</th><th class="num">Gross</th><th class="num">Deductions</th><th class="num">Net</th><th>Status</th><th>Finalized</th><th></th></tr></thead>
        <tbody><?php foreach ($runs as $r): ?>
            <tr><td class="strong"><?= e(period_label($r['period'])) ?></td><td class="num"><?= (int) $r['employee_count'] ?></td><td class="num"><?= e(money($r['total_gross'])) ?></td><td class="num"><?= e(money($r['total_deductions'])) ?></td><td class="num strong"><?= e(money($r['total_net'])) ?></td>
                <td><?= status_badge($r['status']) ?><?= (int) $r['needs_recalculation'] ? ' <span class="badge badge-amber">Needs recalculation</span>' : '' ?></td><td><?= format_date($r['finalized_at']) ?></td>
                <td class="actions"><a class="btn btn-xs" href="<?= e(url('/payroll', ['period' => $r['period']])) ?>">Open</a></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
