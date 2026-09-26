<?php $isNew = empty($role['id']); ?>
<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/roles')) ?>">Roles</a> / <?= $isNew ? 'New' : e($role['name']) ?></div><h1><?= $isNew ? 'New role' : 'Edit ' . e($role['name']) ?></h1></div></div>
<form class="card" method="post" action="<?= e(url($isNew ? '/roles' : '/roles/' . $role['id'])) ?>">
    <?= csrf_field() ?>
    <div class="card-body form-grid">
        <div class="field"><label for="name">Role name</label><input id="name" name="name" required maxlength="100" value="<?= e(old('name', $role['name'] ?? '')) ?>" class="<?= has_error('name') ?>"><?= error_for('name') ?></div>
        <div class="field"><label for="description">Description</label><input id="description" name="description" maxlength="255" value="<?= e(old('description', $role['description'] ?? '')) ?>"></div>
    </div>
    <div class="card-body" style="border-top:1px solid var(--border)">
        <h3 class="mb-2">Permissions</h3>
        <div class="grid grid-3">
            <?php foreach ($catalogue as $module => $perms): ?>
                <div class="card" style="padding:14px;box-shadow:none"><strong class="small" style="text-transform:uppercase;letter-spacing:.05em;color:var(--muted)"><?= e($module) ?></strong>
                    <?php foreach ($perms as $slug => $label): ?><label class="check mt-1" style="font-weight:400"><input type="checkbox" name="permissions[]" value="<?= e($slug) ?>"<?= checked(in_array($slug, $granted, true)) ?>> <?= e($label) ?></label><?php endforeach; ?></div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="form-actions"><a class="btn" href="<?= e(url('/roles')) ?>">Cancel</a><button class="btn btn-primary" type="submit">Save role</button></div>
</form>
