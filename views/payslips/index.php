<div class="page-head">
    <div><h1>Payslips</h1><p>Generated from finalized payroll snapshots and stored privately.</p></div>
    <div class="page-actions">
        <?php if ($runs): ?>
        <form method="get" action="<?= e(url('/payslips')) ?>"><select name="period" data-autosubmit aria-label="Payroll month" style="min-width:200px">
            <?php foreach ($runs as $r): ?><option value="<?= e($r['period']) ?>"<?= selected($r['period'], $period) ?>><?= e(period_label($r['period'])) ?></option><?php endforeach; ?></select></form>
        <?php endif; ?>
        <?php if ($final && can('payslips.generate')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payslips/generate')) ?>"><?= csrf_field() ?><input type="hidden" name="run_id" value="<?= (int) $run['id'] ?>"><button class="btn" type="submit"><?= icon('file', 'icon icon-sm') ?> Generate missing</button></form>
        <?php endif; ?>
        <?php if ($final && can('payslips.email')): ?><a class="btn btn-primary" href="<?= e(url('/payslips/send', ['period' => $period])) ?>"><?= icon('send', 'icon icon-sm') ?> Send payslips</a><?php endif; ?>
    </div>
</div>
<div class="card">
    <?php if (!$final): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'file', 'title' => 'No finalized payroll for ' . period_label($period), 'text' => 'Payslips become available once a payroll month is finalized.', 'actionUrl' => '/payroll', 'actionLabel' => 'Go to payroll']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Email</th><th class="num">Net pay</th><th>Payslip</th><th>Emailed</th><th></th></tr></thead>
        <tbody><?php foreach ($items as $i): ?>
            <tr><td><div class="person" style="min-width:0"><div><span class="name"><?= e($i['employee_name']) ?></span><span class="sub"><?= e($i['employee_code']) ?> · <?= e($i['department_name'] ?? '') ?></span></div></div></td>
                <td><?= $i['employee_email'] ? e($i['employee_email']) : '<span class="badge badge-amber">No email</span>' ?></td>
                <td class="num strong"><?= e(money($i['net_salary'])) ?></td>
                <td><?= $i['payslip_generated_at'] ? '<span class="badge badge-green">Generated</span> <span class="small muted">' . e(format_date($i['payslip_generated_at'])) . '</span>' : '<span class="badge badge-gray">Not generated</span>' ?></td>
                <td><?= $i['emailed_at'] ? '<span class="badge badge-green">Sent</span> <span class="small muted">' . e(format_datetime($i['emailed_at'])) . '</span>' : '<span class="muted">—</span>' ?></td>
                <td class="actions">
                    <a class="btn btn-xs" href="<?= e(url('/payslips/' . $i['id'] . '/download', ['inline' => 1])) ?>" target="_blank" rel="noopener"><?= icon('eye', 'icon icon-sm') ?> View</a>
                    <a class="btn btn-xs" href="<?= e(url('/payslips/' . $i['id'] . '/download')) ?>"><?= icon('download', 'icon icon-sm') ?> PDF</a>
                    <?php if (can('payslips.email') && $i['employee_email']): ?><a class="btn btn-xs" href="<?= e(url('/payslips/send', ['period' => $period, 'item' => $i['id']])) ?>"><?= icon('send', 'icon icon-sm') ?> Email</a><?php endif; ?>
                </td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
