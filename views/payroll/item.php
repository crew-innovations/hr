<?php
$earnings = array_filter($lines, fn ($l) => $l['kind'] === 'earning');
$deductions = array_filter($lines, fn ($l) => $l['kind'] === 'deduction');
$att = $snapshot['attendance'] ?? [];
$settings = $snapshot['settings'] ?? [];
$h = fn ($v) => days(App\Support\Days::fromHalves((int) $v));
?>
<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/payroll', ['period' => $item['period']])) ?>">Payroll <?= e(period_label($item['period'])) ?></a> / <?= e($item['employee_code']) ?></div>
        <h1><?= e($item['employee_name']) ?> <?= status_badge($item['run_status']) ?></h1>
        <p><?= e($item['designation'] ?? '') ?> · <?= e($item['department_name'] ?? '') ?> · <?= e(period_label($item['period'])) ?></p></div>
    <div class="page-actions">
        <?php if (!$locked && can('payroll.calculate')): ?>
            <a class="btn" href="<?= e(url('/payroll/adjustments', ['period' => $item['period'], 'employee_id' => $item['employee_id']])) ?>"><?= icon('sliders', 'icon icon-sm') ?> Earnings &amp; deductions</a>
            <form class="inline-form" method="post" action="<?= e(url('/payroll/items/' . $item['id'] . '/recalculate')) ?>"><?= csrf_field() ?><button class="btn" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Recalculate</button></form>
        <?php endif; ?>
        <?php if (can('payslips.view')): ?>
            <a class="btn btn-primary" href="<?= e(url($locked ? '/payslips/' . $item['id'] . '/download' : '/payslips/' . $item['id'] . '/preview')) ?>" <?= $locked ? '' : 'target="_blank" rel="noopener"' ?>><?= icon('file', 'icon icon-sm') ?> <?= $locked ? 'Download payslip' : 'Preview payslip' ?></a>
        <?php endif; ?>
    </div>
</div>

<?php foreach ($warnings as $w): ?><div class="alert alert-warning"><?= icon('alert') ?><div><?= e($w) ?></div></div><?php endforeach; ?>

