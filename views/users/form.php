<?php $isNew = empty($user['id']); $v = fn ($k, $d = '') => old($k, $user[$k] ?? $d); ?>
<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/users')) ?>">Users</a> / <?= $isNew ? 'New' : e($user['name']) ?></div><h1><?= $isNew ? 'New user' : 'Edit user' ?></h1></div></div>
<form class="card" method="post" action="<?= e(url($isNew ? '/users' : '/users/' . $user['id'])) ?>" style="max-width:760px" autocomplete="off">
    <?= csrf_field() ?>
    <div class="card-body form-grid">
        <div class="field"><label for="name">Full name</label><input id="name" name="name" required value="<?= e($v('name')) ?>" class="<?= has_error('name') ?>"><?= error_for('name') ?></div>
        <div class="field"><label for="email">Email (sign-in)</label><input id="email" type="email" name="email" required value="<?= e($v('email')) ?>" class="<?= has_error('email') ?>"><?= error_for('email') ?></div>
        <div class="field"><label for="role_id">Role</label><select id="role_id" name="role_id"><?php foreach ($roles as $r): ?><option value="<?= (int) $r['id'] ?>"<?= selected($r['id'], $v('role_id', $roles[1]['id'] ?? '')) ?>><?= e($r['name']) ?></option><?php endforeach; ?></select><?= error_for('role_id') ?></div>
        <div class="field"><label for="status">Status</label><select id="status" name="status"><option value="active"<?= selected('active', $v('status')) ?>>Active</option><option value="disabled"<?= selected('disabled', $v('status')) ?>>Disabled</option></select></div>
        <div class="field span-2"><label for="employee_id">Linked employee <span class="label-hint">(for the employee portal — they will only see their own records)</span></label><select id="employee_id" name="employee_id"><option value="">— None —</option><?php foreach ($employees as $e): ?><option value="<?= (int) $e['id'] ?>"<?= selected($e['id'], $v('employee_id')) ?>><?= e($e['full_name'] . ' (' . $e['employee_code'] . ')') ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="password"><?= $isNew ? 'Password' : 'New password' ?></label><input id="password" type="password" name="password" autocomplete="new-password" <?= $isNew ? 'required' : 'placeholder="Leave blank to keep"' ?> class="<?= has_error('password') ?>"><?= error_for('password') ?><div class="help">At least 10 characters with letters and numbers.</div></div>
        <div class="field"><label for="password_confirmation">Confirm password</label><input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password"></div>
        <?php if ($isNew): ?><label class="check span-2"><input type="checkbox" name="email_login" value="1"<?= checked(old('email_login', '1')) ?>> <span><b>Email the login details</b> (email + this password) to the user. They must choose a new password at first sign-in.</span></label><?php endif; ?>
    </div>
    <div class="form-actions"><a class="btn" href="<?= e(url('/users')) ?>">Cancel</a><button class="btn btn-primary" type="submit">Save user</button></div>
</form>
