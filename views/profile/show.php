<div class="page-head"><div><h1>My account</h1><p>Your sign-in details and security.</p></div></div>
<div class="grid grid-2">
    <div class="card">
        <div class="card-head"><h2>Profile</h2></div>
        <div class="card-body">
            <dl class="dl">
                <dt>Name</dt><dd><?= e($user['name']) ?></dd>
                <dt>Email</dt><dd><?= e($user['email']) ?></dd>
                <dt>Role</dt><dd><?= e($user['role_name']) ?></dd>
                <dt>Last sign-in</dt><dd><?= format_datetime($user['last_login_at']) ?> <span class="muted"><?= e($user['last_login_ip'] ?? '') ?></span></dd>
                <dt>Password changed</dt><dd><?= format_datetime($user['password_changed_at']) ?></dd>
            </dl>
        </div>
        <div class="card-head" style="border-top:1px solid var(--border)"><h2>Recent sign-ins</h2></div>
        <table class="table table-compact">
            <?php foreach ($logins as $l): ?>
                <tr><td><?= e($l['action'] === 'auth.login' ? 'Signed in' : 'Signed out') ?></td><td class="muted"><?= e($l['ip_address']) ?></td><td class="num muted"><?= format_datetime($l['created_at']) ?></td></tr>
            <?php endforeach; ?>
        </table>
    </div>
    <form class="card" method="post" action="<?= e(url('/profile/password')) ?>">
        <?= csrf_field() ?>
        <div class="card-head"><div><h2>Change password</h2><p>At least 10 characters with letters and numbers.</p></div></div>
        <div class="card-body">
            <div class="field"><label for="current_password">Current password</label><input type="password" id="current_password" name="current_password" required autocomplete="current-password" class="<?= has_error('current_password') ?>"><?= error_for('current_password') ?></div>
            <div class="field"><label for="password">New password</label><input type="password" id="password" name="password" required autocomplete="new-password" class="<?= has_error('password') ?>"><?= error_for('password') ?></div>
            <div class="field"><label for="password_confirmation">Confirm new password</label><input type="password" id="password_confirmation" name="password_confirmation" required autocomplete="new-password"></div>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Update password</button></div>
    </form>
</div>
