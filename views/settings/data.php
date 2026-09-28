<?php /** Clear test data (Super Admin). @var array<string,int> $counts */ ?>
<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/settings')) ?>">Settings</a> / Clear data</div><h1>Clear data</h1>
    <p>Use this when testing is finished, to start fresh. A <b>full backup</b> (database + files) is taken automatically first, so nothing is lost for good.</p></div></div>

<div class="grid grid-2">
<div class="card">
    <div class="card-head"><h2>Currently stored</h2></div>
    <table class="table table-compact"><tbody>
        <?php foreach ($counts as $label => $n): ?><tr><td><?= e($label) ?></td><td class="num strong"><?= number_format($n) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <p class="small muted" style="padding:10px 20px;margin:0">Always kept: settings, admin / HR logins, roles, departments, leave types, holidays, allowance types, biometric devices, API keys and backups.</p>
</div>

<form class="card" method="post" action="<?= e(url('/settings/data/clear')) ?>" data-confirm="This permanently clears the selected data (a backup is taken first). Continue?">
    <?= csrf_field() ?>
    <div class="card-head"><h2>What to clear</h2></div>
    <div class="card-body">
        <label class="check" style="align-items:flex-start;margin-bottom:12px"><input type="radio" name="mode" value="activity" checked>
            <span><b>Activity only — keep employees</b><br><span class="small muted">Attendance, sign-in log and selfies, leave balances and requests, payroll, payslips, advances, allowance claims, notifications, email and Slack logs. Employees, their profiles, documents, salaries and logins stay.</span></span></label>
        <label class="check" style="align-items:flex-start;margin-bottom:12px"><input type="radio" name="mode" value="everything">
            <span><b>Everything — fresh start</b><br><span class="small muted">All of the above <b>plus all employees</b> with their documents, photos, selfies, salaries, allowances and employee logins. Admin / HR logins are kept.</span></span></label>
        <label class="check"><input type="checkbox" name="clear_audit" value="1"> <span>Also reset the audit log (one entry recording this clean-up is kept)</span></label>
        <div class="form-grid mt-3">
            <div class="field"><label for="confirm">Type <b>CLEAR</b> to confirm</label><input id="confirm" name="confirm" required autocomplete="off" class="<?= has_error('confirm') ?>"><?= error_for('confirm') ?></div>
            <div class="field"><label for="password">Your password</label><input id="password" type="password" name="password" required autocomplete="current-password" class="<?= has_error('password') ?>"><?= error_for('password') ?></div>
        </div>
    </div>
    <div class="form-actions"><a class="btn" href="<?= e(url('/settings')) ?>">Cancel</a><button class="btn btn-danger" type="submit"><?= icon('trash', 'icon icon-sm') ?> Back up &amp; clear data</button></div>
</form>
</div>
