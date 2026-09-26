<div class="page-head"><div><h1>Users</h1><p>People who can sign in. Link a user to an employee to give them the self-service portal.</p></div>
    <div class="page-actions"><a class="btn" href="<?= e(url('/roles')) ?>"><?= icon('shield', 'icon icon-sm') ?> Roles &amp; permissions</a><a class="btn btn-primary" href="<?= e(url('/users/create')) ?>"><?= icon('plus', 'icon icon-sm') ?> New user</a></div></div>
<div class="card"><div class="table-wrap"><table class="table">
    <thead><tr><th>User</th><th>Role</th><th>Employee</th><th>Last sign-in</th><th>Status</th><th></th></tr></thead>
    <tbody><?php foreach ($users as $u): ?>
        <tr><td><div class="person"><span class="avatar"><?= e(initials($u['name'])) ?></span><div><span class="name"><?= e($u['name']) ?></span><span class="sub"><?= e($u['email']) ?></span></div></div></td>
            <td><?= e($u['role_name']) ?></td><td><?= e($u['employee_name'] ?? '—') ?></td><td class="small"><?= format_datetime($u['last_login_at']) ?></td><td><?= status_badge($u['status']) ?></td>
            <td class="actions"><a class="btn btn-xs" href="<?= e(url('/users/' . $u['id'] . '/edit')) ?>">Edit</a></td></tr>
    <?php endforeach; ?></tbody>
</table></div></div>
