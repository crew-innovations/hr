<?php
/** Main authenticated layout. @var string $content @var string|null $title */
$user = auth_user();
$path = App\Core\App::request()?->path() ?? '/';
$isActive = static function (string $prefix) use ($path): string {
    if ($prefix === '/') {
        return $path === '/' ? ' active' : '';
    }
    return ($path === $prefix || str_starts_with($path, $prefix . '/')) ? ' active' : '';
};
$portal = App\Core\App::settings()->bool('employee_portal_enabled') && can('portal.access') && !empty($user['employee_id']);
$staff = can('dashboard.view');
$notifications = $staff ? App\Core\App::get(App\Services\NotificationService::class)->forCurrentUser() : [];
$notifyService = App\Core\App::get(App\Services\NotifyService::class);
$inbox = array_values(array_filter($notifyService->latest((int) $user['id'], 8), fn ($n) => $n['read_at'] === null));
$badgeCount = count($notifications) + $notifyService->unreadCount((int) $user['id']);
$pendingRequests = can('leave_requests.manage') ? (int) App\Core\App::db()->fetchValue("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'") : 0;
$pendingClaims = can('allowances.manage') ? App\Core\App::get(App\Services\AllowanceService::class)->pendingCount() : 0;
$pendingReimb = can('reimbursements.manage') ? App\Core\App::get(App\Services\ReimbursementService::class)->pendingCount() : 0;
$pendingProfiles = can('employees.review') ? (int) App\Core\App::db()->fetchValue("SELECT COUNT(*) FROM employees WHERE profile_status = 'submitted' AND deleted_at IS NULL") : 0;
$cronStale = can('settings.manage') ? App\Core\App::get(App\Services\Scheduler::class)->cronStale() : false;
$cronMins = $cronStale ? App\Core\App::get(App\Services\Scheduler::class)->minutesSinceLastRun() : null;
$flash = App\Core\Session::pullFlash();
// HR is on a network that employees were blocked from today: very likely the office got a new internet address
$reqIp = App\Core\App::request()?->ip() ?? '';
$blockedHere = can('settings.manage') && $reqIp !== '' && (App\Core\App::request()?->path() ?? '') !== '/settings/sign_in' ? App\Core\App::get(App\Services\WebAttendanceService::class)->blockedToday($reqIp) : 0;
$nav = [
    ['section' => null],
    ['url' => '/', 'icon' => 'dashboard', 'label' => 'Dashboard', 'can' => 'dashboard.view'],
    ['section' => 'People'],
    ['url' => '/employees', 'icon' => 'users', 'label' => 'Employees', 'can' => 'employees.view', 'count' => $pendingProfiles],
    ['url' => '/departments', 'icon' => 'building', 'label' => 'Departments', 'can' => 'departments.view'],
    ['section' => 'Time'],
    ['url' => '/attendance', 'icon' => 'calendar-check', 'label' => 'Attendance', 'can' => 'attendance.view'],
    ['url' => '/leave-requests', 'icon' => 'send', 'label' => 'Leave Requests', 'can' => 'leave_requests.manage', 'count' => $pendingRequests],
    ['url' => '/leaves', 'icon' => 'leave', 'label' => 'Leaves', 'can' => 'leaves.view'],
    ['url' => '/announcements', 'icon' => 'bell', 'label' => 'Announcements', 'can' => 'announcements.manage'],
    ['url' => '/notifications/send', 'icon' => 'send', 'label' => 'Send message', 'can' => 'announcements.manage'],
    ['url' => '/attendance/sign-ins', 'icon' => 'fingerprint', 'label' => 'Sign-in Log', 'can' => 'attendance.view'],
    ['url' => '/shifts', 'icon' => 'clock', 'label' => 'Shifts', 'can' => 'attendance.edit'],
    ['url' => '/tracker', 'icon' => 'monitor', 'label' => 'Remote Workers', 'can' => 'attendance.view', 'exact' => true],
    ['url' => '/tracker/wfh', 'icon' => 'home', 'label' => 'Work from Home', 'can' => 'attendance.view'],
    ['section' => 'Payroll'],
    ['url' => '/payroll', 'icon' => 'wallet', 'label' => 'Payroll', 'can' => 'payroll.view'],
    ['url' => '/advances', 'icon' => 'coins', 'label' => 'Salary Advances', 'can' => 'advances.view'],
    ['url' => '/allowances', 'icon' => 'receipt', 'label' => 'Allowances', 'can' => 'allowances.manage', 'count' => $pendingClaims],
    ['url' => '/reimbursements', 'icon' => 'coins', 'label' => 'Reimbursements', 'can' => 'reimbursements.manage', 'count' => $pendingReimb],
    ['url' => '/payslips', 'icon' => 'file', 'label' => 'Payslips', 'can' => 'payslips.view'],
    ['section' => 'Insights'],
    ['url' => '/reports', 'icon' => 'chart', 'label' => 'Reports', 'can' => 'reports.view'],
    ['url' => '/email-logs', 'icon' => 'mail', 'label' => 'Email Logs', 'can' => 'email_logs.view'],
    ['url' => '/audit-logs', 'icon' => 'shield', 'label' => 'Audit Logs', 'can' => 'audit_logs.view'],
    ['section' => 'System'],
    ['url' => '/settings', 'icon' => 'settings', 'label' => 'Settings', 'can' => 'settings.manage'],
    ['url' => '/users', 'icon' => 'key', 'label' => 'Users & Roles', 'can' => 'users.manage'],
    ['url' => '/biometric', 'icon' => 'fingerprint', 'label' => 'Biometric', 'can' => 'biometric.manage'],
    ['url' => '/settings/srm', 'icon' => 'refresh', 'label' => 'SRM integration', 'can' => 'srm.manage'],
];
if ($portal) {
    $nav = array_merge($staff ? [['section' => 'My Space']] : [['section' => null]], [
        ['url' => '/portal', 'icon' => 'home', 'label' => 'My Dashboard', 'can' => 'portal.access', 'exact' => true],
        ['url' => '/portal/attendance', 'icon' => 'calendar-check', 'label' => 'My Attendance', 'can' => 'portal.access'],
        ['url' => '/portal/leave', 'icon' => 'leave', 'label' => 'My Leave', 'can' => 'portal.access'],
        is_unpaid_intern((int) $user['employee_id']) ? ['url' => '/portal/payslips', 'icon' => 'briefcase', 'label' => 'My Internship', 'can' => 'portal.access']
            : ['url' => '/portal/payslips', 'icon' => 'file', 'label' => 'My Payslips', 'can' => 'portal.access'],
        ['url' => '/portal/advances', 'icon' => 'coins', 'label' => 'My Advances', 'can' => 'portal.access'],
    ], App\Core\App::get(App\Services\AllowanceService::class)->hasAllowances((int) $user['employee_id']) ? [
        ['url' => '/portal/allowances', 'icon' => 'receipt', 'label' => 'My Allowances', 'can' => 'portal.access'],
    ] : [], App\Core\App::get(App\Services\ReimbursementService::class)->hasAccess((int) $user['employee_id']) ? [
        ['url' => '/portal/reimbursements', 'icon' => 'coins', 'label' => 'My Reimbursements', 'can' => 'portal.access'],
    ] : [], [
        ['url' => '/portal/profile', 'icon' => 'user', 'label' => 'My Profile', 'can' => 'portal.access'],
    ], $staff ? $nav : []);
}
// Finance appears for anyone with access — including an employee (e.g. Mamoon) who only does
// invoicing for some clients — so it is added AFTER the portal merge, not inside the admin nav.
if (App\Core\App::settings()->bool('invoicing_enabled')) {
    if (can('finance.view')) {
        $nav[] = ['section' => 'Finance'];
        $nav[] = ['url' => '/finance', 'icon' => 'wallet', 'label' => 'Finance', 'can' => 'finance.view', 'exact' => true];
        $nav[] = ['url' => '/finance/invoices', 'icon' => 'file', 'label' => 'Invoices', 'can' => 'finance.view'];
        $nav[] = ['url' => '/finance/recurring', 'icon' => 'refresh', 'label' => 'Recurring', 'can' => 'finance.view'];
        $nav[] = ['url' => '/finance/clients', 'icon' => 'users', 'label' => 'Clients', 'can' => 'finance.view'];
        $nav[] = ['url' => '/finance/expenses', 'icon' => 'receipt', 'label' => 'Expenses', 'can' => 'finance.view'];
        $nav[] = ['url' => '/finance/salaries', 'icon' => 'coins', 'label' => 'Salaries', 'can' => 'finance.view'];
        $nav[] = ['url' => '/finance/khata', 'icon' => 'briefcase', 'label' => 'Owner Drawings', 'can' => 'finance.view'];
        $nav[] = ['url' => '/finance/payments', 'icon' => 'list', 'label' => 'All payments', 'can' => 'finance.view'];
    } elseif (can('finance.invoices')) {
        $nav[] = ['section' => 'Finance'];
        $nav[] = ['url' => '/finance/invoices', 'icon' => 'file', 'label' => 'Invoices', 'can' => 'finance.invoices'];
    }
}
// drop empty sections
$visible = [];
$pendingSection = null;
foreach ($nav as $item) {
    if (array_key_exists('section', $item)) {
        $pendingSection = $item;
        continue;
    }
    if (!can($item['can'])) {
        continue;
    }
    if ($pendingSection !== null) {
        $visible[] = $pendingSection;
        $pendingSection = null;
    }
    $visible[] = $item;
}
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="asset-base" content="<?= e(url('assets')) ?>">
    <?= \App\Core\View::partial('partials/push_meta') ?>
    <title><?= e(($title ?? 'Dashboard') . ' · ' . setting('company_name', 'Crew Innovations') . ' HR') ?></title>
    <link rel="icon" href="<?= e(asset('img/favicon.png')) ?>" type="image/png">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body>
