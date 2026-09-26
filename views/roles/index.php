<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/users')) ?>">Users</a> / Roles</div><h1>Roles &amp; permissions</h1><p>Create roles for new team members (e.g. Accountant, Viewer).</p></div>
    <div class="page-actions"><a class="btn btn-primary" href="<?= e(url('/roles/create')) ?>"><?= icon('plus', 'icon icon-sm') ?> New role</a></div></div>
<div class="card"><table class="table">
    <thead><tr><th>Role</th><th>Description</th><th class="num">Users</th><th class="num">Permissions</th><th></th></tr></thead>
    <tbody><?php foreach ($roles as $r): ?>
        <tr><td class="strong"><?= e($r['name']) ?> <?= $r['is_system'] ? '<span class="badge badge-gray">Built-in</span>' : '' ?></td><td class="muted"><?= e($r['description'] ?? '') ?></td><td class="num"><?= (int) $r['users'] ?></td>
            <td class="num"><?= $r['slug'] === 'super_admin' ? 'All' : (int) $r['permissions'] ?></td>
            <td class="actions"><?php if ($r['slug'] !== 'super_admin'): ?><a class="btn btn-xs" href="<?= e(url('/roles/' . $r['id'] . '/edit')) ?>">Edit</a><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody>
</table></div>
