<?php
use App\Support\SvgChart;
/** @var array $s */
$a = $s['attendance'];
$p = $s['payroll'];
$run = $s['run'];
$maxDept = max(1, ...array_map(fn ($d) => (int) $d['c'], $s['departments'] ?: [['c' => 1]]));
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<div class="page-head">
    <div>
        <h1><?= e($greeting . ', ' . explode(' ', (string) auth_user()['name'])[0]) ?></h1>
        <p><?= e(date('l, d F Y')) ?> · Payroll month <?= e($s['period']->label()) ?></p>
    </div>
    <div class="page-actions">
        <?php if (can('attendance.edit')): ?><a class="btn" href="<?= e(url('/attendance/day')) ?>"><?= icon('calendar-check', 'icon icon-sm') ?> Mark today's attendance</a><?php endif; ?>
        <?php if (can('payroll.view')): ?><a class="btn btn-primary" href="<?= e(url('/payroll')) ?>"><?= icon('wallet', 'icon icon-sm') ?> Open payroll</a><?php endif; ?>
    </div>
</div>

<div class="grid grid-4">
    <div class="card stat">
        <div class="stat-label"><span class="stat-icon tone-blue"><?= icon('users') ?></span> Employees</div>
        <div class="stat-value"><?= (int) $s['employees']['total'] ?></div>
        <div class="stat-sub"><?= (int) $s['employees']['active'] ?> active · <?= (int) $s['employees']['inactive'] ?> inactive</div>
    </div>
    <div class="card stat">
        <div class="stat-label"><span class="stat-icon tone-green"><?= icon('calendar-check') ?></span> Present today</div>
        <div class="stat-value"><?= (int) $a['present'] ?></div>
        <div class="stat-sub"><?= $a['is_working_day'] ? (int) $a['unmarked'] . ' not yet marked' : 'Non-working day' ?></div>
    </div>
    <div class="card stat">
        <div class="stat-label"><span class="stat-icon tone-purple"><?= icon('wallet') ?></span> <?= e($s['period']->label()) ?> net payroll</div>
        <div class="stat-value"><?= e(money($p['net'])) ?></div>
        <div class="stat-sub"><?= $run ? 'Status: ' . e(ucfirst($run['status'])) : 'Not calculated yet' ?></div>
    </div>
    <div class="card stat">
        <div class="stat-label"><span class="stat-icon tone-amber"><?= icon('coins') ?></span> Outstanding advances</div>
        <div class="stat-value"><?= e(money($s['advances']['outstanding'])) ?></div>
        <div class="stat-sub"><?= (int) $s['advances']['count'] ?> active · <?= e(money($s['advances']['month_settlements'])) ?> this month</div>
    </div>
</div>

