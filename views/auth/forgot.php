<h1>Reset password</h1>
<p class="lead">Enter your account email. If it exists, we'll send a reset link valid for 60 minutes.</p>
<form method="post" action="<?= e(url('/forgot-password')) ?>">
    <?= csrf_field() ?>
    <div class="field">
        <label for="email">Email address</label>
        <input id="email" type="email" name="email" value="<?= e(old('email')) ?>" required autofocus class="<?= has_error('email') ?>">
        <?= error_for('email') ?>
    </div>
    <button type="submit" class="btn btn-primary btn-block" style="height:42px">Send reset link</button>
</form>
<p class="mt-3" style="text-align:center"><a href="<?= e(url('/login')) ?>"><?= icon('arrow-left', 'icon icon-sm') ?> Back to sign in</a></p>
