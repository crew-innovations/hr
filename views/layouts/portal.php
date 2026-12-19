<?php
/** Employee portal: mobile app shell (app bar + bottom tabs), installable as a PWA. */
$user = auth_user();
$path = App\Core\App::request()?->path() ?? '/portal';
$tabs = [
    ['/portal', 'home', 'Home', true],
    ['/portal/attendance', 'fingerprint', 'Attendance', false],
    ['/portal/leave', 'leave', 'Leave', false],
    is_unpaid_intern(App\Core\App::auth()->employeeId()) ? ['/portal/payslips', 'briefcase', 'Internship', false] : ['/portal/payslips', 'file', 'Payslips', false],
    ['/portal/profile', 'user', 'Profile', false],
];
$notify = App\Core\App::get(App\Services\NotifyService::class);
$unread = $notify->unreadCount((int) $user['id']);
$flash = App\Core\Session::pullFlash();
$employeeId = App\Core\App::auth()->employeeId();
// Team leads get a "Team" tab for approving their reports' leave / early-go requests (when the feature is on).
if ($employeeId && App\Core\App::get(App\Services\LeaveRequestService::class)->isManager((int) $employeeId)) {
    array_splice($tabs, 3, 0, [['/portal/team', 'users', 'Team', false]]);
}
$me = $employeeId ? App\Core\App::db()->fetch('SELECT photo_path, profile_status, joining_date, attendance_provider FROM employees WHERE id = :id', ['id' => $employeeId]) : null;
// Remote workers' attendance is captured by the Crew Tracker desktop app (via the API),
// so they see the normal Attendance tab here — no in-browser tracker.
$hasPhoto = !empty($me['photo_path']);
$locked = $me !== null && App\Services\OnboardingService::stage($me) !== 'active';
$requireApp = App\Services\PortalAppGate::required();
$requirePush = App\Services\PortalAppGate::pushRequired();
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="asset-base" content="<?= e(url('assets')) ?>">
    <?= \App\Core\View::partial('partials/push_meta') ?>
    <meta name="theme-color" content="#152a4d">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Crew">
    <link rel="manifest" href="<?= e(url('manifest.webmanifest')) ?>">
    <link rel="apple-touch-icon" href="<?= e(asset('img/app-icon-192.png')) ?>">
    <link rel="icon" href="<?= e(asset('img/favicon.png')) ?>" type="image/png">
    <title><?= e(($title ?? 'Home') . ' · ' . setting('company_name', 'Crew Innovations')) ?></title>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="app"<?= $requireApp ? ' data-require-app="1"' : '' ?><?= $requirePush ? ' data-require-push="1"' : '' ?>>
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
            <button type="button" data-push-enable data-push-test><?= icon('bell', 'icon icon-sm') ?> Test notifications</button>
            <a href="<?= e(url('/portal/notices')) ?>"><?= icon('bell', 'icon icon-sm') ?> Company notices</a>
            <?php if (App\Core\App::get(App\Services\ReimbursementService::class)->hasAccess((int) (App\Core\App::auth()->employeeId() ?? 0))): ?>
                <a href="<?= e(url('/portal/reimbursements')) ?>"><?= icon('coins', 'icon icon-sm') ?> Reimbursements</a>
            <?php endif; ?>
            <a href="<?= e(url('/guide')) ?>"><?= icon('info', 'icon icon-sm') ?> How to use Crew</a>
            <?php if (App\Core\App::settings()->bool('invoicing_enabled')): ?>
                <?php if (can('finance.view')): ?><a href="<?= e(url('/finance')) ?>"><?= icon('wallet', 'icon icon-sm') ?> Finance</a>
                <?php elseif (can('finance.invoices')): ?><a href="<?= e(url('/finance/invoices')) ?>"><?= icon('file', 'icon icon-sm') ?> Invoices</a><?php endif; ?>
            <?php endif; ?>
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
<?php if ($requirePush): ?>
<div class="app-gate" id="push-gate" hidden role="dialog" aria-modal="true" aria-labelledby="push-gate-title">
    <div class="app-gate-card">
        <span class="push-gate-icon"><?= icon('bell') ?></span>
        <h1 id="push-gate-title">Turn on notifications</h1>
        <p class="app-gate-lead">Crew sends important alerts to your phone: absences, leave decisions, payslips and allowances. Notifications must be on to use the app.</p>
        <button type="button" class="btn btn-primary btn-block app-gate-install" data-push-enable><?= icon('bell') ?> Turn on notifications</button>
        <p class="small push-gate-status" data-push-status></p>
        <div class="app-gate-steps" data-push-help="denied" hidden>
            <h2>Notifications are blocked</h2>
            <ol>
                <li><b>Android:</b> long-press the Crew icon → <b>App info</b> → <b>Notifications</b> → turn on. (Or in Chrome: ⋮ → Settings → Site settings → Notifications → allow this site.)</li>
                <li><b>iPhone:</b> Settings → <b>Notifications</b> → <b>Crew</b> → Allow Notifications.</li>
                <li>Come back here and press <b>Turn on notifications</b> again.</li>
            </ol>
        </div>
        <div class="app-gate-steps" data-push-help="unsupported" hidden>
            <h2>This phone cannot receive notifications yet</h2>
            <ol>
                <li><b>iPhone:</b> update to iOS 16.4 or newer (Settings → General → Software Update) and open Crew from the home screen.</li>
                <li><b>Android:</b> open the app in <b>Google Chrome</b> and install it from there.</li>
            </ol>
            <button type="button" class="btn btn-block mt-2" data-push-later>Continue for now</button>
        </div>
        <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?><button type="submit" class="btn-link app-gate-signout">Sign out</button></form>
    </div>
