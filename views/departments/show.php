<div class="page-head">
    <div><div class="breadcrumb"><a href="<?= e(url('/departments')) ?>">Departments</a> / <?= e($department['name']) ?></div>
        <h1><?= e($department['name']) ?> <?= $department['is_active'] ? '' : status_badge('disabled') ?></h1><p><?= e($department['description'] ?? '') ?></p></div>
</div>
<div class="card">
    <?php if (!$employees): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'users', 'title' => 'No employees in this department', 'text' => 'Assign employees to this department from their profile.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Employee</th><th>Employee ID</th><th>Designation</th><th>Joined</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($employees as $e): ?>
            <tr><td><div class="person"><span class="avatar"><?= e(initials($e['full_name'])) ?></span><div><a class="name" href="<?= e(url('/employees/' . $e['id'])) ?>"><?= e($e['full_name']) ?></a><span class="sub"><?= e($e['email'] ?? '') ?></span></div></div></td>
                <td><?= e($e['employee_code']) ?></td><td><?= e($e['designation'] ?? '—') ?></td><td><?= format_date($e['joining_date']) ?></td><td><?= status_badge($e['status']) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
