<?php if (!empty($trackerUpdate)): ?><a class="alert alert-warning" style="display:flex;text-decoration:none" href="<?= e(url('/portal/tracker-app')) ?>"><?= icon('download') ?><div><b>New Crew Tracker available.</b> Your tracker app is old. Tap here to download the new one, unzip it and open <b>Start Crew Tracker</b> — your token is kept.</div></a><?php endif; ?>
<?php if (!empty($remoteToday)): ?><div class="alert alert-info"><?= icon('monitor') ?><div><b>You work from home today.</b> Open the <b>Crew Tracker</b> app on your computer and press <b>Start</b> — it records your time and attendance automatically. You do not sign in here.</div></div><?php endif; ?>
<?php if (!empty($srmCard)): $t = $srmCard['today'] ?? null; ?>
<div class="card" style="margin-bottom:14px"><div class="card-body">
    <div class="strong mb-1"><?= icon('trending', 'icon icon-sm') ?> Sales target</div>
    <?php if ($t && (int) ($t['target'] ?? 0) > 0): $tg = (int) $t['target']; $sent = (int) ($t['submitted'] ?? 0); $left = max(0, $tg - $sent); $pct = $tg > 0 ? min(100, (int) round($sent * 100 / $tg)) : 0; ?>
        <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:baseline">
            <div style="font-size:26px"><b><?= $sent ?></b> <span class="muted">/ <?= $tg ?></span></div>
            <div class="small"><?= $left > 0 ? '<b>' . $left . '</b> still to send today' : 'Target complete — great job! 🎉' ?></div>
            <?php if (!empty($t['deadlineTime'])): ?><div class="small muted">Deadline <?= e((string) $t['deadlineTime']) ?><?= !empty($t['extended']) ? ' (extended)' : '' ?></div><?php endif; ?>
        </div>
        <div style="height:8px;border-radius:5px;background:var(--border,#eee);overflow:hidden;margin-top:8px"><div style="height:100%;width:<?= $pct ?>%;background:<?= $left > 0 ? '#2d6cdf' : '#128a3a' ?>"></div></div>
        <p class="small muted" style="margin:8px 0 0">You can sign out once the target is reached (or after the deadline / extra time).</p>
    <?php else: ?>
        <p class="small muted" style="margin:0">No sales target set for today.</p>
    <?php endif; ?>
    <?php if ((int) $srmCard['warnings'] > 0 || (int) $srmCard['half_days'] > 0): ?>
        <p class="small" style="margin:8px 0 0">This month: <b><?= (int) $srmCard['warnings'] ?></b> warning(s)<?= (int) $srmCard['half_days'] > 0 ? ', <b>' . (int) $srmCard['half_days'] . '</b> half day(s)' : '' ?>.</p>
    <?php endif; ?>
</div></div>
<?php endif; ?>
<?php if (!empty($trackerAllowed)): ?>
<div class="card" id="tracker-setup" style="margin-bottom:14px"><div class="card-body">
    <div class="strong mb-1"><?= icon('monitor', 'icon icon-sm') ?> Crew Tracker (work from home)</div>
    <p class="small" style="margin:0 0 8px">On your work-from-home day your time is recorded by the Crew Tracker app on your computer, with the same office timings. Set it up once:</p>
    <ol class="small" style="margin:0 0 10px 18px">
        <li><a href="<?= e(url('/portal/tracker-app')) ?>"><b>Download Crew Tracker</b></a> on your computer, unzip it and open <b>Start Crew Tracker</b> (or CrewTracker.exe).</li>
        <li>Site address: <code><?= e(rtrim((string) \App\Core\Config::get('app.url'), '/')) ?></code></li>
        <li>Press <b>Get my token</b> below and paste it in the app, then press <b>Start</b>.</li>
    </ol>
    <?php if (!empty($trackerToken)): ?>
        <div class="alert alert-success" style="margin:0 0 8px"><div style="flex:1"><b>Your token (shown only once — copy it now):</b>
            <code style="display:block;word-break:break-all;margin-top:6px;padding:8px;background:#fff;border:1px solid var(--border);border-radius:6px"><?= e($trackerToken) ?></code></div></div>
    <?php elseif (!empty($trackerAgent)): ?>
        <div class="small muted" style="margin-bottom:8px">✓ Tracker already set up<?= $trackerAgent['last_seen_at'] ? ' · last seen ' . e(date('d M, h:i A', strtotime($trackerAgent['last_seen_at']))) : '' ?>. Get a new token only if you changed computer or lost it.</div>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/portal/tracker-token')) ?>"<?= !empty($trackerAgent) ? ' data-confirm="Get a new token? The old one stops working."' : '' ?>><?= csrf_field() ?>
        <button class="btn btn-primary btn-sm" type="submit"><?= icon('key', 'icon icon-sm') ?> <?= !empty($trackerAgent) ? 'Get a new token' : 'Get my token' ?></button></form>
</div></div>
<?php endif; ?>
<?= \App\Core\View::partial('portal/_punch', ['ctx' => $ctx, 'employee' => $employee]) ?>

<h2 class="section" style="display:flex;justify-content:space-between;align-items:center">
    <span><?= e($period->label()) ?></span>
    <span><?= \App\Core\View::partial('partials/month-nav', ['period' => $period, 'path' => '/portal/attendance', 'query' => []]) ?></span>
</h2>
<div class="tiles mb-2">
    <div class="tile"><div class="t-label">Paid leave used</div><div class="t-value"><?= e(days($leave['used'])) ?></div><div class="t-sub">of <?= e(days($leave['available'])) ?></div></div>
    <div class="tile"><div class="t-label">Absence &amp; Unpaid Leave</div><div class="t-value"><?= e(days($absenceDays)) ?></div><div class="t-sub">days</div></div>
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