<div class="grid grid-main mt-3">
    <div class="card">
        <div class="card-head">
            <div><h2>Today's attendance</h2><p><?= e(date('d M Y')) ?></p></div>
            <?php if (can('attendance.view')): ?><a class="btn btn-sm" href="<?= e(url('/attendance')) ?>">Monthly view</a><?php endif; ?>
        </div>
        <div class="mini-stats" style="border-top:0">
            <div><b><?= (int) $a['present'] ?></b><span>Present</span></div>
            <div><b><?= (int) $a['absent'] ?></b><span>Absent</span></div>
            <div><b><?= (int) $a['leave'] ?></b><span>On leave</span></div>
            <div><b><?= (int) $a['half_day'] ?></b><span>Half day</span></div>
        </div>
        <div class="card-body" style="border-top:1px solid var(--border);padding-bottom:6px">
            <h3 class="mb-2">Last 14 days</h3>
            <?= SvgChart::stackedBars(
                array_column($s['trend'], 'date'),
                [
                    ['name' => 'Present', 'var' => '--series-1', 'values' => array_column($s['trend'], 'present')],
                    ['name' => 'Absent', 'var' => '--series-2', 'values' => array_column($s['trend'], 'absent')],
                    ['name' => 'Leave', 'var' => '--series-3', 'values' => array_column($s['trend'], 'leave')],
                    ['name' => 'Half day absent', 'var' => '--series-4', 'values' => array_column($s['trend'], 'half_day')],
                ],
                230, '', 720
            ) ?>
        </div>
        <div class="legend">
            <span><i style="background:var(--series-1)"></i>Present</span>
            <span><i style="background:var(--series-2)"></i>Absent</span>
            <span><i style="background:var(--series-3)"></i>Leave</span>
            <span><i style="background:var(--series-4)"></i>Half day absent</span>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><div><h2>Payroll — <?= e($s['period']->label()) ?></h2><p><?= $run ? (int) $run['employee_count'] . ' employees' : 'Not calculated' ?></p></div><?= $run ? status_badge($run['status']) : '' ?></div>
        <div class="card-body">
            <dl class="dl" style="grid-template-columns:1fr auto">
                <dt>Total gross salary</dt><dd class="num"><?= e(money($p['gross'])) ?></dd>
                <dt>Total deductions</dt><dd class="num"><?= e(money($p['deductions'])) ?></dd>
                <dt class="strong" style="color:var(--text)">Total net salary</dt><dd class="num strong"><?= e(money($p['net'])) ?></dd>
            </dl>
            <hr>
            <dl class="dl" style="grid-template-columns:1fr auto">
                <dt>Pending payroll runs</dt><dd class="num"><?= (int) $p['pending'] ?></dd>
                <dt>Finalized payroll runs</dt><dd class="num"><?= (int) $p['finalized'] ?></dd>
                <dt>Advance settlements this month</dt><dd class="num"><?= e(money($s['advances']['month_settlements'])) ?></dd>
            </dl>
        </div>
        <?php if (can('payroll.view')): ?>
        <div class="card-foot"><a href="<?= e(url('/payroll')) ?>" class="strong"><?= $run ? 'Review payroll' : 'Calculate payroll' ?> →</a></div>
        <?php endif; ?>
    </div>
</div>

<div class="grid grid-3 mt-3">
    <div class="card">
        <div class="card-head"><div><h2>Net payroll by month</h2><p>Last <?= count($s['payrollTrend']) ?> payroll runs</p></div></div>
        <div class="card-body">
            <?php if ($s['payrollTrend']): ?>
                <?= SvgChart::bars(
                    array_map(fn ($r) => (new DateTimeImmutable($r['period'] . '-01'))->format('M y'), $s['payrollTrend']),
                    array_map(fn ($r) => (float) $r['total_net'], $s['payrollTrend']),
                    array_map(fn ($r) => period_label($r['period']) . ' — Net ' . money($r['total_net']) . ' (' . $r['status'] . ')', $s['payrollTrend']),
                    200
                ) ?>
            <?php else: ?>
                <p class="muted">No payroll has been calculated yet.</p>
            <?php endif; ?>
        </div>
    </div>
    <div class="card">
        <div class="card-head"><div><h2>Employees by department</h2><p>Active employees</p></div></div>
        <div class="card-body">
            <ul class="bar-list">
                <?php foreach ($s['departments'] as $d): ?>
                    <li><div class="bl-top"><span><?= e($d['name']) ?></span><span class="strong"><?= (int) $d['c'] ?></span></div>
                        <div class="bl-track"><div class="bl-fill" style="width:<?= round((int) $d['c'] / $maxDept * 100) ?>%"></div></div></li>
                <?php endforeach; ?>
                <?php if (!$s['departments']): ?><li class="muted">No employees yet.</li><?php endif; ?>
            </ul>
        </div>
    </div>
    <div class="card">
        <div class="card-head"><div><h2>Recent activity</h2><p>From the audit log</p></div><?php if (can('audit_logs.view')): ?><a class="btn btn-sm" href="<?= e(url('/audit-logs')) ?>">View all</a><?php endif; ?></div>
        <ul class="activity">
            <?php foreach ($s['recentActivity'] as $act): ?>
                <li><span class="dotc"></span><div><p><?= e($act['description'] ?: $act['action']) ?></p><small><?= e($act['user_name'] ?? 'System') ?> · <?= format_datetime($act['created_at']) ?></small></div></li>
            <?php endforeach; ?>
            <?php if (!$s['recentActivity']): ?><li class="muted">No activity yet.</li><?php endif; ?>
        </ul>
    </div>
</div>
