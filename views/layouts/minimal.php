<?php $flash = App\Core\Session::pullFlash(); ?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e(($title ?? 'Welcome') . ' · ' . setting('company_name', 'Crew Innovations')) ?></title>
    <link rel="icon" href="<?= e(asset('img/favicon.png')) ?>" type="image/png">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body>
<?= \App\Core\View::partial('partials/icons') ?>
<?php if (!empty($auth)): ?>
<div class="auth">
    <section class="auth-side">
        <div class="auth-brand">
            <span class="logo-tile"><img src="<?= e(url('/branding/logo')) ?>" alt="<?= e(setting('company_name', 'Crew Innovations')) ?>"></span>
        </div>
        <div class="auth-welcome">
            <p class="auth-kicker">Team workspace</p>
            <h2>Good to see you.<br>Let&rsquo;s make today count.</h2>
            <p>Everything you need for your workday at <?= e(setting('company_name', 'Crew Innovations')) ?>, in one secure place.</p>
            <ul>
                <li><span class="auth-ico"><?= icon('fingerprint') ?></span><div><strong>Start your day in seconds</strong><small>A quick check-in from your phone.</small></div></li>
                <li><span class="auth-ico"><?= icon('calendar-check') ?></span><div><strong>Plan your time off</strong><small>See what you have and ask in a tap.</small></div></li>
                <li><span class="auth-ico"><?= icon('user') ?></span><div><strong>Your profile, your way</strong><small>Keep your details up to date.</small></div></li>
            </ul>
        </div>
        <div class="auth-foot">&copy; <?= date('Y') ?> <?= e(setting('company_name', 'Crew Innovations')) ?> · Private workspace for team members</div>
    </section>
    <main class="auth-main">
        <div class="auth-card">
            <img class="auth-mobile-logo" src="<?= e(url('/branding/logo')) ?>" alt="<?= e(setting('company_name', 'Crew Innovations')) ?>">
            <?php foreach ($flash as $type => $message): ?>
                <div class="alert alert-<?= e($type === 'success' ? 'success' : ($type === 'warning' ? 'warning' : ($type === 'info' ? 'info' : 'error'))) ?>"><?= icon($type === 'success' ? 'check-circle' : 'alert') ?><div><?= e($message) ?></div></div>
            <?php endforeach; ?>
            <?= $content ?>
        </div>
    </main>
</div>
<?php else: ?>
<div class="minimal<?= !empty($wide) ? ' wide' : '' ?>">
    <div style="width:100%;display:flex;flex-direction:column;align-items:center">
        <?php foreach ($flash as $type => $message): ?>
            <div class="alert alert-<?= e($type === 'success' ? 'success' : ($type === 'warning' ? 'warning' : 'error')) ?>" style="max-width:760px;width:100%"><?= e($message) ?></div>
        <?php endforeach; ?>
        <?= $content ?>
    </div>
</div>
<?php endif; ?>
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
