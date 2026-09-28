<h1>Choose your own password</h1>
<p class="lead">You signed in with a temporary password. Choose a new one to continue — at least 10 characters with letters and numbers.</p>
<form method="post" action="<?= e(url('/password/change')) ?>">
    <?= csrf_field() ?>
    <div class="field">
        <label for="current_password">Temporary password</label>
        <input id="current_password" type="password" name="current_password" required autocomplete="current-password" class="<?= has_error('current_password') ?>">
        <?= error_for('current_password') ?>
    </div>
    <div class="field">
        <label for="password">New password</label>
        <input id="password" type="password" name="password" required autocomplete="new-password" class="<?= has_error('password') ?>">
        <?= error_for('password') ?>
    </div>
    <div class="field">
        <label for="password_confirmation">Confirm new password</label>
        <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
    </div>
    <button type="submit" class="btn btn-primary btn-block" style="height:42px">Save password &amp; continue</button>
</form>
<form method="post" action="<?= e(url('/logout')) ?>" style="margin-top:14px;text-align:center"><?= csrf_field() ?><button class="btn btn-link small" type="submit">Sign out</button></form>
