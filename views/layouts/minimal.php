<?php $flash = App\Core\Session::pullFlash(); ?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e(($title ?? 'Crew HR') . ' · Crew Innovations HR') ?></title>
    <link rel="icon" href="<?= e(asset('img/logo-mark.svg')) ?>" type="image/svg+xml">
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
        <div>
            <h2>HR, attendance &amp; payroll — in one place.</h2>
            <p>Secure internal workspace for the <?= e(setting('company_name', 'Crew Innovations')) ?> HR and payroll team.</p>
            <ul>
                <li><?= icon('calendar-check') ?> Monthly attendance &amp; leave balances</li>
                <li><?= icon('wallet') ?> Accurate payroll with full audit trail</li>
                <li><?= icon('file') ?> Payslips generated and emailed securely</li>
            </ul>
        </div>
        <div class="auth-foot">&copy; <?= date('Y') ?> <?= e(setting('company_name', 'Crew Innovations')) ?> · Authorised personnel only</div>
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
