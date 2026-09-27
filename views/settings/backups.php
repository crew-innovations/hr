<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/settings')) ?>">Settings</a> / Backups</div><h1>Backups</h1><p>Stored privately in <code>storage/backups</code>. A database backup runs automatically every day; download a <b>full backup</b> regularly and keep it off the server (Google Drive, external disk).</p></div>
    <div class="page-actions"><form method="post" action="<?= e(url('/settings/backups')) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><?= icon('database', 'icon icon-sm') ?> Back up database now</button></form></div></div>
<div class="card mb-3">
    <form method="post" action="<?= e(url('/settings/backups/full')) ?>" class="card-body" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap">
        <?= csrf_field() ?>
        <div style="flex:1;min-width:260px"><h2 style="margin:0 0 4px">Full backup (database + files)</h2><p class="small muted" style="margin:0">One zip with the database and every stored file: documents, profile photos, allowance receipts, payslip PDFs. Your <code>.env</code> file is not included — keep a copy of it separately.</p>
            <label class="check mt-1 small"><input type="checkbox" name="include_selfies" value="1" checked> Include attendance sign-in selfies (larger file)</label></div>
        <button class="btn btn-primary" type="submit"><?= icon('download', 'icon icon-sm') ?> Create full backup</button>
    </form>
</div>
<div class="card">
    <?php if (!$backups): ?><?= \App\Core\View::partial('partials/empty', ['icon' => 'database', 'title' => 'No backups yet', 'text' => 'A backup is created daily by the scheduled task, or create one now.']) ?>
    <?php else: ?>
    <table class="table"><thead><tr><th>File</th><th class="num">Size</th><th>Created</th><th></th></tr></thead><tbody>
        <?php foreach ($backups as $b): ?><tr><td><?= e($b['name']) ?> <?= $b['full'] ? '<span class="badge badge-purple">Full</span>' : '<span class="badge badge-gray">Database</span>' ?></td><td class="num"><?= $b['size'] > 1048576 ? e(number_format($b['size'] / 1048576, 1)) . ' MB' : e(number_format($b['size'] / 1024, 1)) . ' KB' ?></td><td><?= e(date('d M Y, h:i A', $b['time'])) ?></td><td class="actions"><a class="btn btn-xs" href="<?= e(url('/settings/backups/' . $b['name'])) ?>"><?= icon('download', 'icon icon-sm') ?> Download</a></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
</div>

<div class="alert alert-info mt-3"><?= icon('info') ?><div><b>Records kept:</b> attendance, leave, payroll, payslips, allowances and the audit log are never deleted automatically. Sign-in selfies are kept for at least 180 days (Settings → Attendance sign-in). Database backups: the last <?= (int) \App\Core\Env::get('BACKUP_KEEP', 14) ?> are kept; full backups: the last 3.</div></div>
