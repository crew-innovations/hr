<div class="page-head"><div><h1>Hello, <?= e(explode(' ', $employee['full_name'])[0]) ?></h1><p><?= e($employee['designation'] ?? '') ?> · <?= e($employee['department'] ?? '') ?> · <?= e($employee['employee_code']) ?></p></div></div>
<div class="grid grid-3">
    <div class="card stat"><div class="stat-label"><span class="stat-icon tone-green"><?= icon('calendar-check') ?></span> Today</div><div class="stat-value" style="font-size:20px"><?= $today ? e(App\Models\AttendanceStatus::meta($today['status'])['label']) : 'Not marked yet' ?></div></div>
    <div class="card stat"><div class="stat-label"><span class="stat-icon tone-blue"><?= icon('leave') ?></span> Paid leave this month</div><div class="stat-value"><?= e(days($leave['remaining'])) ?> <span class="small muted">remaining</span></div><div class="stat-sub">Allocation <?= e(days($leave['available'])) ?> · Used <?= e(days($leave['used'])) ?></div></div>
    <div class="card stat"><div class="stat-label"><span class="stat-icon tone-amber"><?= icon('coins') ?></span> Advance balance</div><div class="stat-value"><?= e(money(App\Support\Money::fromMinor(array_sum(array_map(fn ($a) => App\Support\Money::toMinor($a['remaining']), $advances))))) ?></div></div>
</div>
<div class="card mt-3"><div class="card-head"><h2>Latest payslips</h2><a class="btn btn-sm" href="<?= e(url('/portal/payslips')) ?>">All payslips</a></div>
    <?php if (!$payslips): ?><div class="card-body muted">No payslips yet.</div><?php else: ?>
    <table class="table"><tbody><?php foreach ($payslips as $p): ?><tr><td class="strong"><?= e(period_label($p['period'])) ?></td><td class="num"><?= e(money($p['net_salary'])) ?></td><td class="actions"><a class="btn btn-xs" href="<?= e(url('/portal/payslips/' . $p['id'] . '/download')) ?>"><?= icon('download', 'icon icon-sm') ?> Download</a></td></tr><?php endforeach; ?></tbody></table>
    <?php endif; ?></div>
