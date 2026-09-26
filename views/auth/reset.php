<h1>Choose a new password</h1>
<p class="lead">Use at least 10 characters with letters and numbers.</p>
<form method="post" action="<?= e(url('/reset-password/' . $token)) ?>">
    <?= csrf_field() ?>
    <div class="field">
        <label for="password">New password</label>
        <input id="password" type="password" name="password" required autocomplete="new-password" class="<?= has_error('password') ?>">
        <?= error_for('password') ?>
    </div>
    <div class="field">
        <label for="password_confirmation">Confirm password</label>
        <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
    </div>
    <button type="submit" class="btn btn-primary btn-block" style="height:42px">Update password</button>
</form>