<?= \App\Core\View::partial('partials/icons') ?>
<div class="shell">
    <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <a class="sidebar-brand" href="<?= e(url('/')) ?>" aria-label="<?= e(setting('company_name', 'CREW INNOVATIONS')) ?> — home">
            <img class="brand-logo" src="<?= e(asset('img/logo.png')) ?>" alt="<?= e(setting('company_name', 'CREW INNOVATIONS')) ?>">
            <img class="brand-icon" src="<?= e(asset('img/logo-icon.png')) ?>" alt="">
            <div class="brand-text"><span>HR &amp; Payroll</span></div>
        </a>
        <nav class="nav">
            <?php foreach ($visible as $item): ?>
                <?php if (array_key_exists('section', $item)): ?>
                    <?php if ($item['section']): ?><div class="nav-section"><?= e($item['section']) ?></div><?php endif; ?>
                <?php else: ?>
                    <?php $active = !empty($item['exact']) ? ($path === $item['url'] ? ' active' : '') : $isActive($item['url']); ?>
                    <a href="<?= e(url($item['url'])) ?>" class="<?= $active ?>" title="<?= e($item['label']) ?>"><?= icon($item['icon']) ?><span><?= e($item['label']) ?></span><?php if (!empty($item['count'])): ?><em class="nav-count"><?= (int) $item['count'] ?></em><?php endif; ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
    </aside>
    <div class="backdrop" data-action="close-sidebar"></div>

    <div class="main">
        <header class="topbar">
            <button class="icon-btn" type="button" data-action="toggle-sidebar" aria-label="Toggle navigation"><?= icon('menu') ?></button>
            <?php if (can('employees.view')): ?>
                <form class="search" action="<?= e(url('/search')) ?>" method="get" role="search">
                    <?= icon('search', 'icon icon-sm') ?>
                    <input type="search" name="q" placeholder="Search employees by name, ID, email, phone…" value="<?= e($_GET['q'] ?? '') ?>" aria-label="Search employees">
                </form>
            <?php endif; ?>
            <div class="topbar-actions">
                <?php if ($staff): ?>
                <div class="dropdown" data-dropdown>
                    <button class="icon-btn" type="button" data-dropdown-toggle aria-label="Notifications"><?= icon('bell') ?><?php if ($badgeCount): ?><span class="dot"><?= $badgeCount > 9 ? '9+' : $badgeCount ?></span><?php endif; ?></button>
                    <div class="dropdown-menu" style="width:320px">
                        <div class="dropdown-head">Notifications</div>
                        <?php foreach ($inbox as $n): ?>
                            <a class="notif-item" href="<?= e(url('/notifications/' . $n['id'])) ?>"><strong><?= e($n['title']) ?></strong><small><?= e($n['body'] ?? '') ?></small></a>
                        <?php endforeach; ?>
                        <?php foreach ($notifications as $n): ?>
                            <a class="notif-item" href="<?= e(url($n['url'])) ?>"><strong><?= e($n['title']) ?></strong><small><?= e($n['detail']) ?></small></a>
                        <?php endforeach; ?>
                        <?php if (!$notifications && !$inbox): ?><div class="notif-item muted">You're all caught up.</div><?php endif; ?>
                        <div class="divider"></div><a href="<?= e(url('/notifications')) ?>">All notifications</a>
                    </div>
                </div>
                <?php endif; ?>
                <div class="dropdown" data-dropdown>
                    <button class="user-btn" type="button" data-dropdown-toggle>
                        <span class="avatar"><?= e(initials($user['name'] ?? '')) ?></span>
                        <span class="user-meta"><strong><?= e($user['name'] ?? '') ?></strong><span><?= e($user['role_name'] ?? '') ?></span></span>
                        <?= icon('chevron-down', 'icon icon-sm') ?>
                    </button>
                    <div class="dropdown-menu">
                        <div class="dropdown-head"><?= e($user['email'] ?? '') ?></div>
                        <a href="<?= e(url('/profile')) ?>"><?= icon('user', 'icon icon-sm') ?> My account</a>
                        <button type="button" data-push-enable data-push-test><?= icon('bell', 'icon icon-sm') ?> Phone notifications (turn on / test)</button>
                        <a href="<?= e(url('/guide')) ?>"><?= icon('info', 'icon icon-sm') ?> Employee guide (PDF to share)</a>
                        <?php if (can('settings.manage')): ?><a href="<?= e(url('/settings')) ?>"><?= icon('settings', 'icon icon-sm') ?> Settings</a><?php endif; ?>
                        <div class="divider"></div>
                        <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?><button type="submit"><?= icon('logout', 'icon icon-sm') ?> Sign out</button></form>
                    </div>
                </div>
            </div>
        </header>

        <main class="content">
            <?php if ($cronStale): ?>
                <div class="alert alert-error" role="alert"><?= icon('alert') ?><div style="flex:1"><b>Background jobs are not running<?= $cronMins !== null ? ' (nothing for about ' . (int) $cronMins . ' minutes)' : '' ?>.</b>
                    Sign-out reminders, absence marking, the remote time tracker, emails and push notifications all depend on the cron job. Please check <b>hPanel → Advanced → Cron Jobs</b> (every minute: <code>* * * * *</code>).
                    <a class="btn btn-sm mt-1" href="<?= e(url('/settings/system')) ?>">See last job run</a></div></div>
            <?php endif; ?>
            <?php if ($blockedHere > 0): ?>
                <div class="alert alert-warning" role="status"><?= icon('wifi-off') ?><div style="flex:1"><b><?= $blockedHere ?> employee<?= $blockedHere > 1 ? 's' : '' ?> could not sign in today from the network you are on now (<code><?= e($reqIp) ?></code>).</b>
                    If you are in the office, the office internet address has changed (for example after the router restarted).
                    <form method="post" action="<?= e(url('/settings/office-network')) ?>" class="mt-1"><?= csrf_field() ?><input type="hidden" name="ip" value="<?= e($reqIp) ?>"><input type="hidden" name="mode" value="replace">
                        <button class="btn btn-sm btn-primary" type="submit">Make this the office network</button> <a class="btn btn-sm" href="<?= e(url('/settings/sign_in#other-networks')) ?>">Details</a></form></div></div>
            <?php endif; ?>
            <?php foreach ($flash as $type => $message): ?>
                <div class="alert alert-<?= e($type === 'success' ? 'success' : ($type === 'warning' ? 'warning' : ($type === 'info' ? 'info' : 'error'))) ?>" role="status">
                    <?= icon($type === 'success' ? 'check-circle' : ($type === 'info' ? 'info' : 'alert')) ?>
                    <div><?= e($message) ?></div>
                    <button class="close" type="button" data-action="dismiss" aria-label="Dismiss">&times;</button>
                </div>
            <?php endforeach; ?>
            <?= $content ?>
        </main>
    </div>
</div>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script src="<?= e(asset('js/finance.js')) ?>"></script>
<script src="<?= e(asset('js/pwa.js')) ?>"></script>
</body>
</html>
