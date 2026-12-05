<?php
/** @var App\Support\Period $period @var array|null $run */
$status = $run['status'] ?? null;
$locked = in_array($status, ['finalized', 'paid', 'emailed'], true);
$dirty = $run && (int) $run['needs_recalculation'] === 1;
$steps = ['calculated' => 'Calculated', 'reviewed' => 'Reviewed', 'approved' => 'Approved', 'finalized' => 'Finalized', 'paid' => 'Paid'];
$order = array_keys($steps);
$currentIndex = $status ? array_search($status === 'emailed' ? 'finalized' : $status, $order, true) : -1;
$paidDone = $run && $run['paid_at'];
$query = array_filter(['department' => $filters['department'], 'search' => $filters['search']]);
$by = fn (?string $k) => $k && isset($users[$run[$k]]) ? ' by ' . $users[$run[$k]] : '';
?>
<div class="page-head">
    <div>
        <h1>Payroll</h1>
        <p><?= e($period->label()) ?><?= $run ? ' · ' . (int) $run['employee_count'] . ' employees · ' . e(days($run['working_days'])) . ' working days' : '' ?></p>
    </div>
    <div class="page-actions">
        <?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/payroll', 'query' => []]) ?>
        <a class="btn" href="<?= e(url('/payroll/adjustments', ['period' => $period->key()])) ?>"><?= icon('sliders', 'icon icon-sm') ?> Earnings &amp; deductions<?= $adjustmentCount ? ' (' . $adjustmentCount . ')' : '' ?></a>
        <a class="btn" href="<?= e(url('/payroll/history')) ?>"><?= icon('history', 'icon icon-sm') ?> History</a>
    </div>
</div>

<?php if ($dirty && !$locked): ?>
    <div class="alert alert-warning"><?= icon('alert') ?><div><strong>Recalculation needed.</strong> Attendance, leave, salary, advances or deductions changed after this payroll was calculated. Recalculate before reviewing or finalizing.</div></div>
<?php endif; ?>
<?php if ($withoutSalary > 0): ?>
    <div class="alert alert-warning"><?= icon('alert') ?><div><?= (int) $withoutSalary ?> active employee(s) have no salary for <?= e($period->label()) ?> and will be skipped. Add a salary from their profile.</div></div>
<?php endif; ?>
<?php if ($run && $run['reopened_at'] && !$locked): ?>
    <div class="alert alert-info"><?= icon('unlock') ?><div>Reopened on <?= format_datetime($run['reopened_at']) ?><?= e($by('reopened_by')) ?>: “<?= e($run['reopen_reason']) ?>”. Finalize again after corrections.</div></div>
<?php endif; ?>

