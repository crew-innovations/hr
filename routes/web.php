<?php

/** @var App\Core\Router $router */

use App\Controllers as C;

// ---- Public -----------------------------------------------------------
$router->get('/install', [C\InstallController::class, 'show']);
$router->post('/install', [C\InstallController::class, 'store']);
$router->get('/branding/logo', [C\FileController::class, 'logo']);
$router->get('/cron/run', [C\CronController::class, 'run'], ['throttle:30,1']);

$router->group('', ['csrf'], function ($r): void {
    $r->group('', ['guest'], function ($r): void {
        $r->get('/login', [C\AuthController::class, 'showLogin']);
        $r->post('/login', [C\AuthController::class, 'login'], ['throttle:20,1']);
        $r->get('/forgot-password', [C\AuthController::class, 'showForgot']);
        $r->post('/forgot-password', [C\AuthController::class, 'sendReset'], ['throttle:5,10']);
        $r->get('/reset-password/{token}', [C\AuthController::class, 'showReset']);
        $r->post('/reset-password/{token}', [C\AuthController::class, 'reset'], ['throttle:10,10']);
    });

    // ---- Authenticated ------------------------------------------------------
    $r->group('', ['auth'], function ($r): void {
        $r->post('/logout', [C\AuthController::class, 'logout']);
        $r->get('/password/change', [C\AuthController::class, 'showChangePassword']);
        $r->post('/password/change', [C\AuthController::class, 'changePassword'], ['throttle:10,10']);
        $r->get('/profile', [C\ProfileController::class, 'show']);
        $r->post('/profile/password', [C\ProfileController::class, 'password'], ['throttle:10,10']);

        $r->get('/', [C\DashboardController::class, 'index']);
        $r->get('/guide', [C\HelpController::class, 'guide']);
        $r->get('/guide/pdf', [C\HelpController::class, 'pdf'], ['throttle:20,1']);
        $r->post('/push/subscribe', [C\PushController::class, 'subscribe'], ['throttle:20,10']);
        $r->post('/push/unsubscribe', [C\PushController::class, 'unsubscribe']);
        $r->post('/push/test', [C\PushController::class, 'test'], ['throttle:5,1']);
        $r->get('/notifications', [C\NotificationController::class, 'index']);
        $r->post('/notifications/read-all', [C\NotificationController::class, 'readAll']);
        $r->get('/notifications/send', [C\NotificationController::class, 'compose'], ['can:announcements.manage']);
        $r->post('/notifications/send', [C\NotificationController::class, 'send'], ['can:announcements.manage', 'throttle:15,1']);
        $r->get('/notifications/{id}', [C\NotificationController::class, 'open']);
        $r->get('/search', [C\SearchController::class, 'index'], ['can:employees.view']);

        // Employees
        $r->get('/employees', [C\EmployeeController::class, 'index'], ['can:employees.view']);
        $r->get('/employees/export', [C\EmployeeController::class, 'export'], ['can:employees.view']);
        $r->get('/employees/create', [C\EmployeeController::class, 'create'], ['can:employees.create']);
        $r->post('/employees', [C\EmployeeController::class, 'store'], ['can:employees.create']);
        $r->get('/employees/{id}', [C\EmployeeController::class, 'show'], ['can:employees.view']);
        $r->get('/employees/{id}/edit', [C\EmployeeController::class, 'edit'], ['can:employees.edit']);
        $r->post('/employees/{id}', [C\EmployeeController::class, 'update'], ['can:employees.edit']);
        $r->post('/employees/{id}/status', [C\EmployeeController::class, 'status'], ['can:employees.deactivate']);
        $r->post('/employees/{id}/delete', [C\EmployeeController::class, 'destroy'], ['can:employees.delete']);
        $r->post('/employees/{id}/salary', [C\EmployeeController::class, 'salary'], ['can:employees.salary']);
        $r->post('/employees/{id}/salary/{salary}/cancel', [C\EmployeeController::class, 'cancelSalary'], ['can:employees.salary']);
        $r->post('/employees/{id}/invite', [C\EmployeeController::class, 'invite'], ['can:employees.edit']);
        $r->post('/employees/{id}/profile/approve', [C\EmployeeController::class, 'approveProfile'], ['can:employees.review']);
        $r->post('/employees/{id}/profile/changes', [C\EmployeeController::class, 'requestChanges'], ['can:employees.review']);
        $r->post('/employees/{id}/documents', [C\EmployeeController::class, 'uploadDocument'], ['can:employees.review']);
        $r->post('/employees/{id}/documents/{doc}/delete', [C\EmployeeController::class, 'deleteDocument'], ['can:employees.review']);
        $r->post('/employees/{id}/document-requests', [C\EmployeeController::class, 'requestDocument'], ['can:employees.review']);
        $r->post('/employees/{id}/remote-days', [C\EmployeeController::class, 'grantRemoteDay'], ['can:attendance.edit']);
        $r->post('/employees/{id}/document-requests/{req}/cancel', [C\EmployeeController::class, 'cancelDocumentRequest'], ['can:employees.review']);
        $r->get('/employees/{id}/profile.pdf', [C\EmployeeController::class, 'profilePdf'], ['can:employees.view']);
        $r->get('/employees/{id}/documents/{doc}', [C\EmployeeController::class, 'document'], ['can:employees.review']);
        $r->get('/employees/{id}/selfie', [C\EmployeeController::class, 'selfie'], ['can:employees.review']);
        $r->get('/employees/{id}/photo', [C\FileController::class, 'photo'], ['can:employees.view']);

        // Departments
        $r->get('/departments', [C\DepartmentController::class, 'index'], ['can:departments.view']);
        $r->post('/departments', [C\DepartmentController::class, 'store'], ['can:departments.manage']);
        $r->get('/departments/{id}', [C\DepartmentController::class, 'show'], ['can:departments.view']);
        $r->post('/departments/{id}', [C\DepartmentController::class, 'update'], ['can:departments.manage']);
        $r->post('/departments/{id}/toggle', [C\DepartmentController::class, 'toggle'], ['can:departments.manage']);

        // Attendance
        $r->get('/attendance', [C\AttendanceController::class, 'index'], ['can:attendance.view']);
        $r->get('/attendance/day', [C\AttendanceController::class, 'day'], ['can:attendance.view']);
        $r->post('/attendance/day', [C\AttendanceController::class, 'saveDay'], ['can:attendance.edit']);
        $r->post('/attendance/mark', [C\AttendanceController::class, 'mark'], ['can:attendance.edit']);
        $r->post('/attendance/bulk', [C\AttendanceController::class, 'bulk'], ['can:attendance.edit']);
        $r->post('/attendance/manual', [C\AttendanceController::class, 'manual'], ['can:attendance.edit']);
        $r->post('/attendance/run-absentees', [C\AttendanceController::class, 'runAbsentees'], ['can:attendance.edit']);
        $r->get('/attendance/import', [C\AttendanceController::class, 'importForm'], ['can:attendance.import']);
        $r->post('/attendance/import', [C\AttendanceController::class, 'import'], ['can:attendance.import']);
        $r->get('/attendance/import/template', [C\AttendanceController::class, 'template'], ['can:attendance.import']);
        $r->get('/attendance/sign-ins', [C\AttendanceController::class, 'signIns'], ['can:attendance.view']);
        $r->get('/attendance/sign-ins/{id}/selfie', [C\AttendanceController::class, 'punchSelfie'], ['can:attendance.view']);
        $r->get('/tracker', [C\TrackerController::class, 'index'], ['can:attendance.view']);
        $r->get('/tracker/wfh', [C\TrackerController::class, 'wfh'], ['can:attendance.view']);
        $r->post('/tracker/wfh', [C\TrackerController::class, 'wfhStore'], ['can:attendance.edit']);
        $r->post('/tracker/wfh/{id}/cancel', [C\TrackerController::class, 'wfhCancel'], ['can:attendance.edit']);
        $r->post('/tracker/wfh/auto-present', [C\TrackerController::class, 'wfhAutoPresentAdd'], ['can:attendance.edit']);
        $r->post('/tracker/wfh/auto-present/{id}/remove', [C\TrackerController::class, 'wfhAutoPresentRemove'], ['can:attendance.edit']);
        $r->get('/tracker/zip', [C\TrackerController::class, 'zip'], ['can:attendance.view']);
        $r->get('/tracker/shots/{id}', [C\TrackerController::class, 'image'], ['can:attendance.view']);
        $r->get('/tracker/agent-app', [C\TrackerController::class, 'agentApp'], ['can:attendance.view']);
        $r->post('/tracker/{id}/shot-now', [C\TrackerController::class, 'shotNow'], ['can:attendance.edit', 'throttle:20,1']);
        $r->post('/tracker/agents/{id}/update-notice', [C\TrackerController::class, 'toggleUpdateNotice'], ['can:attendance.edit']);
        $r->post('/tracker/update-all', [C\TrackerController::class, 'updateAllTrackers'], ['can:attendance.edit']);
        $r->post('/tracker/{id}/hold', [C\TrackerController::class, 'hold'], ['can:attendance.edit']);
        $r->post('/tracker/{id}/restart', [C\TrackerController::class, 'restartTracker'], ['can:attendance.edit']);
        $r->post('/tracker/{id}/resolve', [C\TrackerController::class, 'resolveIssue'], ['can:attendance.edit']);
        $r->post('/tracker/storage-test', [C\TrackerController::class, 'storageTest'], ['can:attendance.edit', 'throttle:10,1']);
        $r->post('/tracker/agents', [C\TrackerController::class, 'issueToken'], ['can:attendance.edit']);
        $r->post('/tracker/agents/{id}/revoke', [C\TrackerController::class, 'revokeToken'], ['can:attendance.edit']);
        $r->get('/shifts', [C\ShiftController::class, 'index'], ['can:attendance.edit']);
        $r->post('/shifts', [C\ShiftController::class, 'store'], ['can:attendance.edit']);
        $r->post('/shifts/{id}', [C\ShiftController::class, 'update'], ['can:attendance.edit']);
        $r->post('/shifts/{id}/delete', [C\ShiftController::class, 'delete'], ['can:attendance.edit']);
        $r->get('/announcements', [C\AnnouncementController::class, 'index'], ['can:announcements.manage']);
        $r->post('/announcements', [C\AnnouncementController::class, 'store'], ['can:announcements.manage']);
        $r->post('/announcements/{id}/pin', [C\AnnouncementController::class, 'pin'], ['can:announcements.manage']);
        $r->post('/announcements/{id}/delete', [C\AnnouncementController::class, 'delete'], ['can:announcements.manage']);
        $r->get('/leave-requests', [C\LeaveRequestController::class, 'index'], ['can:leaves.view|leave_requests.manage']);
        $r->post('/leave-requests/{id}/approve', [C\LeaveRequestController::class, 'approve'], ['can:leave_requests.manage']);
        $r->post('/leave-requests/{id}/reject', [C\LeaveRequestController::class, 'reject'], ['can:leave_requests.manage']);
        $r->post('/leave-requests/{id}/delete', [C\LeaveRequestController::class, 'delete'], ['can:leave_requests.manage']);
        $r->get('/leave-requests/{id}/proof', [C\LeaveRequestController::class, 'proof'], ['can:leave_requests.manage']);

        // Invoicing & finance (module gated by the invoicing_enabled setting + per-user 2FA, in the controller)
        $r->get('/finance/2fa/setup', [C\FinanceController::class, 'twoFactorSetup'], ['can:finance.view|finance.invoices']);
        $r->post('/finance/2fa/setup', [C\FinanceController::class, 'twoFactorEnable'], ['can:finance.view|finance.invoices']);
        $r->get('/finance/2fa', [C\FinanceController::class, 'twoFactorChallenge'], ['can:finance.view|finance.invoices']);
        $r->post('/finance/2fa', [C\FinanceController::class, 'twoFactorVerify'], ['can:finance.view|finance.invoices', 'throttle:10,1']);
        $r->post('/finance/2fa/reset', [C\FinanceController::class, 'twoFactorReset'], ['can:finance.view|finance.invoices', 'throttle:5,10']);
        $r->get('/finance', [C\FinanceController::class, 'dashboard'], ['can:finance.view|finance.invoices']);
        $r->get('/finance/clients', [C\FinanceController::class, 'clients'], ['can:finance.view']);
        $r->post('/finance/clients', [C\FinanceController::class, 'saveClient'], ['can:finance.manage']);
        $r->post('/finance/clients/{id}/delete', [C\FinanceController::class, 'deleteClient'], ['can:finance.manage']);
        $r->get('/finance/access', [C\FinanceController::class, 'access'], ['can:finance.view']);
        $r->post('/finance/access', [C\FinanceController::class, 'saveAccess'], ['can:finance.manage']);
        $r->post('/finance/access/{id}/reset-2fa', [C\FinanceController::class, 'resetUser2fa'], ['can:finance.manage']);
        $r->get('/finance/invoices', [C\FinanceController::class, 'invoices'], ['can:finance.view|finance.invoices']);
        $r->get('/finance/invoices/new', [C\FinanceController::class, 'invoiceForm'], ['can:finance.view|finance.invoices']);
        $r->post('/finance/invoices', [C\FinanceController::class, 'saveInvoice'], ['can:finance.view|finance.invoices']);
        $r->get('/finance/invoices/{id}', [C\FinanceController::class, 'viewInvoice'], ['can:finance.view|finance.invoices']);
        $r->get('/finance/invoices/{id}/edit', [C\FinanceController::class, 'invoiceForm'], ['can:finance.view|finance.invoices']);
        $r->get('/finance/invoices/{id}/pdf', [C\FinanceController::class, 'invoicePdf'], ['can:finance.view|finance.invoices']);
        $r->post('/finance/invoices/{id}/sent', [C\FinanceController::class, 'markSent'], ['can:finance.view|finance.invoices']);
        $r->post('/finance/invoices/{id}/void', [C\FinanceController::class, 'voidInvoice'], ['can:finance.view|finance.invoices']);
        $r->get('/finance/payments', [C\FinanceController::class, 'payments'], ['can:finance.view']);
        $r->post('/finance/payments', [C\FinanceController::class, 'savePayment'], ['can:finance.manage|finance.invoices']);
        $r->post('/finance/payments/{id}/delete', [C\FinanceController::class, 'deletePayment'], ['can:finance.manage|finance.invoices']);
        $r->get('/finance/expenses', [C\FinanceController::class, 'expenses'], ['can:finance.view']);
        $r->post('/finance/expenses', [C\FinanceController::class, 'saveExpense'], ['can:finance.manage']);
        $r->get('/finance/salaries', [C\FinanceController::class, 'salaries'], ['can:finance.view']);
        $r->post('/finance/salaries', [C\FinanceController::class, 'savePayee'], ['can:finance.manage']);
        $r->post('/finance/salaries/{id}/toggle', [C\FinanceController::class, 'togglePayee'], ['can:finance.manage']);
        $r->post('/finance/salaries/{id}/pay', [C\FinanceController::class, 'payPayee'], ['can:finance.manage']);
        $r->get('/finance/khata', [C\FinanceController::class, 'khata'], ['can:finance.view']);
        $r->post('/finance/khata', [C\FinanceController::class, 'saveOwner'], ['can:finance.manage']);
        $r->post('/finance/khata/{id}/entry', [C\FinanceController::class, 'addKhataEntry'], ['can:finance.view']);
        $r->post('/finance/khata/entries/{id}/delete', [C\FinanceController::class, 'deleteKhataEntry'], ['can:finance.manage']);
        $r->get('/finance/recurring', [C\FinanceController::class, 'recurring'], ['can:finance.view']);
        $r->post('/finance/recurring', [C\FinanceController::class, 'saveRecurring'], ['can:finance.manage']);
        $r->post('/finance/recurring/{id}/toggle', [C\FinanceController::class, 'toggleRecurring'], ['can:finance.manage']);
        $r->post('/finance/recurring/{id}/delete', [C\FinanceController::class, 'deleteRecurring'], ['can:finance.manage']);
        $r->get('/holidays', [C\HolidayController::class, 'index'], ['can:attendance.view']);
        $r->post('/holidays', [C\HolidayController::class, 'store'], ['can:holidays.manage']);
        $r->post('/holidays/{id}/delete', [C\HolidayController::class, 'destroy'], ['can:holidays.manage']);

        // Leaves
        $r->get('/reimbursements', [C\ReimbursementController::class, 'index'], ['can:reimbursements.manage']);
        $r->post('/reimbursements/{id}/approve', [C\ReimbursementController::class, 'approve'], ['can:reimbursements.manage']);
        $r->post('/reimbursements/{id}/reject', [C\ReimbursementController::class, 'reject'], ['can:reimbursements.manage']);
        $r->post('/reimbursements/{id}/paid', [C\ReimbursementController::class, 'markPaid'], ['can:reimbursements.manage']);
        $r->get('/reimbursements/{id}/receipt', [C\ReimbursementController::class, 'receipt'], ['can:reimbursements.manage']);

        $r->get('/leaves', [C\LeaveController::class, 'index'], ['can:leaves.view']);
        $r->get('/leaves/employee/{id}', [C\LeaveController::class, 'employee'], ['can:leaves.view']);
        $r->post('/leaves/adjust', [C\LeaveController::class, 'adjust'], ['can:leaves.manage']);
        $r->get('/leaves/types', [C\LeaveController::class, 'types'], ['can:leaves.view']);
        $r->post('/leaves/types', [C\LeaveController::class, 'storeType'], ['can:leaves.manage']);
        $r->post('/leaves/types/{id}', [C\LeaveController::class, 'updateType'], ['can:leaves.manage']);

        // Payroll
        $r->get('/payroll', [C\PayrollController::class, 'index'], ['can:payroll.view']);
        $r->get('/payroll/history', [C\PayrollController::class, 'history'], ['can:payroll.view']);
        $r->post('/payroll/calculate', [C\PayrollController::class, 'calculate'], ['can:payroll.calculate']);
        $r->post('/payroll/{id}/transition', [C\PayrollController::class, 'transition'], ['can:payroll.review|payroll.approve|payroll.finalize|payroll.mark_paid']);
        $r->post('/payroll/{id}/discard', [C\PayrollController::class, 'discard'], ['can:payroll.calculate']);
        $r->post('/payroll/{id}/reopen', [C\PayrollController::class, 'reopen'], ['can:payroll.reopen']);
        $r->get('/payroll/items/{id}', [C\PayrollController::class, 'item'], ['can:payroll.view']);
        $r->post('/payroll/items/{id}/recalculate', [C\PayrollController::class, 'recalculateItem'], ['can:payroll.calculate']);
        $r->post('/payroll/items/{id}/correction', [C\PayrollController::class, 'issueCorrection'], ['can:payroll.calculate']);
        $r->post('/payroll/items/{id}/remarks', [C\PayrollController::class, 'remarks'], ['can:payroll.calculate']);
        $r->get('/payroll/adjustments', [C\PayrollController::class, 'adjustments'], ['can:payroll.view']);
        $r->post('/payroll/adjustments', [C\PayrollController::class, 'storeAdjustment'], ['can:payroll.calculate']);
        $r->post('/payroll/adjustments/{id}/delete', [C\PayrollController::class, 'deleteAdjustment'], ['can:payroll.calculate']);

        // Advances
        $r->get('/advances', [C\AdvanceController::class, 'index'], ['can:advances.view']);
        $r->get('/advances/create', [C\AdvanceController::class, 'create'], ['can:advances.manage']);
        $r->post('/advances', [C\AdvanceController::class, 'store'], ['can:advances.manage']);
        $r->get('/advances/{id}', [C\AdvanceController::class, 'show'], ['can:advances.view']);
        $r->get('/advances/{id}/edit', [C\AdvanceController::class, 'edit'], ['can:advances.manage']);
        $r->post('/advances/{id}/update', [C\AdvanceController::class, 'update'], ['can:advances.manage']);
        $r->post('/advances/settlements/{id}/update', [C\AdvanceController::class, 'updateSettlement'], ['can:advances.manage']);
        $r->post('/advances/settlements/{id}/delete', [C\AdvanceController::class, 'deleteSettlement'], ['can:advances.manage']);
        $r->post('/advances/{id}/cancel', [C\AdvanceController::class, 'cancel'], ['can:advances.manage']);
        $r->post('/advances/{id}/settle', [C\AdvanceController::class, 'settle'], ['can:advances.manage']);

        // Allowances (health, travel, …)
        $r->get('/allowances', [C\AllowanceController::class, 'index'], ['can:allowances.manage']);
        $r->post('/allowances/claims/{id}/approve', [C\AllowanceController::class, 'approve'], ['can:allowances.manage']);
        $r->post('/allowances/claims/{id}/condition', [C\AllowanceController::class, 'condition'], ['can:allowances.manage']);
        $r->post('/allowances/claims/{id}/reject', [C\AllowanceController::class, 'reject'], ['can:allowances.manage']);
        $r->get('/allowances/claims/{id}/receipts/{receipt}', [C\AllowanceController::class, 'receipt'], ['can:allowances.manage']);
        $r->post('/allowances/types', [C\AllowanceController::class, 'storeType'], ['can:allowances.manage']);
        $r->post('/allowances/types/{id}', [C\AllowanceController::class, 'updateType'], ['can:allowances.manage']);

        // Payslips & email
        $r->get('/payslips', [C\PayslipController::class, 'index'], ['can:payslips.view']);
        $r->post('/payslips/generate', [C\PayslipController::class, 'generate'], ['can:payslips.generate']);
        $r->get('/payslips/{id}/download', [C\PayslipController::class, 'download'], ['can:payslips.view']);
        $r->get('/payslips/{id}/preview', [C\PayslipController::class, 'preview'], ['can:payslips.view|payroll.view']);
        $r->get('/payslips/send', [C\EmailController::class, 'compose'], ['can:payslips.email']);
        $r->post('/payslips/send', [C\EmailController::class, 'queue'], ['can:payslips.email']);
        $r->get('/email/batches/{id}', [C\EmailController::class, 'batch'], ['can:payslips.email|email_logs.view']);
        $r->post('/email/batches/{id}/process', [C\EmailController::class, 'process'], ['can:payslips.email']);
        $r->post('/email/batches/{id}/retry', [C\EmailController::class, 'retryBatch'], ['can:payslips.email']);
        $r->post('/email/logs/{id}/retry', [C\EmailController::class, 'retry'], ['can:payslips.email']);
        $r->get('/email-logs', [C\EmailController::class, 'logs'], ['can:email_logs.view']);

        // Reports & logs
        $r->get('/reports', [C\ReportController::class, 'index'], ['can:reports.view']);
        $r->get('/reports/{type}', [C\ReportController::class, 'show'], ['can:reports.view']);
        $r->get('/audit-logs', [C\AuditController::class, 'index'], ['can:audit_logs.view']);
        $r->post('/audit-logs/clear', [C\AuditController::class, 'clear'], ['can:audit_logs.delete']);
        $r->get('/audit-logs/{id}', [C\AuditController::class, 'show'], ['can:audit_logs.view']);

        // Administration
        $r->get('/settings', [C\SettingsController::class, 'index'], ['can:settings.manage']);
        $r->post('/settings/test-email', [C\SettingsController::class, 'testEmail'], ['can:settings.manage', 'throttle:5,1']);
        $r->get('/settings/backups', [C\SettingsController::class, 'backups'], ['can:settings.manage']);
        $r->post('/settings/backups', [C\SettingsController::class, 'createBackup'], ['can:settings.manage']);
        $r->post('/settings/backups/full', [C\SettingsController::class, 'createFullBackup'], ['can:settings.manage', 'throttle:5,10']);
        $r->post('/settings/test-slack', [C\SettingsController::class, 'testSlack'], ['can:settings.manage', 'throttle:5,1']);
        $r->get('/settings/backups/{name}', [C\SettingsController::class, 'downloadBackup'], ['can:settings.manage']);
        $r->get('/settings/system', [C\SettingsController::class, 'system'], ['can:settings.manage']);
        $r->get('/settings/data', [C\SettingsController::class, 'data'], ['can:settings.manage']);
        $r->post('/settings/data/clear', [C\SettingsController::class, 'clearData'], ['can:settings.manage', 'throttle:3,10']);
        $r->post('/settings/system/update', [C\SettingsController::class, 'runUpdate'], ['can:settings.manage']);
        $r->post('/settings/office-network', [C\SettingsController::class, 'officeNetwork'], ['can:settings.manage']);
        $r->get('/settings/gdrive/connect', [C\SettingsController::class, 'gdriveConnect'], ['can:settings.manage']);
        $r->get('/settings/gdrive/callback', [C\SettingsController::class, 'gdriveCallback'], ['can:settings.manage']);
        $r->post('/settings/gdrive/disconnect', [C\SettingsController::class, 'gdriveDisconnect'], ['can:settings.manage']);
        // Crew SRM integration (managed by HR / Super Admin via srm.manage)
        $r->get('/settings/srm', [C\SrmController::class, 'index'], ['can:srm.manage']);
        $r->post('/settings/srm', [C\SrmController::class, 'save'], ['can:srm.manage']);
        $r->post('/settings/srm/test', [C\SrmController::class, 'test'], ['can:srm.manage', 'throttle:10,1']);
        $r->post('/settings/srm/sync-now', [C\SrmController::class, 'syncNow'], ['can:srm.manage', 'throttle:10,5']);
        $r->post('/settings/srm/fix', [C\SrmController::class, 'fix'], ['can:srm.manage']);
        $r->get('/settings/{group}', [C\SettingsController::class, 'edit'], ['can:settings.manage']);
        $r->post('/settings/{group}', [C\SettingsController::class, 'update'], ['can:settings.manage']);
        $r->get('/users', [C\UserController::class, 'index'], ['can:users.manage']);
        $r->get('/users/create', [C\UserController::class, 'create'], ['can:users.manage']);
        $r->post('/users', [C\UserController::class, 'store'], ['can:users.manage']);
        $r->get('/users/{id}/edit', [C\UserController::class, 'edit'], ['can:users.manage']);
        $r->post('/users/{id}', [C\UserController::class, 'update'], ['can:users.manage']);
        $r->get('/roles', [C\RoleController::class, 'index'], ['can:users.manage']);
        $r->get('/roles/create', [C\RoleController::class, 'create'], ['can:users.manage']);
        $r->post('/roles', [C\RoleController::class, 'store'], ['can:users.manage']);
        $r->get('/roles/{id}/edit', [C\RoleController::class, 'edit'], ['can:users.manage']);
        $r->post('/roles/{id}', [C\RoleController::class, 'update'], ['can:users.manage']);
        $r->get('/biometric', [C\BiometricController::class, 'index'], ['can:biometric.manage']);
        $r->post('/biometric/devices', [C\BiometricController::class, 'storeDevice'], ['can:biometric.manage']);
        $r->post('/biometric/devices/{id}', [C\BiometricController::class, 'updateDevice'], ['can:biometric.manage']);
        $r->post('/biometric/devices/{id}/sync', [C\BiometricController::class, 'sync'], ['can:biometric.manage']);
        $r->post('/biometric/process', [C\BiometricController::class, 'process'], ['can:biometric.manage']);
        $r->post('/biometric/keys', [C\BiometricController::class, 'storeKey'], ['can:biometric.manage']);
        $r->post('/biometric/keys/{id}/revoke', [C\BiometricController::class, 'revokeKey'], ['can:biometric.manage']);

        // Employee self-service portal (mobile app layout)
        $r->group('/portal', ['portal'], function ($r): void {
            $r->get('', [C\PortalController::class, 'dashboard']);
            $r->get('/attendance', [C\PortalController::class, 'attendance']);
            $r->post('/attendance/punch', [C\PortalController::class, 'punch'], ['throttle:20,1']);
            $r->get('/leave', [C\PortalController::class, 'leave']);
            $r->post('/leave', [C\PortalController::class, 'requestLeave'], ['throttle:20,10']);
            $r->post('/leave/late', [C\PortalController::class, 'lateNotice'], ['throttle:20,10']);
            $r->post('/leave/early', [C\PortalController::class, 'earlyLeave'], ['throttle:20,10']);
            $r->post('/leave/fix', [C\PortalController::class, 'fixAttendance'], ['throttle:20,10']);
            $r->post('/leave/remote', [C\PortalController::class, 'remoteDay'], ['throttle:20,10']);
            $r->post('/leave/{id}/cancel', [C\PortalController::class, 'cancelRequest']);
            $r->get('/team', [C\PortalController::class, 'team']);
            $r->post('/team/{id}/approve', [C\PortalController::class, 'teamApprove'], ['throttle:30,10']);
            $r->post('/team/{id}/reject', [C\PortalController::class, 'teamReject'], ['throttle:30,10']);
            $r->get('/payslips', [C\PortalController::class, 'payslips']);
            $r->get('/payslips/{id}/download', [C\PortalController::class, 'download']);
            $r->get('/advances', [C\PortalController::class, 'advances']);
            $r->get('/allowances', [C\PortalController::class, 'allowances']);
            $r->post('/allowances', [C\PortalController::class, 'submitClaim'], ['throttle:20,10']);
            $r->post('/allowances/{id}/cancel', [C\PortalController::class, 'cancelClaim']);
            $r->get('/allowances/{id}/receipts/{receipt}', [C\PortalController::class, 'receipt']);
            $r->get('/reimbursements', [C\PortalController::class, 'reimbursements']);
            $r->post('/reimbursements', [C\PortalController::class, 'submitReimbursement'], ['throttle:20,10']);
            $r->post('/reimbursements/{id}/cancel', [C\PortalController::class, 'cancelReimbursement']);
            $r->get('/reimbursements/{id}/receipt', [C\PortalController::class, 'reimbursementReceipt']);
            $r->get('/profile', [C\PortalController::class, 'profile']);
            $r->post('/profile', [C\PortalController::class, 'submitProfile'], ['throttle:20,10']);
            $r->post('/profile/photo', [C\PortalController::class, 'uploadPhoto'], ['throttle:20,10']);
            $r->post('/profile/selfie', [C\PortalController::class, 'saveSelfie'], ['throttle:20,10']);
            $r->get('/profile/selfie', [C\PortalController::class, 'selfieImage']);
            $r->post('/documents', [C\PortalController::class, 'uploadDocument'], ['throttle:30,10']);
            $r->post('/documents/{id}/delete', [C\PortalController::class, 'deleteDocument']);
            $r->get('/documents/{id}', [C\PortalController::class, 'document']);
            $r->get('/photo', [C\PortalController::class, 'photo']);
            $r->get('/notices', [C\PortalController::class, 'notices']);
            $r->get('/tracker-app', [C\PortalController::class, 'trackerApp']);
            $r->post('/tracker-token', [C\PortalController::class, 'trackerToken'], ['throttle:5,10']);
        });
    });
});
