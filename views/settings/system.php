<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/settings')) ?>">Settings</a> / System update</div><h1>System update</h1><p>After uploading a new version, apply its database changes here. A backup is taken automatically first.</p></div></div>
<div class="grid grid-main">
    <div class="card">
        <div class="card-head"><h2>Database</h2></div>
        <div class="card-body">
            <?php if ($pending): ?>
                <div class="alert alert-warning"><?= icon('alert') ?><div><b><?= count($pending) ?> update(s) waiting:</b> <?= e(implode(', ', $pending)) ?></div></div>
                <form method="post" action="<?= e(url('/settings/system/update')) ?>" data-confirm="Back up the database and apply the update now?"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><?= icon('refresh', 'icon icon-sm') ?> Back up &amp; update database</button></form>
            <?php else: ?>
                <div class="alert alert-success"><?= icon('check-circle') ?><div>The database is up to date.</div></div>
            <?php endif; ?>
        </div>
        <table class="table table-compact"><thead><tr><th>Applied update</th><th>Date</th></tr></thead><tbody>
            <?php foreach ($applied as $m): ?><tr><td><?= e($m['migration']) ?></td><td><?= format_datetime($m['applied_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table>
    </div>
    <div class="card"><div class="card-head"><h2>Environment</h2></div><div class="card-body">
        <dl class="dl" style="grid-template-columns:130px 1fr"><dt>App version</dt><dd><?= e($version) ?></dd><dt>PHP</dt><dd><?= e($php) ?></dd><dt>Database</dt><dd><?= e($db) ?></dd><dt>Your IP</dt><dd><code><?= e($ip) ?></code></dd></dl>
    </div></div>
</div>