</div>
<?php endif; ?>
<?php if ($requireApp): ?>
<div class="app-gate" id="app-gate" hidden role="dialog" aria-modal="true" aria-labelledby="app-gate-title">
    <div class="app-gate-card">
        <img class="app-gate-icon" src="<?= e(asset('img/app-icon-192.png')) ?>" alt="">
        <h1 id="app-gate-title">Install the Crew app to continue</h1>
        <p class="app-gate-lead">For your security, check-in, leave and your personal records are only available in the installed app. It takes less than a minute and doesn&rsquo;t use the app store.</p>
        <button type="button" class="btn btn-primary btn-block app-gate-install" data-install-app hidden><?= icon('download') ?> Install app</button>
        <div class="app-gate-steps" data-platform="android">
            <h2>On Android (Chrome)</h2>
            <ol><li>Tap the <strong>&#8942;</strong> menu at the top right.</li><li>Tap <strong>Install app</strong> or <strong>Add to Home screen</strong>.</li><li>Open <strong>Crew</strong> from your home screen and sign in.</li></ol>
        </div>
        <div class="app-gate-steps" data-platform="ios-safari">
            <h2>On iPhone (Safari)</h2>
            <ol><li>Tap the <strong>Share</strong> button <span class="kbd">&#x2191;</span> at the bottom of the screen.</li><li>Scroll down and tap <strong>Add to Home Screen</strong>, then <strong>Add</strong>.</li><li>Open <strong>Crew</strong> from your home screen and sign in.</li></ol>
        </div>
        <div class="app-gate-steps" data-platform="ios-other">
            <h2>On iPhone</h2>
            <ol><li>Copy this page&rsquo;s address and open it in <strong>Safari</strong> (apps can only be installed from Safari on iPhone).</li><li>Tap <strong>Share</strong> &rarr; <strong>Add to Home Screen</strong>.</li><li>Open <strong>Crew</strong> from your home screen.</li></ol>
        </div>
        <div class="app-gate-steps" data-platform="inapp">
            <h2>You opened this link inside another app</h2>
            <ol><li>Tap the <strong>&#8942;</strong> or <strong>&hellip;</strong> menu of this screen.</li><li>Choose <strong>Open in Chrome</strong> (Android) or <strong>Open in Safari</strong> (iPhone).</li><li>Then follow the install steps shown there.</li></ol>
        </div>
        <div class="app-gate-steps" data-platform="desktop">
            <h2>On a computer (Chrome or Edge)</h2>
            <ol><li>Click the install icon <span class="kbd">&#8862;</span> at the right end of the address bar, or open the browser menu &rarr; <strong>Install Crew</strong>.</li><li>Confirm with <strong>Install</strong>; the app opens in its own window.</li></ol>
        </div>
        <button type="button" class="btn btn-block app-gate-copy" data-copy-link><?= icon('link') ?> Copy link</button>
        <p class="app-gate-note">Already installed? Open <strong>Crew</strong> from your home screen or app list.</p>
        <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?><button type="submit" class="btn-link app-gate-signout">Sign out</button></form>
    </div>
</div>
<?php endif; ?>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script src="<?= e(asset('js/camera.js')) ?>"></script>
<script src="<?= e(asset('js/pwa.js')) ?>"></script>
</body>
</html>
