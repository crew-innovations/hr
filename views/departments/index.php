<div class="page-head">
    <div><h1>Departments</h1><p>Organise employees and filter attendance, payroll and reports.</p></div>
    <?php if (can('departments.manage')): ?><div class="page-actions"><button class="btn btn-primary" type="button" data-open-dialog="dept-dialog" data-form-action="<?= e(url('/departments')) ?>" data-fill-name="" data-fill-code="" data-fill-description=""><?= icon('plus', 'icon icon-sm') ?> Add department</button></div><?php endif; ?>
</div>
<div class="card">
    <?php if (!$departments): ?>
        <?= \App\Core\View::partial('partials/empty', ['icon' => 'building', 'title' => 'No departments yet', 'text' => 'Create departments such as Development, SEO, Design or Sales.']) ?>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Department</th><th>Code</th><th>Description</th><th class="num">Active employees</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($departments as $d): ?>
            <tr>
                <td><a class="strong" href="<?= e(url('/departments/' . $d['id'])) ?>"><?= e($d['name']) ?></a></td>
                <td><?= e($d['code'] ?? '—') ?></td>
                <td class="muted"><?= e($d['description'] ?? '') ?></td>
                <td class="num"><?= (int) $d['employees'] ?></td>
                <td><?= $d['is_active'] ? status_badge('active') : status_badge('disabled') ?></td>
                <td class="actions">
                    <a class="btn btn-xs" href="<?= e(url('/departments/' . $d['id'])) ?>">Employees</a>
                    <?php if (can('departments.manage')): ?>
                        <button class="btn btn-xs" type="button" data-open-dialog="dept-dialog" data-form-action="<?= e(url('/departments/' . $d['id'])) ?>" data-fill-name="<?= e($d['name']) ?>" data-fill-code="<?= e($d['code'] ?? '') ?>" data-fill-description="<?= e($d['description'] ?? '') ?>">Edit</button>
                        <form class="inline-form" method="post" action="<?= e(url('/departments/' . $d['id'] . '/toggle')) ?>" data-confirm="<?= $d['is_active'] ? 'Disable this department? Existing employees keep it.' : 'Enable this department?' ?>"><?= csrf_field() ?><button class="btn btn-xs <?= $d['is_active'] ? 'btn-danger' : '' ?>" type="submit"><?= $d['is_active'] ? 'Disable' : 'Enable' ?></button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</div>

<dialog class="modal" id="dept-dialog">
    <form method="post" action="<?= e(url('/departments')) ?>">
        <?= csrf_field() ?>
        <div class="modal-head"><h2>Department</h2><button type="button" class="icon-btn" data-close-dialog aria-label="Close"><?= icon('x') ?></button></div>
        <div class="modal-body">
            <div class="field"><label for="d_name">Name *</label><input id="d_name" name="name" required maxlength="150"></div>
            <div class="field"><label for="d_code">Code</label><input id="d_code" name="code" maxlength="30" placeholder="e.g. DEV"></div>
            <div class="field"><label for="d_desc">Description</label><input id="d_desc" name="description" maxlength="255"></div>
        </div>
        <div class="modal-foot"><button type="button" class="btn" data-close-dialog>Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
    </form>
</dialog>
