<?php

/*
 * Permission catalogue. Roles get permissions through role_permissions;
 * the "super_admin" role implicitly has every permission.
 * After adding a permission here run: php bin/console permissions:sync
 * (the web installer and migrations run this automatically).
 */
return [
    'Dashboard' => [
        'dashboard.view' => 'View dashboard',
    ],
    'Employees' => [
        'employees.view' => 'View employees',
        'employees.create' => 'Add employees',
        'employees.edit' => 'Edit employees',
        'employees.deactivate' => 'Deactivate employees',
        'employees.delete' => 'Permanently delete employees (and all their records)',
        'employees.salary' => 'View & change salary information',
        'employees.review' => 'Review employee profiles & documents',
    ],
    'Departments' => [
        'departments.view' => 'View departments',
        'departments.manage' => 'Manage departments',
    ],
    'Attendance' => [
        'attendance.view' => 'View attendance',
        'attendance.edit' => 'Mark & edit attendance',
        'attendance.import' => 'Import attendance files',
        'holidays.manage' => 'Manage public holidays',
    ],
    'Leaves' => [
        'leaves.view' => 'View leave balances & history',
        'leaves.manage' => 'Manage leave types & balance adjustments',
        'leave_requests.manage' => 'Approve / reject employee leave requests',
    ],
    'Payroll' => [
        'payroll.view' => 'View payroll',
        'payroll.calculate' => 'Calculate payroll & add earnings/deductions',
        'payroll.review' => 'Mark payroll reviewed',
        'payroll.approve' => 'Approve payroll',
        'payroll.finalize' => 'Finalize payroll',
        'payroll.mark_paid' => 'Mark payroll as paid',
        'payroll.reopen' => 'Reopen finalized payroll (unlock)',
    ],
    'Allowances' => [
        'allowances.manage' => 'Manage allowances & approve receipt claims',
    ],
    'Reimbursements' => [
        'reimbursements.manage' => 'Approve and pay out-of-pocket reimbursement claims',
    ],
    'Finance' => [
        'finance.view' => 'Full finance access: dashboard (turnover), payments, all clients & invoices',
        'finance.manage' => 'Create & edit invoices, clients and payments (needs full finance access)',
        'finance.invoices' => 'Accounts person: make invoices ONLY for assigned clients (no dashboard/turnover/payments)',
    ],
    'SRM integration' => [
        'srm.manage' => 'Manage the Crew SRM (sales system) integration: switch, pilot list, API key, sync & checks',
    ],
    'Salary Advances' => [
        'advances.view' => 'View salary advances',
        'advances.manage' => 'Create & manage salary advances',
    ],
    'Payslips' => [
        'payslips.view' => 'View & download payslips',
        'payslips.generate' => 'Generate payslips',
        'payslips.email' => 'Email payslips',
    ],
    'Reports' => [
        'reports.view' => 'View reports',
        'reports.export' => 'Export reports',
    ],
    'Logs' => [
        'email_logs.view' => 'View email logs',
        'audit_logs.view' => 'View audit logs',
        'audit_logs.delete' => 'Delete audit logs',
    ],
    'Announcements' => [
        'announcements.manage' => 'Post & manage company announcements',
    ],
    'Administration' => [
        'settings.manage' => 'Manage system settings',
        'users.manage' => 'Manage users & roles',
        'biometric.manage' => 'Manage biometric devices & API keys',
    ],
    'Employee Portal' => [
        'portal.access' => 'Access own employee portal',
    ],
];
