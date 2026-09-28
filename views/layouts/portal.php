<?php
/** Employee portal: mobile app shell (app bar + bottom tabs), installable as a PWA. */
$user = auth_user();
$path = App\Core\App::request()?->path() ?? '/portal';
$tabs = [
    ['/portal', 'home', 'Home', true],
    ['/portal/attendance', 'fingerprint', 'Attendance', false],
    ['/portal/leave', 'leave', 'Leave', false],
    ['/portal/payslips', 'file', 'Payslips', false],
    ['/portal/profile', 'user', 'Profile', false],
];
$notify = App\Core\App::get(App\Services\NotifyService::class);
$unread = $notify->unreadCount((int) $user['id']);
$flash = App\Core\Session::pullFlash();
$employeeId = App\Core\App::auth()->employeeId();
$me = $employeeId ? App\Core\App::db()->fetch('SELECT photo_path, profile_status, joining_date FROM employees WHERE id = :id', ['id' => $employeeId]) : null;
$hasPhoto = !empty($me['photo_path']);
$locked = $me !== null && App\Services\OnboardingService::stage($me) !== 'active';
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="asset-base" content="<?= e(url('assets')) ?>">
    <meta name="theme-color" content="#152a4d">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Crew HR">
    <link rel="manifest" href="<?= e(url('manifest.webmanifest')) ?>">
    <link rel="apple-touch-icon" href="<?= e(asset('img/app-icon-192.png')) ?>">
    <link rel="icon" href="<?= e(asset('img/favicon.png')) ?>" type="image/png">
    <title><?= e(($title ?? 'Home') . ' · Crew HR') ?></title>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="app">
<?= \App\Core\View::partial('partials/icons') ?>
<header class="appbar">
    <?php if ($path !== '/portal'): ?>
        <a class="appbar-btn" href="<?= e(url('/portal')) ?>" aria-label="Home"><?= icon('chevron-left') ?></a>
    <?php else: ?>
        <img class="appbar-logo" src="<?= e(asset('img/logo-icon.png')) ?>" alt="<?= e(setting('company_name', 'CREW INNOVATIONS')) ?>">
    <?php endif; ?>
    <div class="appbar-title"><?= e($title ?? 'Home') ?></div>
    <a class="appbar-btn" href="<?= e(url('/notifications')) ?>" aria-label="Notifications"><?= icon('bell') ?><?php if ($unread): ?><span class="dot"><?= $unread > 9 ? '9+' : $unread ?></span><?php endif; ?></a>
    <div class="dropdown" data-dropdown>
        <button class="appbar-avatar" type="button" data-dropdown-toggle aria-label="Account">
            <?php if ($hasPhoto): ?><img src="<?= e(url('/portal/photo')) ?>" alt=""><?php else: ?><?= e(initials($user['name'] ?? '')) ?><?php endif; ?>
        </button>
        <div class="dropdown-menu">
            <div class="dropdown-head"><?= e($user['name']) ?><br><?= e($user['email']) ?></div>
            <a href="<?= e(url('/profile')) ?>"><?= icon('key', 'icon icon-sm') ?> Change password</a>
            <?php if (can('dashboard.view')): ?><a href="<?= e(url('/')) ?>"><?= icon('dashboard', 'icon icon-sm') ?> Admin panel</a><?php endif; ?>
            <div class="divider"></div>
            <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?><button type="submit"><?= icon('logout', 'icon icon-sm') ?> Sign out</button></form>
        </div>
    </div>
</header>

<main class="app-main">
    <?php foreach ($flash as $type => $message): ?>
        <div class="alert alert-<?= e($type === 'success' ? 'success' : ($type === 'warning' ? 'warning' : ($type === 'info' ? 'info' : 'error'))) ?>" role="status">
            <?= icon($type === 'success' ? 'check-circle' : 'alert') ?><div><?= e($message) ?></div>
            <button class="close" type="button" data-action="dismiss" aria-label="Dismiss">&times;</button>
        </div>
    <?php endforeach; ?>
    <?= $content ?>
</main>

<nav class="tabbar" aria-label="Portal">
    <?php foreach ($tabs as [$url, $ic, $label, $exact]):
        $active = $exact ? $path === $url : ($path === $url || str_starts_with($path, $url . '/')); ?>
        <a href="<?= e(url($url)) ?>" class="<?= $active ? 'active' : '' ?><?= $locked && $url !== '/portal/profile' ? ' locked' : '' ?>"<?= $locked && $url !== '/portal/profile' ? ' aria-disabled="true" tabindex="-1"' : '' ?>><?= icon($ic) ?><span><?= e($label) ?></span></a>
    <?php endforeach; ?>
</nav>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script src="<?= e(asset('js/camera.js')) ?>"></script>
<script src="<?= e(asset('js/pwa.js')) ?>"></script>
</body>
</html>
