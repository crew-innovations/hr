<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/settings')) ?>">Settings</a> / Backups</div><h1>Database backups</h1><p>Compressed SQL dumps stored privately in <code>storage/backups</code>. Keep copies off the server too.</p></div>
    <div class="page-actions"><form method="post" action="<?= e(url('/settings/backups')) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><?= icon('database', 'icon icon-sm') ?> Create backup now</button></form></div></div>
<div class="card">
    <?php if (!$backups): ?><?= \App\Core\View::partial('partials/empty', ['icon' => 'database', 'title' => 'No backups yet', 'text' => 'A backup is created daily by the scheduled task, or create one now.']) ?>
    <?php else: ?>
    <table class="table"><thead><tr><th>File</th><th class="num">Size</th><th>Created</th><th></th></tr></thead><tbody>
        <?php foreach ($backups as $b): ?><tr><td><?= e($b['name']) ?></td><td class="num"><?= e(number_format($b['size'] / 1024, 1)) ?> KB</td><td><?= e(date('d M Y, h:i A', $b['time'])) ?></td><td class="actions"><a class="btn btn-xs" href="<?= e(url('/settings/backups/' . $b['name'])) ?>"><?= icon('download', 'icon icon-sm') ?> Download</a></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
</div>
