<?php if (!empty($remoteToday)): ?><div class="alert alert-info"><?= icon('monitor') ?><div><b>You work from home today.</b> Open Crew on your computer (Google Chrome or Microsoft Edge) and use the <a href="<?= e(url('/portal/tracker')) ?>"><b>Time tracker</b></a> instead of signing in here.</div></div><?php endif; ?>
<?= \App\Core\View::partial('portal/_punch', ['ctx' => $ctx, 'employee' => $employee]) ?>

<h2 class="section" style="display:flex;justify-content:space-between;align-items:center">
    <span><?= e($period->label()) ?></span>
    <span><?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/portal/attendance', 'query' => []]) ?></span>
</h2>
<div class="tiles mb-2">
    <div class="tile"><div class="t-label">Paid leave used</div><div class="t-value"><?= e(days($leave['used'])) ?></div><div class="t-sub">of <?= e(days($leave['available'])) ?></div></div>
    <div class="tile"><div class="t-label">Unpaid leave</div><div class="t-value"><?= e(days($leave['unpaid'])) ?></div><div class="t-sub">days</div></div>
</div>
<p class="small muted" style="margin:0 4px 8px">Forgot to sign out, or something is wrong? <a href="<?= e(url('/portal/leave?tab=fix')) ?>"><b>Fix my attendance</b></a></p>
<div class="card"><?= \App\Core\View::partial('partials/employee-month', ['period' => $period, 'records' => $records, 'employee' => $employee]) ?></div>

<?php if ($punches): ?>
<h2 class="section">Recent sign-ins</h2>
<div class="card">
    <?php foreach ($punches as $p): ?>
        <div class="list-item"><span class="stat-icon tone-<?= $p['result'] === 'accepted' ? 'green' : 'red' ?>"><?= icon($p['punch_type'] === 'in' ? 'fingerprint' : 'logout') ?></span>
            <span class="li-main"><span class="li-title"><?= $p['punch_type'] === 'in' ? 'Sign in' : 'Sign out' ?> · <?= e(format_datetime($p['punched_at'])) ?></span>
            <span class="li-sub"><?= $p['result'] === 'accepted' ? 'Accepted' : e('Rejected: ' . $p['reject_reason']) ?></span></span></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
