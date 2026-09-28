<div class="page-head"><div><h1>Settings</h1><p>Every business rule — working days, paid leave, currency — is configured here.</p></div></div>
<div class="grid grid-3">
    <?php foreach ($groups as $key => [$title, $desc, $ic]): ?>
        <a class="card" href="<?= e(url('/settings/' . $key)) ?>" style="display:flex;gap:14px;padding:18px;color:inherit;text-decoration:none">
            <span class="stat-icon tone-blue" style="width:40px;height:40px;border-radius:10px"><?= icon($ic) ?></span>
            <span><strong style="display:block"><?= e($title) ?></strong><span class="muted small"><?= e($desc) ?></span></span>
        </a>
    <?php endforeach; ?>
    <a class="card" href="<?= e(url('/users')) ?>" style="display:flex;gap:14px;padding:18px;color:inherit;text-decoration:none"><span class="stat-icon tone-purple" style="width:40px;height:40px;border-radius:10px"><?= icon('key') ?></span><span><strong style="display:block">Users &amp; roles</strong><span class="muted small">Logins, roles and permissions</span></span></a>
    <a class="card" href="<?= e(url('/holidays')) ?>" style="display:flex;gap:14px;padding:18px;color:inherit;text-decoration:none"><span class="stat-icon tone-purple" style="width:40px;height:40px;border-radius:10px"><?= icon('calendar') ?></span><span><strong style="display:block">Public holidays</strong><span class="muted small">Paid holidays calendar</span></span></a>
    <a class="card" href="<?= e(url('/settings/system')) ?>" style="display:flex;gap:14px;padding:18px;color:inherit;text-decoration:none"><span class="stat-icon tone-amber" style="width:40px;height:40px;border-radius:10px"><?= icon('refresh') ?></span><span><strong style="display:block">System update</strong><span class="muted small">Apply database updates after uploading a new version</span></span></a>
    <a class="card" href="<?= e(url('/settings/backups')) ?>" style="display:flex;gap:14px;padding:18px;color:inherit;text-decoration:none"><span class="stat-icon tone-green" style="width:40px;height:40px;border-radius:10px"><?= icon('database') ?></span><span><strong style="display:block">Backups</strong><span class="muted small">Download database backups</span></span></a>
    <?php if (App\Core\App::auth()->isSuperAdmin()): ?><a class="card" href="<?= e(url('/settings/data')) ?>" style="display:flex;gap:14px;padding:18px;color:inherit;text-decoration:none"><span class="stat-icon tone-red" style="width:40px;height:40px;border-radius:10px"><?= icon('trash') ?></span><span><strong style="display:block">Clear data</strong><span class="muted small">Remove test data after the testing phase (Super Admin)</span></span></a><?php endif; ?>
</div>
<div class="card mt-3">
    <div class="card-head"><div><h2>Scheduled tasks</h2><p>Run by cron (<code>bin/cron.php</code>) or automatically after page loads</p></div></div>
    <?php if (!$tasks): ?><div class="card-body muted">No scheduled task has run yet. See the deployment guide to set up the cron job.</div><?php else: ?>
    <table class="table table-compact"><thead><tr><th>Task</th><th>Last run</th><th>Result</th></tr></thead><tbody>
        <?php foreach ($tasks as $t): ?><tr><td><?= e(human_label($t['task_name'])) ?></td><td><?= format_datetime($t['last_run_at']) ?></td><td class="small muted"><?= e($t['last_status'] ?? '') ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
</div>