<div class="grid grid-4 mb-3">
    <div class="card stat"><div class="stat-label">Gross earnings</div><div class="stat-value"><?= e(money($item['gross_earnings'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Total deductions</div><div class="stat-value"><?= e(money($item['total_deductions'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Net pay</div><div class="stat-value" style="color:var(--primary)"><?= e(money($item['net_salary'])) ?></div></div>
    <div class="card stat"><div class="stat-label">Days paid</div><div class="stat-value"><?= e(days($item['days_paid'])) ?> <span class="small muted">/ <?= e(days($item['working_days'])) ?></span></div></div>
</div>

<div class="grid grid-2">
    <div class="card">
        <div class="card-head"><h2>Earnings</h2></div>
        <table class="table"><tbody>
            <?php foreach ($earnings as $l): ?><tr><td><?= e($l['label']) ?></td><td class="num"><?= e(money($l['amount'])) ?></td></tr><?php endforeach; ?>
        </tbody><tfoot><tr><td>Gross earnings</td><td class="num"><?= e(money($item['gross_earnings'])) ?></td></tr></tfoot></table>
    </div>
    <div class="card">
        <div class="card-head"><h2>Deductions</h2></div>
        <table class="table"><tbody>
            <?php foreach ($deductions as $l): ?><tr><td><?= e($l['label']) ?></td><td class="num"><?= e(money($l['amount'])) ?></td></tr><?php endforeach; ?>
            <?php if ((float) $item['rounding_adjustment'] != 0): ?><tr><td>Rounding adjustment</td><td class="num"><?= e(money(App\Support\Money::fromMinor(-App\Support\Money::toMinor($item['rounding_adjustment'])))) ?></td></tr><?php endif; ?>
            <?php if (!$deductions): ?><tr><td class="muted" colspan="2">No deductions</td></tr><?php endif; ?>
        </tbody><tfoot><tr><td>Total deductions</td><td class="num"><?= e(money($item['total_deductions'])) ?></td></tr></tfoot></table>
    </div>
</div>

<div class="grid grid-2 mt-3">
    <div class="card">
        <div class="card-head"><div><h2>Attendance &amp; leave used</h2><p>Snapshot taken at calculation</p></div></div>
        <div class="card-body">
            <dl class="dl" style="grid-template-columns:1fr auto">
                <dt>Working days (divisor)</dt><dd class="num"><?= e(days($item['working_days'])) ?></dd>
                <dt>Present days</dt><dd class="num"><?= e(days($item['present_days'])) ?></dd>
                <dt>Paid leave used</dt><dd class="num"><?= e(days($item['paid_leave_days'])) ?></dd>
                <?php if ((float) ($item['exception_leave_days'] ?? 0) > 0): ?><dt>Exception leave (paid, not from balance)</dt><dd class="num"><?= e(days($item['exception_leave_days'])) ?></dd><?php endif; ?>
                <dt>Unpaid leave</dt><dd class="num"><?= e(days($item['unpaid_leave_days'])) ?></dd>
                <dt>Absent days</dt><dd class="num"><?= e(days($item['absent_days'])) ?></dd>
                <dt>Half day absent (deducted)</dt><dd class="num"><?= e(days($item['half_day_absent_days'])) ?></dd>
                <dt>Late arrivals charged</dt><dd class="num"><?= e(days($item['late_days'])) ?></dd>
                <dt>Not employed (before joining / after exit)</dt><dd class="num"><?= e(days($item['not_employed_days'])) ?></dd>
                <dt>Unmarked working days</dt><dd class="num"><?= e(days($item['unmarked_days'])) ?> <span class="muted small">(<?= e(($settings['unmarked_attendance'] ?? 'present') === 'absent' ? 'deducted' : 'treated as present') ?>)</span></dd>
                <dt class="strong" style="color:var(--text)">Total unpaid days</dt><dd class="num strong"><?= e(days($item['total_unpaid_days'])) ?></dd>
            </dl>
            <?php $problems = $att['problem_days'] ?? []; if ($problems): ?>
            <details style="margin-top:10px"<?= (float) $item['total_unpaid_days'] > 0 ? ' open' : '' ?>>
                <summary class="strong" style="cursor:pointer;color:#b45309"><?= icon('alert', 'icon icon-sm') ?> Which days caused deductions (<?= count($problems) ?>) — check these if an employee should not have any</summary>
                <table class="table table-compact mt-1">
                    <thead><tr><th>Date</th><th>Marked as</th><th>From</th><th>Note</th><th></th></tr></thead>
                    <tbody><?php foreach ($problems as $pd): ?>
                        <tr><td class="nowrap"><?= e(format_date($pd['date'], 'D, d M')) ?></td>
                            <td><?= e($pd['what']) ?></td>
                            <td class="small muted"><?= e(['remote' => 'Tracker', 'auto' => 'Auto-absent', 'web' => 'Office sign-in', 'manual' => 'HR', 'import' => 'Import', '' => '—'][$pd['source'] ?? ''] ?? e($pd['source'])) ?></td>
                            <td class="small muted" style="max-width:220px;white-space:normal"><?= e($pd['note'] ?? '') ?></td>
                            <td><a class="btn btn-xs" href="<?= e(url('/employees/' . $item['employee_id'], ['tab' => 'attendance'])) ?>#att-<?= e($pd['date']) ?>"><?= icon('edit', 'icon icon-sm') ?> Fix</a></td></tr>
                    <?php endforeach; ?></tbody>
                </table>
                <p class="small muted">If a day here is wrong, fix it on the employee&rsquo;s Attendance tab, then press <b>Recalculate</b> above — payroll always follows the attendance page. If you already fixed attendance, just press <b>Recalculate</b>.</p>

            </details>
            <?php endif; ?>
            <dl class="dl" style="grid-template-columns:1fr auto">
                <dt>Leave balance (available → remaining)</dt><dd class="num"><?= e(days($item['leave_balance_opening'])) ?> → <?= e(days($item['leave_balance_closing'])) ?></dd>
            </dl>
        </div>
    </div>
    <div class="card">
        <div class="card-head"><div><h2>How it was calculated</h2><p>Values frozen for this payslip</p></div></div>
        <div class="card-body">
            <dl class="dl" style="grid-template-columns:1fr auto">
                <dt>Salary structure effective from</dt><dd class="num"><?= format_date($snapshot['salary_structure']['effective_from'] ?? null) ?></dd>
                <dt>Deduction base (<?= e(($settings['deduction_base'] ?? 'basic') === 'basic' ? 'basic salary' : 'basic + allowances') ?>)</dt><dd class="num"><?= e(money($snapshot['deduction_base_amount'] ?? $item['basic_salary'])) ?></dd>
                <dt>Daily salary = base ÷ <?= e(days($item['working_days'])) ?></dt><dd class="num"><?= e(currency_symbol() . ' ' . number_format((float) $item['daily_rate'], 4)) ?></dd>
                <dt>Attendance deduction = daily × <?= e(days($item['total_unpaid_days'])) ?></dt><dd class="num"><?= e(money($item['attendance_deduction'])) ?></dd>
                <dt>Calculation method</dt><dd class="num"><?= e(human_label((string) ($settings['salary_calculation_method'] ?? 'fixed_days'))) ?></dd>
                <dt>Net rounding</dt><dd class="num"><?= e(human_label((string) ($settings['net_rounding'] ?? 'none'))) ?></dd>
                <dt>Payment</dt><dd class="num"><?= e(human_label((string) $item['payment_method'])) ?><?= $item['bank_name'] ? ' · ' . e($item['bank_name']) : '' ?></dd>
            </dl>
            <p class="help mt-2">The deduction is computed as one exact fraction and rounded once to the paisa.</p>
        </div>
    </div>
</div>

<?php if (can('payroll.calculate')): ?>
<div class="card mt-3">
    <div class="card-head"><div><h2>Issue a correction credit</h2><p>Refund a wrong deduction in a later payroll — optionally notify the employee with an apology</p></div></div>
    <div class="card-body">
        <form method="post" action="<?= e(url('/payroll/items/' . $item['id'] . '/correction')) ?>" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;align-items:end"><?= csrf_field() ?>
            <div class="field"><label>Amount to credit</label><input name="amount" type="number" step="0.01" min="0" required placeholder="e.g. the wrong deduction"></div>
            <div class="field"><label>Add to payroll</label><input name="period" type="month" value="<?= e($nextPeriod) ?>" required></div>
            <div class="field" style="grid-column:1/-1"><label>Reason (shown to the employee)</label><input name="reason" maxlength="255" value="Refund of an incorrect deduction" required></div>
            <label class="check"><input type="checkbox" name="notify" value="1" checked> Notify the employee (portal + email apology)</label>
            <div><button class="btn btn-primary" type="submit"><?= icon('check', 'icon icon-sm') ?> Issue credit</button></div>
        </form>
        <p class="help mt-2">The amount is added as an earning on the chosen month&rsquo;s payroll, so it is paid in that run. If &ldquo;notify&rdquo; is on, the employee gets a portal notice and an apology email, and the pending credit shows on their portal.</p>
    </div>
</div>
<?php endif; ?>

<?php if ($adjustments): ?>
<div class="card mt-3">
    <div class="card-head"><h2>Earnings &amp; deductions entered for this month</h2></div>
    <table class="table"><thead><tr><th>Type</th><th>Reason</th><th class="num">Amount</th><th>Notes</th><th>By</th></tr></thead><tbody>
        <?php foreach ($adjustments as $a): ?><tr><td><?= e(human_label($a['type'])) ?></td><td><?= e($a['reason']) ?></td><td class="num"><?= e(money($a['amount'])) ?></td><td class="muted"><?= e($a['notes'] ?? '') ?></td><td class="muted"><?= e($a['created_by_name'] ?? '') ?></td></tr><?php endforeach; ?>
    </tbody></table>
</div>
<?php endif; ?>

<form class="card mt-3" method="post" action="<?= e(url('/payroll/items/' . $item['id'] . '/remarks')) ?>">
    <?= csrf_field() ?>
    <div class="card-head"><h2>Internal remarks</h2></div>
    <div class="card-body"><textarea name="remarks" maxlength="500" <?= $locked || !can('payroll.calculate') ? 'disabled' : '' ?> placeholder="Notes for reviewers (not shown on the payslip)"><?= e($item['remarks'] ?? '') ?></textarea></div>
    <?php if (!$locked && can('payroll.calculate')): ?><div class="form-actions"><button class="btn" type="submit">Save remarks</button></div><?php endif; ?>
</form>
