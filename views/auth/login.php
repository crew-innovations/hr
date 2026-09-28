<h1>Welcome back</h1>
<p class="lead">Sign in with your work email to continue.</p>
<form method="post" action="<?= e(url('/login')) ?>" autocomplete="on" novalidate>
    <?= csrf_field() ?>
    <?php /* Bot trap: hidden from people, bots fill it in. */ ?>
    <div class="hp-field" aria-hidden="true"><label for="website">Leave this empty</label><input id="website" type="text" name="website" tabindex="-1" autocomplete="off"></div>
    <div class="field">
        <label for="email">Work email</label>
        <input id="email" type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" inputmode="email" maxlength="190" required autofocus class="<?= has_error('email') ?>" placeholder="name@company.com">
        <?= error_for('email') ?>
    </div>
    <div class="field">
        <div style="display:flex;justify-content:space-between;align-items:baseline">
            <label for="password">Password</label>
            <a href="<?= e(url('/forgot-password')) ?>" class="small">Forgot password?</a>
        </div>
        <div class="input-group">
            <input id="password" type="password" name="password" autocomplete="current-password" maxlength="200" required class="<?= has_error('password') ?>" style="padding-right:44px">
            <button type="button" class="icon-btn addon" data-toggle-password="password" aria-label="Show password"><svg class="icon icon-sm" aria-hidden="true"><use href="#i-eye"></use></svg></button>
        </div>
        <?= error_for('password') ?>
    </div>
    <div class="field">
        <label class="check"><input type="checkbox" name="remember" value="1"> Keep me signed in on this device</label>
    </div>
    <button type="submit" class="btn btn-primary btn-block" style="height:44px">Sign in</button>
</form>
<div class="auth-secure"><?= icon('lock', 'icon icon-sm') ?><span>Encrypted connection. Every sign-in is verified and recorded, and repeated wrong passwords lock the account for a while.</span></div>
