<h1>Sign in</h1>
<p class="lead">Welcome back. Enter your credentials to continue.</p>
<form method="post" action="<?= e(url('/login')) ?>" novalidate>
    <?= csrf_field() ?>
    <div class="field">
        <label for="email">Email address</label>
        <input id="email" type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required autofocus class="<?= has_error('email') ?>">
        <?= error_for('email') ?>
    </div>
    <div class="field">
        <div style="display:flex;justify-content:space-between;align-items:baseline">
            <label for="password">Password</label>
            <a href="<?= e(url('/forgot-password')) ?>" class="small">Forgot password?</a>
        </div>
        <div class="input-group">
            <input id="password" type="password" name="password" autocomplete="current-password" required class="<?= has_error('password') ?>" style="padding-right:44px">
            <button type="button" class="icon-btn addon" data-toggle-password="password" aria-label="Show password"><svg class="icon icon-sm" aria-hidden="true"><use href="#i-eye"></use></svg></button>
        </div>
        <?= error_for('password') ?>
    </div>
    <div class="field" style="display:flex;justify-content:space-between;align-items:center">
        <label class="check"><input type="checkbox" name="remember" value="1"> Keep me signed in</label>
    </div>
    <button type="submit" class="btn btn-primary btn-block" style="height:42px">Sign in</button>
</form>
<p class="muted small mt-3" style="text-align:center"><?= icon('lock', 'icon icon-sm') ?> Protected area. All sign-ins are logged.</p>
