<?php /** Quick "add employee": name, email, temporary password, role. @var array $roles @var string $password */ ?>
<div class="page-head">
    <div>
        <div class="breadcrumb"><a href="<?= e(url('/employees')) ?>">Employees</a> / New</div>
        <h1>Add employee</h1>
        <p>Only the basics. The employee receives their login by email, completes their profile (picture, live selfie, documents, details) and sends it to HR. After you approve it, you add the joining date, salary and other employment details.</p>
    </div>
</div>

<form class="card" method="post" action="<?= e(url('/employees')) ?>" novalidate style="max-width:760px">
    <?= csrf_field() ?>
    <input type="hidden" name="quick" value="1">
    <div class="form-section">
        <div class="form-grid">
            <div class="field span-2"><label for="full_name">Full name *</label><input id="full_name" name="full_name" required maxlength="150" value="<?= e(old('full_name')) ?>" class="<?= has_error('full_name') ?>"><?= error_for('full_name') ?></div>
            <div class="field span-2"><label for="email">Email * <span class="label-hint">(their sign-in; the login details are sent here)</span></label><input id="email" type="email" name="email" required maxlength="190" value="<?= e(old('email')) ?>" class="<?= has_error('email') ?>"><?= error_for('email') ?></div>
            <div class="field"><label for="password">Temporary password *</label>
                <div style="display:flex;gap:8px"><input id="password" name="password" required value="<?= e(old('password', $password)) ?>" autocomplete="off" style="font-family:monospace" class="<?= has_error('password') ?>">
                    <button class="btn" type="button" data-new-password title="Generate another"><?= icon('refresh', 'icon icon-sm') ?></button></div>
                <?= error_for('password') ?><div class="help">At least 10 characters with letters and numbers. They must change it at first sign-in.</div></div>
            <div class="field"><label for="role_id">Role *</label><select id="role_id" name="role_id" class="<?= has_error('role_id') ?>">
                <?php foreach ($roles as $r): ?><option value="<?= (int) $r['id'] ?>"<?= selected($r['id'], old('role_id', $defaultRole)) ?>><?= e($r['name']) ?></option><?php endforeach; ?></select>
                <?= error_for('role_id') ?><div class="help">Normal staff: <b>Employee</b> (sees only their own records).</div></div>
        </div>
    </div>
    <div class="form-actions" style="justify-content:space-between">
        <a class="small" href="<?= e(url('/employees/create', ['full' => 1])) ?>">Add with full details instead (no employee login)</a>
        <div style="display:flex;gap:8px"><a class="btn" href="<?= e(url('/employees')) ?>">Cancel</a>
            <button class="btn btn-primary" type="submit"><?= icon('send', 'icon icon-sm') ?> Create &amp; email login details</button></div>
    </div>
</form>