<div class="card mb-3">
    <div class="steps">
        <?php foreach ($steps as $key => $label):
            $i = array_search($key, $order, true);
            $done = $key === 'paid' ? (bool) $paidDone : ($currentIndex !== false && $i <= $currentIndex);
            $current = !$done && $currentIndex !== false && $i === $currentIndex + 1;
            $col = ['calculated' => 'calculated_by', 'reviewed' => 'reviewed_by', 'approved' => 'approved_by', 'finalized' => 'finalized_by', 'paid' => 'paid_by'][$key];
            ?>
            <div class="step<?= $done ? ' done' : ($current || (!$run && $key === 'calculated') ? ' current' : '') ?>">
                <div class="bubble"><?= $done ? icon('check', 'icon icon-sm') : $i + 1 ?></div>
                <?= e($label) ?>
                <?php if ($done && $run && $run[$key . '_at']): ?><div class="small muted" style="font-weight:400"><?= e(format_date($run[$key . '_at'], 'd M')) ?><?= e($by($col)) ?></div><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div class="step<?= $status === 'emailed' ? ' done' : '' ?>"><div class="bubble"><?= $status === 'emailed' ? icon('check', 'icon icon-sm') : '6' ?></div>Emailed</div>
    </div>
    <div class="card-foot" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;border-radius:0 0 var(--radius) var(--radius)">
        <?php if (!$locked && can('payroll.calculate')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payroll/calculate')) ?>" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap" <?= $run ? 'data-confirm="Recalculate the whole payroll for ' . e($period->label()) . '? Review/approval will need to be repeated."' : '' ?>>
                <?= csrf_field() ?><input type="hidden" name="period" value="<?= e($period->key()) ?>">
                <label class="check small" title="Include employees who have left/were terminated during this month, so their final salary is calculated"><input type="hidden" name="include_terminated" value="0"><input type="checkbox" name="include_terminated" value="1" checked> Include staff who left this month</label>
                <button class="btn <?= !$run || $dirty ? 'btn-primary' : '' ?>" type="submit"><?= icon('refresh', 'icon icon-sm') ?> <?= $run ? 'Recalculate' : 'Calculate Payroll' ?></button>
            </form>
        <?php endif; ?>
        <?php if ($status === 'calculated' && can('payroll.review')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payroll/' . $run['id'] . '/transition')) ?>"><?= csrf_field() ?><input type="hidden" name="to" value="reviewed"><button class="btn btn-primary" type="submit" <?= $dirty ? 'disabled' : '' ?>><?= icon('eye', 'icon icon-sm') ?> Mark Reviewed</button></form>
        <?php endif; ?>
        <?php if ($status === 'reviewed' && can('payroll.approve')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payroll/' . $run['id'] . '/transition')) ?>"><?= csrf_field() ?><input type="hidden" name="to" value="approved"><button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Approve</button></form>
        <?php endif; ?>
        <?php if ($status === 'approved' && can('payroll.finalize')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payroll/' . $run['id'] . '/transition')) ?>" data-confirm="Finalize <?= e($period->label()) ?> payroll? It will be locked: attendance and deductions for this month can no longer change, and advance settlements will be recorded."><?= csrf_field() ?><input type="hidden" name="to" value="finalized"><button class="btn btn-success" type="submit"><?= icon('lock', 'icon icon-sm') ?> Finalize Payroll</button></form>
        <?php endif; ?>
        <?php if ($locked && can('payslips.generate')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payslips/generate')) ?>"><?= csrf_field() ?><input type="hidden" name="run_id" value="<?= (int) $run['id'] ?>"><button class="btn" type="submit"><?= icon('file', 'icon icon-sm') ?> Generate Payslips</button></form>
        <?php endif; ?>
        <?php if ($locked && can('payslips.email')): ?>
            <a class="btn btn-primary" href="<?= e(url('/payslips/send', ['period' => $period->key()])) ?>"><?= icon('send', 'icon icon-sm') ?> Send Payslips</a>
        <?php endif; ?>
        <?php if (in_array($status, ['finalized', 'emailed'], true) && !$paidDone && can('payroll.mark_paid')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payroll/' . $run['id'] . '/transition')) ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap" data-confirm="Confirm salaries for <?= e($period->label()) ?> have been paid? Each salary will be recorded as an expense on the pay date below."><?= csrf_field() ?><input type="hidden" name="to" value="paid">
                <label class="check small" title="The date the salaries were actually paid — decides which month's expenses they appear in">Pay date <input type="date" name="pay_date" value="<?= e(date('Y-m-d')) ?>" required></label>
                <button class="btn" type="submit"><?= icon('check-circle', 'icon icon-sm') ?> Mark as Paid</button></form>
        <?php endif; ?>
        <?php if ($run && !$locked && can('payroll.calculate')): ?>
            <form class="inline-form" method="post" action="<?= e(url('/payroll/' . $run['id'] . '/discard')) ?>" style="margin-left:auto" data-confirm="Undo the <?= e($period->label()) ?> salary calculation? The month will show as not calculated. Attendance and salaries are not changed."><?= csrf_field() ?><button class="btn btn-danger" type="submit"><?= icon('x', 'icon icon-sm') ?> Undo calculation</button></form>
        <?php endif; ?>
        <?php if ($locked && can('payroll.reopen')): ?>
            <button class="btn btn-danger" type="button" data-open-dialog="reopen-dialog" style="margin-left:auto"><?= icon('unlock', 'icon icon-sm') ?> Reopen</button>
        <?php endif; ?>
        <?php if ($locked): ?><span class="muted small" style="<?= can('payroll.reopen') ? '' : 'margin-left:auto' ?>"><?= icon('lock', 'icon icon-sm') ?> Locked — attendance changes cannot alter this payroll.</span><?php endif; ?>
    </div>
</div>

<?php if (!$run): ?>
    <div class="card">
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'wallet', 'title' => 'Payroll has not been generated for this month.',
            'text' => $eligible . ' employee(s) are eligible for ' . $period->label() . '. Review attendance and leave first, then calculate.']) ?>
        <?php if (can('payroll.calculate')): ?>
        <div style="text-align:center;margin-top:-28px;padding-bottom:40px">
            <form method="post" action="<?= e(url('/payroll/calculate')) ?>" style="display:inline-flex;flex-direction:column;gap:8px;align-items:center"><?= csrf_field() ?><input type="hidden" name="period" value="<?= e($period->key()) ?>">
                <label class="check small"><input type="hidden" name="include_terminated" value="0"><input type="checkbox" name="include_terminated" value="1" checked> Include staff who left this month</label>
                <div><button class="btn btn-primary" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Calculate Payroll</button>
                <a class="btn" href="<?= e(url('/attendance', ['period' => $period->key()])) ?>">Review attendance</a></div>
            </form>
        </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <div class="grid grid-4 mb-3">
        <div class="card stat"><div class="stat-label">Gross salary</div><div class="stat-value"><?= e(money($run['total_gross'])) ?></div></div>
        <div class="card stat"><div class="stat-label">Total deductions</div><div class="stat-value"><?= e(money($run['total_deductions'])) ?></div></div>
        <div class="card stat"><div class="stat-label">Net salary</div><div class="stat-value" style="color:var(--primary)"><?= e(money($run['total_net'])) ?></div></div>
        <div class="card stat"><div class="stat-label">Employees</div><div class="stat-value"><?= (int) $run['employee_count'] ?></div><div class="stat-sub"><?= $warnings ? $warnings . ' with warnings' : 'No warnings' ?></div></div>
    </div>

    <div class="card">
        <form class="filters" method="get" action="<?= e(url('/payroll')) ?>">
            <input type="hidden" name="period" value="<?= e($period->key()) ?>">
            <div class="f-grow"><label for="search">Employee</label><input type="search" id="search" name="search" value="<?= e($filters['search']) ?>" placeholder="Name or employee ID"></div>
            <div class="f"><label for="department">Department</label><select id="department" name="department" data-autosubmit><option value="">All departments</option>
                <?php foreach ($departments as $d): ?><option value="<?= e($d) ?>"<?= selected($d, $filters['department']) ?>><?= e($d) ?></option><?php endforeach; ?></select></div>
            <div><button class="btn" type="submit">Filter</button></div>
        </form>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Employee</th><th>Department</th><th class="num">Salary</th><th class="num">Paid leave</th><th class="num">Unpaid</th><th class="num">Deductions</th><th class="num">Advance</th><th class="num">Net pay</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($items as $i):
                $w = json_decode((string) $i['warnings'], true) ?: [];
                $itemStatus = $i['emailed_at'] ? 'emailed' : ($locked && $i['payslip_path'] ? 'finalized' : $status);
                ?>
                <tr>
                    <td><div class="person" style="min-width:160px"><div><a class="name" href="<?= e(url('/payroll/items/' . $i['id'])) ?>"><?= e($i['employee_name']) ?></a><span class="sub"><?= e($i['employee_code']) ?><?php if ($w): ?> · <span style="color:var(--amber)" title="<?= e(implode("\n", $w)) ?>"><?= icon('alert', 'icon icon-sm') ?> <?= count($w) ?> warning<?= count($w) > 1 ? 's' : '' ?></span><?php endif; ?></span></div></div></td>
                    <td><?= e($i['department_name'] ?? '—') ?></td>
                    <td class="num"><?= e(money($i['gross_earnings'])) ?></td>
                    <td class="num"><?= e(days($i['paid_leave_days'])) ?><?php if ((float) ($i['exception_leave_days'] ?? 0) > 0): ?><div class="small" style="color:var(--purple)" title="Exception leave: paid, not from the balance">+<?= e(days($i['exception_leave_days'])) ?> exc.</div><?php endif; ?></td>
                    <td class="num"><?php if ((float) $i['total_unpaid_days'] > 0):
                        // show WHAT the unpaid days are made of, so HR can see it is not always "unpaid leave"
                        $parts = [];
                        if ((float) ($i['unpaid_leave_days'] ?? 0) > 0) { $parts[] = days($i['unpaid_leave_days']) . ' unpaid leave'; }
                        if ((float) ($i['absent_days'] ?? 0) > 0) { $parts[] = days($i['absent_days']) . ' absent'; }
                        if ((float) ($i['half_day_absent_days'] ?? 0) > 0) { $parts[] = days($i['half_day_absent_days']) . ' half-day absent'; }
                        if ((float) ($i['late_days'] ?? 0) > 0) { $parts[] = days($i['late_days']) . ' late arrivals'; }
                        if ((float) ($i['not_employed_days'] ?? 0) > 0) { $parts[] = days($i['not_employed_days']) . ' before joining / after exit'; }
                        $known = (float) ($i['unpaid_leave_days'] ?? 0) + (float) ($i['absent_days'] ?? 0) + (float) ($i['half_day_absent_days'] ?? 0) + (float) ($i['late_days'] ?? 0) + (float) ($i['not_employed_days'] ?? 0);
                        if ((float) $i['total_unpaid_days'] - $known > 0.01) { $parts[] = 'unmarked days (counted as absent)'; }
                        ?><span style="color:var(--red)"><?= e(days($i['total_unpaid_days'])) ?></span>
                        <?php if ($parts): ?><div class="small muted" style="white-space:normal;max-width:150px;line-height:1.3"><?= e(implode(' · ', $parts)) ?></div><?php endif; ?>
                    <?php else: ?>0<?php endif; ?></td>
                    <td class="num"><?= e(money(App\Support\Money::fromMinor(App\Support\Money::toMinor($i['total_deductions']) - App\Support\Money::toMinor($i['advance_deduction'])))) ?></td>
                    <td class="num"><?= (float) $i['advance_deduction'] > 0 ? e(money($i['advance_deduction'])) : '—' ?></td>
                    <td class="num strong"><?= e(money($i['net_salary'])) ?></td>
                    <td><?= status_badge($itemStatus) ?></td>
                    <td class="actions">
                        <a class="btn btn-xs" href="<?= e(url('/payroll/items/' . $i['id'])) ?>">View</a>
                        <?php if (!$locked && can('payroll.calculate')): ?><a class="btn btn-xs" href="<?= e(url('/payroll/adjustments', ['period' => $period->key(), 'employee_id' => $i['employee_id']])) ?>">Edit</a><?php endif; ?>
                        <?php if (can('payslips.view')): ?><a class="btn btn-xs" href="<?= e(url($locked ? '/payslips/' . $i['id'] . '/download' : '/payslips/' . $i['id'] . '/preview')) ?>" <?= $locked ? '' : 'target="_blank" rel="noopener"' ?>><?= $locked ? 'Payslip' : 'Preview' ?></a><?php endif; ?>
                        <?php if ($locked && can('payslips.email')): ?><a class="btn btn-xs" href="<?= e(url('/payslips/send', ['period' => $period->key(), 'item' => $i['id']])) ?>">Email</a><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$items): ?><tr><td colspan="10" class="muted" style="text-align:center;padding:30px">No employees match the filters.</td></tr><?php endif; ?>
            </tbody>
            <?php if ($items && !$query): ?>
            <tfoot><tr><td colspan="2">Total</td><td class="num"><?= e(money($run['total_gross'])) ?></td><td></td><td></td><td></td><td></td><td class="num"><?= e(money($run['total_net'])) ?></td><td colspan="2"></td></tr></tfoot>
            <?php endif; ?>
        </table></div>
    </div>
<?php endif; ?>

<?php if ($locked && can('payroll.reopen')): ?>
<dialog class="modal" id="reopen-dialog">
    <form method="post" action="<?= e(url('/payroll/' . $run['id'] . '/reopen')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Reopen <?= e($period->label()) ?> payroll</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="alert alert-warning"><?= icon('alert') ?><div>This unlocks a finalized payroll. Advance settlements recorded by it are reversed and generated payslips are invalidated. Payslips already emailed to employees are <b>not</b> recalled. The action is recorded in the audit log.</div></div>
            <div class="field"><label for="reason">Reason *</label><textarea id="reason" name="reason" required maxlength="255" placeholder="e.g. Correct attendance for 12 Sep (employee was on approved leave)"></textarea></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-danger" type="submit">Reopen payroll</button></div>
    </form>
</dialog>
<?php endif; ?>
